<?php

namespace App\Services\Voice;

use App\Models\EngageBooking;
use App\Models\EngageCustomer;
use App\Models\EngageOrganizationLocation;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Services\RentalTransactionService;
use App\Support\RecordSource;
use App\Support\VoiceInput;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reservations made by the campground's Lead Connector Voice AI agent
 * (POST /voice/reservations). Same path as a POS card booking: unpaid,
 * Pending, created in Lead Connector straight away with its own invoice
 * (emailed by Lead Connector). Booked via "Voice AI".
 *
 * The agent can't read the response, so every outcome is returned as a
 * plain result; VoiceGuestMessenger texts the guest / alerts staff from it.
 */
class VoiceReservationService
{
    /** The same phone + site + dates within this window returns the existing reservation. */
    public const DUPLICATE_WINDOW_MINUTES = 10;

    /** Fallback sites to try when the chosen one is taken. */
    private const MAX_FALLBACK_TRIES = 3;

    public function __construct(
        private VoiceAvailabilityService $availability,
        private BookingService $bookingService,
        private CustomerService $customerService,
        private RentalTransactionService $rentalTransactionService,
    ) {}

    /**
     * Outcome: created | duplicate | unavailable | invalid | failed.
     *
     * @return array{ok: bool, outcome: string, message: string, booking: ?EngageBooking, requested_site: ?string, fallback: bool, guest: array, customer: ?EngageCustomer, stay: ?array}
     */
    public function book(EngageOrganizationLocation $organization, array $input): array
    {
        $timezone = $organization->timezone ?: (string) config('app.timezone');
        $guest = $this->guest($input);

        $stay = VoiceInput::stay($input, $timezone);
        if (isset($stay['error'])) {
            return $this->result(false, 'invalid', $stay['error'], guest: $guest);
        }

        if (! $guest['phone'] && ! $guest['email']) {
            return $this->result(false, 'invalid', 'I need a phone number or email address for the reservation.', guest: $guest);
        }

        $candidates = $this->availability->candidates($organization, [], null, null);
        $site = $this->matchSite($candidates, $input);
        if (! $site) {
            return $this->result(false, 'invalid', "I couldn't find that site. Please check availability again and choose one of the sites offered.", guest: $guest, stay: $stay);
        }

        $guests = VoiceInput::integer($input['guests'] ?? null);
        $rigLength = VoiceInput::integer($input['rig_length_ft'] ?? null);
        $contactKey = $guest['phone'] ?? $guest['email'];
        $cacheKey = "voice-reservation:{$organization->id}:{$contactKey}:{$site['site_id']}:{$stay['check_in']}:{$stay['check_out']}";

        // One booking at a time per caller/site/dates: a second call waits,
        // then finds the first one's reservation.
        return Cache::lock("lock:{$cacheKey}", 60)->block(30, function () use ($organization, $stay, $guest, $site, $candidates, $guests, $rigLength, $cacheKey) {
            $existing = $this->existingReservation($organization, $cacheKey, $guest, $site['site_id'], $stay);
            if ($existing) {
                return $this->result(true, 'duplicate', $this->bookedMessage($existing, $organization), $existing, $site['name'], $existing->product_id !== $site['site_id'], $guest, $existing->customer, $stay);
            }

            $customer = $this->customerService->findOrCreate(
                array_filter(['name' => $guest['name'], 'email' => $guest['email'], 'phone' => $guest['phone']]),
                $organization->id,
                'Voice AI',
                RecordSource::VOICE_AI,
            );

            foreach ($this->sitesToTry($organization, $site, $candidates, $stay, $guests, $rigLength) as $target) {
                $booking = $this->tryCreate($organization, $target, $customer->id, $stay, $guests, $rigLength, $guest['notes']);

                if ($booking === 'lead_connector_failed') {
                    return $this->result(false, 'failed', "The reservation couldn't be completed in our booking system. The campground will call you to finish it.", requestedSite: $site['name'], guest: $guest, customer: $customer, stay: $stay);
                }

                if ($booking instanceof EngageBooking) {
                    Cache::put($cacheKey, $booking->id, now()->addMinutes(self::DUPLICATE_WINDOW_MINUTES));

                    return $this->result(true, 'created', $this->bookedMessage($booking, $organization), $booking, $site['name'], $target['site_id'] !== $site['site_id'], $guest, $customer, $stay);
                }
            }

            return $this->result(false, 'unavailable', "{$site['name']} is no longer available for those dates and no similar site is open. The campground will call you.", requestedSite: $site['name'], guest: $guest, customer: $customer, stay: $stay);
        });
    }

    /** @return array{name: string, first_name: ?string, last_name: ?string, phone: ?string, email: ?string, notes: ?string} */
    private function guest(array $input): array
    {
        $first = trim((string) ($input['first_name'] ?? ''));
        $last = trim((string) ($input['last_name'] ?? ''));
        $name = trim($first.' '.$last) ?: trim((string) ($input['name'] ?? ''));

        return [
            'name' => $name !== '' ? $name : 'Voice AI Guest',
            'first_name' => $first ?: null,
            'last_name' => $last ?: null,
            'phone' => VoiceInput::phone($input['phone'] ?? null),
            'email' => VoiceInput::email($input['email'] ?? null),
            'notes' => trim((string) ($input['notes'] ?? '')) ?: null,
        ];
    }

    /**
     * The site the caller chose: site_id (from the availability answer), else
     * site_name matched on its number ("site 2") and words ("lakeside tent").
     */
    public function matchSite(Collection $candidates, array $input): ?array
    {
        $siteId = trim((string) ($input['site_id'] ?? ''));
        if ($siteId !== '') {
            $match = $candidates->first(fn ($c) => $c['site_id'] === $siteId || $c['rental']->id === $siteId);
            if ($match) {
                return $match;
            }
        }

        $wanted = $this->words($input['site_name'] ?? ($siteId !== '' ? $siteId : ''));
        if ($wanted === []) {
            return null;
        }

        $numbers = array_values(array_filter($wanted, 'ctype_digit'));
        $words = array_values(array_diff($wanted, $numbers, ['site', 'sites', 'the', 'a', 'number', 'no', 'spot', 'campsite']));

        $scored = $candidates->map(function ($c) use ($numbers, $words) {
            $have = $this->words($c['name']);
            if ($numbers !== [] && array_diff($numbers, $have) !== []) {
                return null;
            }
            $hits = count(array_intersect($words, $have));
            if ($numbers === [] && $hits === 0) {
                return null;
            }

            return ['candidate' => $c, 'score' => $hits];
        })->filter()->sortByDesc('score')->values();

        if ($scored->isEmpty()) {
            return null;
        }

        // Ambiguous ("lakeside" when two lakeside sites match equally, no number): refuse.
        if ($numbers === [] && $scored->count() > 1 && $scored[0]['score'] === $scored[1]['score']) {
            return null;
        }

        return $scored[0]['candidate'];
    }

    /** @return list<string> */
    private function words(mixed $text): array
    {
        $text = mb_strtolower(VoiceInput::speakable((string) $text));
        preg_match_all('/[a-z]+|\d+/u', $text, $m);

        return array_values(array_unique(array_map(fn ($w) => ctype_digit($w) ? (string) (int) $w : $w, $m[0])));
    }

    private function existingReservation(EngageOrganizationLocation $organization, string $cacheKey, array $guest, string $siteId, array $stay): ?EngageBooking
    {
        $cachedId = Cache::get($cacheKey);
        if ($cachedId && ($booking = EngageBooking::find($cachedId)) && $booking->status !== 'cancelled') {
            return $booking;
        }

        return EngageBooking::where('engage_organization_location_id', $organization->id)
            ->where('source', RecordSource::VOICE_AI)
            ->where('product_id', $siteId)
            ->where('check_in_date', $stay['check_in'])
            ->where('check_out_date', $stay['check_out'])
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', now()->subMinutes(self::DUPLICATE_WINDOW_MINUTES))
            ->whereHas('customer', fn ($q) => $guest['phone']
                ? $q->where('phone', $guest['phone'])
                : $q->whereRaw('LOWER(email) = ?', [$guest['email']]))
            ->latest()
            ->first();
    }

    /**
     * The chosen site first (if it fits the guests and rig), then open sites
     * of the same type that cost no more than the chosen one.
     */
    private function sitesToTry(EngageOrganizationLocation $organization, array $site, Collection $candidates, array $stay, ?int $guests, ?int $rigLength): array
    {
        $rental = $site['rental'];
        $fits = (! $guests || $rental->max_guests === null || $rental->max_guests >= $guests)
            && (! $rigLength || $rental->max_rig_length_ft === null || $rental->max_rig_length_ft >= $rigLength);

        $targets = $fits ? [$site] : [];

        $ceiling = $this->availability->siteTotal($site, $stay['check_in'], $stay['check_out']);
        if (! $site['site_type'] || $ceiling === null) {
            return $targets;
        }

        $fallbacks = collect($this->availability->openSites($organization, $stay['check_in'], $stay['check_out'], [$site['site_type']], $guests, $rigLength))
            ->filter(fn ($o) => $o['site_id'] !== $site['site_id'] && $o['total'] <= $ceiling + 0.001)
            ->take(self::MAX_FALLBACK_TRIES)
            ->all();

        return array_merge($targets, array_values($fallbacks));
    }

    /** The reservation, null when the site turned out to be taken, or 'lead_connector_failed'. */
    private function tryCreate(EngageOrganizationLocation $organization, array $target, string $customerId, array $stay, ?int $guests, ?int $rigLength, ?string $notes): EngageBooking|string|null
    {
        $noteLines = array_filter([
            'Booked by the Voice AI agent.',
            $rigLength ? "Rig length: {$rigLength} ft." : null,
            $notes,
        ]);

        try {
            $booking = $this->bookingService->create([
                'product_id' => $target['site_id'],
                'customer_id' => $customerId,
                'check_in_date' => $stay['check_in'],
                'check_out_date' => $stay['check_out'],
                'quantity' => 1,
                'guests' => $guests,
                'notes' => mb_substr(implode("\n", $noteLines), 0, 2000),
                'payment_method' => 'card',
                'engage_organization_location_id' => $organization->id,
                'created_by' => 'Voice AI',
                'source' => RecordSource::VOICE_AI,
            ], autoConfirm: true);
        } catch (\InvalidArgumentException $e) {
            // Taken since the check, over capacity, or outside its stay limits.
            Log::info('Voice reservation: site not bookable', ['site' => $target['site_id'], 'reason' => $e->getMessage()]);

            return null;
        } catch (Throwable $e) {
            Log::error('Voice reservation: booking failed', ['site' => $target['site_id'], 'error' => $e->getMessage()]);

            return 'lead_connector_failed';
        }

        // A voice booking only counts once it's in Lead Connector (the site
        // must be taken there too); otherwise nothing is kept.
        if (! $booking->ghl_booking_id) {
            Log::error('Voice reservation: not created in Lead Connector, removed', ['booking' => $booking->id]);
            $booking->forceDelete();

            return 'lead_connector_failed';
        }

        $this->rentalTransactionService->createFromBooking($booking, 'card');
        $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);

        return $booking->fresh(['product', 'customer']);
    }

    private function bookedMessage(EngageBooking $booking, EngageOrganizationLocation $organization): string
    {
        $timezone = $organization->timezone ?: (string) config('app.timezone');
        $booking->loadMissing('product');

        return sprintf(
            'Booked %s, %s, %s total. Payment link sent to the guest.',
            VoiceInput::speakable($booking->product?->name ?? 'campsite'),
            VoiceInput::dateRange($booking->check_in_date->toDateString(), $booking->check_out_date->toDateString(), $timezone),
            VoiceInput::money((float) $booking->total_amount),
        );
    }

    private function result(bool $ok, string $outcome, string $message, ?EngageBooking $booking = null, ?string $requestedSite = null, bool $fallback = false, array $guest = [], ?EngageCustomer $customer = null, ?array $stay = null): array
    {
        return compact('ok', 'outcome', 'message', 'booking', 'fallback', 'guest', 'customer', 'stay') + ['requested_site' => $requestedSite];
    }
}
