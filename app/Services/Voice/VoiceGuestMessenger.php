<?php

namespace App\Services\Voice;

use App\Mail\VoiceReservationStaffAlertMail;
use App\Models\EngageBooking;
use App\Models\EngageBookingMessage;
use App\Models\EngageCustomer;
use App\Models\EngageOrganizationLocation;
use App\Models\OrganizationSetting;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\GhlLocationContext;
use App\Services\Messaging\LeadConnectorSmsService;
use App\Support\VoiceInput;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the guest and the campground how a Voice AI reservation went (the
 * agent can't read the POST response, so the guest learns it here):
 *  - booked: one text with site, dates, total and the payment link; the
 *    invoice email Lead Connector already sent is recorded with its result;
 *  - not booked: a "we'll call you" text and an email to the campground;
 *  - released (unpaid after the hold time): a text saying the site was let go.
 * Every message is saved as an EngageBookingMessage. Nothing here throws:
 * a failed message never undoes the reservation.
 */
class VoiceGuestMessenger
{
    public function __construct(
        private LeadConnectorSmsService $sms,
        private GhlLocationContext $locationContext,
    ) {}

    /** @param  array  $result  VoiceReservationService::book() result */
    public function handle(EngageOrganizationLocation $organization, array $result): void
    {
        $previous = $this->locationContext->get();
        $this->locationContext->set($organization->id);

        try {
            match ($result['outcome']) {
                'created' => $this->afterBooked($organization, $result),
                'unavailable', 'failed', 'invalid' => $this->afterNotBooked($organization, $result),
                default => null, // duplicate: the guest was already told
            };
        } catch (Throwable $e) {
            Log::error('Voice reservation messages failed', ['outcome' => $result['outcome'], 'error' => $e->getMessage()]);
        } finally {
            $this->locationContext->set($previous);
        }
    }

    private function afterBooked(EngageOrganizationLocation $organization, array $result): void
    {
        /** @var EngageBooking $booking */
        $booking = $result['booking'];
        $booking->loadMissing(['product', 'customer']);
        $customer = $booking->customer;

        $this->text($organization, $customer, $booking, EngageBookingMessage::PURPOSE_CONFIRMATION, $this->confirmationText($organization, $booking, $result));
        $this->recordInvoiceEmail($organization, $booking, $customer);
    }

    private function afterNotBooked(EngageOrganizationLocation $organization, array $result): void
    {
        $guest = $result['guest'] ?? [];
        $customer = $result['customer'] ?? null;

        // Bad input with no way to reach the guest: nothing to tell anyone.
        if (! $customer && empty($guest['phone']) && empty($guest['email'])) {
            return;
        }

        $texted = false;
        if ($customer) {
            $texted = $this->text($organization, $customer, null, EngageBookingMessage::PURPOSE_CALLBACK, $this->callbackText($organization, $result));
        }

        $this->alertStaff($organization, $result, $texted);
    }

    private function confirmationText(EngageOrganizationLocation $organization, EngageBooking $booking, array $result): string
    {
        $timezone = $organization->timezone ?: (string) config('app.timezone');
        $site = $booking->product?->name ?? 'your campsite';
        $dates = VoiceInput::dateRange($booking->check_in_date->toDateString(), $booking->check_out_date->toDateString(), $timezone);
        $total = '$'.number_format((float) $booking->total_amount, 2);

        $lines = [];
        if ($result['fallback'] && $result['requested_site']) {
            $lines[] = "{$organization->name}: {$result['requested_site']} was taken, so we reserved {$site} for you instead, {$dates}, {$total} total.";
        } else {
            $lines[] = "{$organization->name}: Your reservation for {$site}, {$dates}, is booked. Total {$total}.";
        }

        $hours = OrganizationSetting::voiceHoldHoursFor($organization->id);
        $deadline = 'within '.$hours.' '.($hours === 1 ? 'hour' : 'hours');
        $payLink = $booking->ghlInvoiceViewUrl();
        $lines[] = $payLink
            ? "Please pay {$deadline} to keep it: {$payLink}"
            : "We emailed you the invoice. Please pay {$deadline} to keep your reservation.";

        return implode(' ', $lines);
    }

    /** The reservation was released because it wasn't paid within the hold time. */
    public function reservationReleased(EngageOrganizationLocation $organization, EngageBooking $booking): void
    {
        $previous = $this->locationContext->get();
        $this->locationContext->set($organization->id);

        try {
            $booking->loadMissing(['product', 'customer']);
            $timezone = $organization->timezone ?: (string) config('app.timezone');
            $site = $booking->product?->name ?? 'your campsite';
            $dates = VoiceInput::dateRange($booking->check_in_date->toDateString(), $booking->check_out_date->toDateString(), $timezone);

            $this->text($organization, $booking->customer, $booking, EngageBookingMessage::PURPOSE_RELEASED,
                "{$organization->name}: Your reservation for {$site}, {$dates}, was released because it wasn't paid in time. Call us if you'd still like to book.");
        } catch (Throwable $e) {
            Log::error('Voice reservation release text failed', ['booking' => $booking->id, 'error' => $e->getMessage()]);
        } finally {
            $this->locationContext->set($previous);
        }
    }

    private function callbackText(EngageOrganizationLocation $organization, array $result): string
    {
        $what = $result['requested_site'] ? "your reservation for {$result['requested_site']}" : 'your reservation';
        if ($result['stay'] ?? null) {
            $timezone = $organization->timezone ?: (string) config('app.timezone');
            $what .= ', '.VoiceInput::dateRange($result['stay']['check_in'], $result['stay']['check_out'], $timezone);
        }

        return "{$organization->name}: We couldn't complete {$what}. We'll call you shortly to finish it.";
    }

    /** Sends one text and records it. True when it went out. */
    private function text(EngageOrganizationLocation $organization, ?EngageCustomer $customer, ?EngageBooking $booking, string $purpose, string $body): bool
    {
        $record = [
            'engage_organization_location_id' => $organization->id,
            'booking_id' => $booking?->id,
            'customer_id' => $customer?->id,
            'channel' => EngageBookingMessage::CHANNEL_SMS,
            'purpose' => $purpose,
            'recipient' => $customer?->phone,
            'body' => $body,
        ];

        if (! $customer || ! $customer->phone) {
            EngageBookingMessage::create($record + ['status' => EngageBookingMessage::STATUS_SKIPPED, 'error' => 'The guest has no phone number.']);

            return false;
        }

        try {
            $messageId = $this->sms->send($customer, $organization->id, $body);
            EngageBookingMessage::create($record + ['status' => EngageBookingMessage::STATUS_SENT, 'provider_message_id' => $messageId]);

            return true;
        } catch (Throwable $e) {
            Log::warning('Voice reservation text failed', ['purpose' => $purpose, 'customer' => $customer->id, 'error' => $e->getMessage()]);
            EngageBookingMessage::create($record + ['status' => EngageBookingMessage::STATUS_FAILED, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Lead Connector emails the invoice when the booking is created
     * (GhlBookingService::sendInvoicePaymentEmail()); its result is in the
     * outbound.invoice.sent log for this booking.
     */
    private function recordInvoiceEmail(EngageOrganizationLocation $organization, EngageBooking $booking, ?EngageCustomer $customer): void
    {
        $record = [
            'engage_organization_location_id' => $organization->id,
            'booking_id' => $booking->id,
            'customer_id' => $customer?->id,
            'channel' => EngageBookingMessage::CHANNEL_EMAIL,
            'purpose' => EngageBookingMessage::PURPOSE_PAYMENT_LINK,
            'recipient' => $customer?->email,
            'body' => 'Lead Connector invoice email with the payment link.',
        ];

        if (! $customer?->email) {
            EngageBookingMessage::create($record + ['status' => EngageBookingMessage::STATUS_SKIPPED, 'error' => 'The guest has no email address.']);

            return;
        }

        $log = WebhookLog::where('event_type', 'outbound.invoice.sent')
            ->where('loggable_type', $booking->getMorphClass())
            ->where('loggable_id', (string) $booking->id)
            ->latest('id')
            ->first();

        $error = $log ? ($log->payload['response']['error'] ?? null) : 'Lead Connector did not send the invoice email.';

        EngageBookingMessage::create($record + [
            'status' => $error ? EngageBookingMessage::STATUS_FAILED : EngageBookingMessage::STATUS_SENT,
            'error' => $error ? mb_substr((string) $error, 0, 1000) : null,
        ]);
    }

    private function alertStaff(EngageOrganizationLocation $organization, array $result, bool $guestTexted): void
    {
        $recipients = $this->staffRecipients($organization);
        $guest = $result['guest'] ?? [];
        $timezone = $organization->timezone ?: (string) config('app.timezone');

        $reason = match ($result['outcome']) {
            'unavailable' => 'The site was taken and no similar site was open.',
            'failed' => 'Lead Connector refused the booking.',
            default => 'The details the agent sent were incomplete: '.$result['message'],
        };

        $details = array_filter([
            'Guest' => $guest['name'] ?? null,
            'Phone' => $guest['phone'] ?? null,
            'Email' => $guest['email'] ?? null,
            'Site asked for' => $result['requested_site'] ?? null,
            'Dates' => ($result['stay'] ?? null) ? VoiceInput::dateRange($result['stay']['check_in'], $result['stay']['check_out'], $timezone) : null,
            'Notes' => $guest['notes'] ?? null,
        ]);

        $record = [
            'engage_organization_location_id' => $organization->id,
            'customer_id' => ($result['customer'] ?? null)?->id,
            'channel' => EngageBookingMessage::CHANNEL_EMAIL,
            'purpose' => EngageBookingMessage::PURPOSE_STAFF_ALERT,
            'recipient' => implode(', ', $recipients),
            'body' => $reason,
        ];

        if ($recipients === []) {
            EngageBookingMessage::create($record + ['status' => EngageBookingMessage::STATUS_SKIPPED, 'error' => 'No business email or owner/admin email for this campground.']);

            return;
        }

        try {
            Mail::to($recipients)->send(new VoiceReservationStaffAlertMail($organization->name ?? 'Campground', $reason, $details, $guestTexted));
            EngageBookingMessage::create($record + ['status' => EngageBookingMessage::STATUS_SENT]);
        } catch (Throwable $e) {
            Log::warning('Voice reservation staff alert failed', ['organization' => $organization->id, 'error' => $e->getMessage()]);
            EngageBookingMessage::create($record + ['status' => EngageBookingMessage::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
    }

    /** The campground's business email, else its owners' and admins' logins. */
    private function staffRecipients(EngageOrganizationLocation $organization): array
    {
        if ($organization->business_email) {
            return [$organization->business_email];
        }

        return $organization->users()->get()
            ->filter(fn (User $user) => $user->hasAnyRole(User::ROLE_OWNER, User::ROLE_ADMIN) && $user->email)
            ->pluck('email')->unique()->values()->all();
    }
}
