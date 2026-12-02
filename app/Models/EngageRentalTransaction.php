<?php

namespace App\Models;

use App\Models\Concerns\LinksToWebhookLog;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The sole source of truth for every rental/booking transaction — GHL
 * pull/cron, POS bookings, and customer-portal bookings all write here
 * (2026-08-10 refactor; previously this was a GHL-pull-only read ledger,
 * separate from the now-removed generic `transactions` table).
 * `status` holds the same lifecycle the old `transactions.payment_status`
 * did: 'draft'|'pending'|'paid'. `booking_id` links back to the owning
 * `Booking` — `Booking::transactions()` resolves here now.
 */
class EngageRentalTransaction extends Model
{
    use HasUlids, LinksToWebhookLog;

    protected $table = 'engage_rental_transactions';

    protected $fillable = [
        'engage_organization_location_id',
        'ghl_invoice_id',
        'ghl_booking_id',
        'booking_id',
        'customer_id',
        'customer_name',
        'customer_email',
        'product_id',
        'product_rental_id',
        'rental_name',
        'amount',
        'status',
        'payment_method',
        'quantity',
        'unit_price',
        'check_in_date',
        'check_out_date',
        'notes',
        'paid_at',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'quantity' => 'integer',
            'check_in_date' => 'date',
            'check_out_date' => 'date',
            'paid_at' => 'datetime',
            'raw_payload' => 'array',
        ];
    }

    public function customer(): BelongsTo
    {
        // withTrashed() — same reasoning as EngageBooking::customer(), see there.
        return $this->belongsTo(EngageCustomer::class)->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(EngageProduct::class);
    }

    public function productRental(): BelongsTo
    {
        return $this->belongsTo(EngageProductRental::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(EngageBooking::class)->withTrashed();
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(EngageRefund::class, 'rental_transaction_id');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }
}
