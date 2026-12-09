<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One text or email sent about a reservation (see the create migration). */
class EngageBookingMessage extends Model
{
    use HasUlids;

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_EMAIL = 'email';

    public const PURPOSE_CONFIRMATION = 'confirmation';

    public const PURPOSE_PAYMENT_LINK = 'payment_link';

    public const PURPOSE_CALLBACK = 'callback';

    public const PURPOSE_STAFF_ALERT = 'staff_alert';

    public const PURPOSE_RELEASED = 'released';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'engage_organization_location_id',
        'booking_id',
        'customer_id',
        'channel',
        'purpose',
        'recipient',
        'body',
        'status',
        'error',
        'provider_message_id',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EngageBooking::class, 'booking_id')->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(EngageCustomer::class, 'customer_id')->withTrashed();
    }
}
