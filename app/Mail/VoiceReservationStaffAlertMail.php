<?php

namespace App\Mail;

use App\Mail\Concerns\SendsFromOrganization;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the campground that the Voice AI agent took a reservation request
 * it could not book, so staff call the guest back.
 */
class VoiceReservationStaffAlertMail extends Mailable
{
    use Queueable, SendsFromOrganization, SerializesModels;

    /**
     * @param  array<string, string>  $details  label => value rows
     */
    public function __construct(
        public string $organizationName,
        public string $reason,
        public array $details,
        public bool $guestTexted,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: $this->organizationFromAddress($this->organizationName),
            subject: 'Call back needed: Voice AI reservation not booked',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.voice.staff-alert',
            with: [
                'organizationName' => $this->organizationName,
                'reason' => $this->reason,
                'details' => $this->details,
                'guestTexted' => $this->guestTexted,
                'reservationsUrl' => rtrim((string) config('app.frontend_url'), '/').'/pos/reservations',
            ],
        );
    }
}
