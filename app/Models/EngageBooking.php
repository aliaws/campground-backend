<?php

namespace App\Models;

use App\Models\Concerns\LinksToWebhookLog;
use App\Support\RecordSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class EngageBooking extends Model
{
    use HasUlids, LinksToWebhookLog, SoftDeletes;

    protected $table = 'engage_bookings';

    /** Where a booking was made — stored in `source`. */
    public const SOURCE_POS = RecordSource::POS;

    public const SOURCE_WEBSITE = RecordSource::WEBSITE;

    public const SOURCE_LEAD_CONNECTOR_WEBHOOK = RecordSource::LEAD_CONNECTOR_WEBHOOK;

    public const SOURCE_LEAD_CONNECTOR_PULL = RecordSource::LEAD_CONNECTOR_PULL;

    public const SOURCE_VOICE_AI = RecordSource::VOICE_AI;

    public const SOURCES = RecordSource::ALL;

    protected $fillable = [
        'customer_id',
        'product_id',
        'product_rental_id',
        'check_in_date',
        'check_out_date',
        'check_in',
        'check_out',
        'booking_start_time',
        'booking_end_time',
        'quantity',
        'guests',
        'notes',
        'base_amount',
        'discount_amount',
        'total_amount',
        'security_deposit_amount',
        'price_breakdown',
        'status',
        'ghl_opportunity_id',
        'ghl_booking_id',
        'ghl_appointment_id',
        'ghl_invoice_id',
        'ghl_invoice_number',
        'ghl_invoice_status',
        'ghl_invoice_url',
        'engage_organization_location_id',
        'created_by',
        'source',
        'deleted_by_user_id',
        'deleted_by',
        'delete_reason',
    ];

    protected function casts(): array
    {
        return [
            'check_in_date' => 'date',
            'check_out_date' => 'date',
            'check_in' => 'datetime',
            'check_out' => 'datetime',
            'quantity' => 'integer',
            'guests' => 'integer',
            'base_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'security_deposit_amount' => 'decimal:2',
            'price_breakdown' => 'json',
        ];
    }

    public function customer(): BelongsTo
    {
        // withTrashed() so a booking's customer info still resolves after
        // the customer is archived (soft-deleted) — otherwise the default
        // belongsTo query excludes it and every list showing this relation
        // (Bookings, Rental Transactions) falls back to "Unknown". See
        // "Customer Archive" under Key Business Logic.
        return $this->belongsTo(EngageCustomer::class)->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(EngageProduct::class);
    }

    /** The rental variant that was booked (null on legacy/local-only rows). */
    public function productRental(): BelongsTo
    {
        return $this->belongsTo(EngageProductRental::class);
    }

    public function organizationLocation(): BelongsTo
    {
        return $this->belongsTo(EngageOrganizationLocation::class, 'engage_organization_location_id');
    }

    /**
     * Retargeted to EngageRentalTransaction as of the 2026-08-10 transactions
     * refactor (was Transaction — that generic table/model no longer
     * exists). The relation name itself is deliberately kept as
     * `transactions` rather than renamed to `rentalTransactions` — this is
     * what lets every existing `->load(['...', 'transactions'])` call site
     * across BookingService/BookingController/CustomerPortalController/
     * GhlService/ReportService keep working unchanged.
     */
    /** Hours an invoice must have gone unpaid before it may be voided (config/booking.php, see canVoidInvoice()). */
    public static function voidInvoiceAfterHours(): int
    {
        return max(0, (int) config('booking.void_invoice_after_hours', 24));
    }

    /** Hours an unpaid booking may stay without any invoice before the scheduled command cancels it (config/booking.php). */
    public static function cancelWithoutInvoiceAfterHours(): int
    {
        return max(1, (int) config('booking.auto_cancel_without_invoice_after_hours', 24));
    }

    /** SQL counterpart of isAwaitingInvoice(), for batch work. */
    public function scopeAwaitingInvoice(Builder $query): Builder
    {
        return $query->whereIn('status', ['pending', 'requested'])
            ->whereNull('ghl_booking_id')
            ->whereNull('ghl_invoice_id')
            ->whereDoesntHave('transactions', fn (Builder $q) => $q->where('status', 'paid'));
    }

    /**
     * Nothing exists in Lead Connector for this booking yet: no calendar
     * booking and no invoice, and it isn't paid, confirmed or cancelled.
     * That is a cash/pay-later booking nobody has collected on, or a
     * booking whose invoice could not be created. Staff can create and send
     * its invoice or cancel it; left alone it is cancelled automatically.
     * Needs `transactions` loaded (isPaid()).
     */
    public function isAwaitingInvoice(): bool
    {
        return in_array($this->status, ['pending', 'requested'], true)
            && empty($this->ghl_booking_id)
            && empty($this->ghl_invoice_id)
            && ! $this->isPaid();
    }

    /**
     * Unpaid, not cancelled, and not in Lead Connector yet: staff can create
     * it there as a Pending (unpaid) booking. Covers old cash bookings with no
     * invoice and online/website bookings that only have a pay link so far.
     * Needs `transactions` loaded (isPaid()).
     */
    public function canCreatePendingInLeadConnector(): bool
    {
        return in_array($this->status, ['pending', 'requested'], true)
            && empty($this->ghl_booking_id)
            && ! in_array($this->ghl_invoice_status, ['paid', 'partially_paid'], true)
            && ! $this->isPaid();
    }

    /**
     * SQL counterpart of hasOpenUnpaidInvoice() — narrows a query to bookings
     * that could have their invoice voided. Only a pre-filter for batch work:
     * each row is still checked by canVoidInvoice() before anything happens.
     */
    public function scopeWithOpenUnpaidInvoice(Builder $query): Builder
    {
        return $query->where('status', '!=', 'cancelled')
            ->whereNotNull('ghl_invoice_id')
            ->where(fn (Builder $q) => $q->whereNull('ghl_invoice_status')->orWhereNotIn('ghl_invoice_status', ['paid', 'void', 'partially_paid']))
            ->whereDoesntHave('transactions', fn (Builder $q) => $q->where('status', 'paid'));
    }

    /**
     * An invoice that can still be acted on: the booking isn't cancelled or
     * paid, and it has a Lead Connector invoice that hasn't been voided.
     * Needs `transactions` loaded (isPaid()).
     */
    public function hasOpenUnpaidInvoice(): bool
    {
        return $this->status !== 'cancelled'
            && ! empty($this->ghl_invoice_id)
            && ! in_array($this->ghl_invoice_status, ['paid', 'void'], true)
            && ! $this->isPaid();
    }

    /** Staff may send the unpaid invoice to the customer again at any time. */
    public function canResendInvoice(): bool
    {
        return $this->hasOpenUnpaidInvoice();
    }

    /**
     * The invoice may be voided (and the booking cancelled) only once it has
     * gone unpaid for the configured hours — 24 by default — and nothing has
     * been paid on it: a partly paid invoice is never voided.
     */
    public function canVoidInvoice(): bool
    {
        return $this->hasOpenUnpaidInvoice()
            && $this->ghl_invoice_status !== 'partially_paid'
            && $this->created_at !== null
            && $this->created_at->lte(now()->subHours(self::voidInvoiceAfterHours()));
    }

    /** Texts and emails sent about this reservation, newest first. */
    public function messages(): HasMany
    {
        return $this->hasMany(EngageBookingMessage::class, 'booking_id')->latest();
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(EngageRentalTransaction::class, 'booking_id');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(EngageRefund::class, 'booking_id');
    }

    /**
     * Paid, not cancelled, but there is no Lead Connector calendar booking
     * for it: the payment went through but creating the booking in Lead
     * Connector failed. Staff fix it (create it there, possibly on other
     * dates or another campsite) or cancel and refund. Needs `transactions`.
     */
    public function isPaidMissingInLeadConnector(): bool
    {
        return $this->status !== 'cancelled'
            && empty($this->ghl_booking_id)
            && $this->isPaid();
    }

    /** SQL counterpart of isPaidMissingInLeadConnector(). */
    public function scopePaidMissingInLeadConnector(Builder $query): Builder
    {
        return $query->where('status', '!=', 'cancelled')
            ->whereNull('ghl_booking_id')
            ->whereHas('transactions', fn (Builder $q) => $q->where('status', 'paid'));
    }

    /**
     * Another booking of the same customer for the same campsite and
     * overlapping dates that does exist in Lead Connector — i.e. the stay
     * was booked there separately, so creating this one too would book the
     * site twice. Usually means the customer paid twice: refund this one.
     */
    public function coveringLeadConnectorBooking(): ?self
    {
        if (! $this->customer_id || ! $this->check_in_date || ! $this->check_out_date) {
            return null;
        }

        return self::query()
            ->where('id', '!=', $this->id)
            ->where('engage_organization_location_id', $this->engage_organization_location_id)
            ->where('customer_id', $this->customer_id)
            ->where('product_id', $this->product_id)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('ghl_booking_id')
            ->where('check_in_date', '<', $this->check_out_date)
            ->where('check_out_date', '>', $this->check_in_date)
            ->first();
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function isPaid(): bool
    {
        $this->loadMissing('transactions');

        return $this->transactions->contains(fn ($t) => $t->isPaid());
    }

    /**
     * What is still owed back to the customer before this reservation may be
     * deleted: the paid amount minus every refund recorded so far. 0 for an
     * unpaid reservation. Needs `transactions`.
     */
    public function amountLeftToRefund(): float
    {
        $this->loadMissing('transactions');
        $paid = (float) $this->transactions->filter(fn ($t) => $t->isPaid())->sum('amount');

        if ($paid <= 0) {
            return 0.0;
        }

        return max(0.0, round($paid - (float) $this->refunds()->sum('amount'), 2));
    }

    /** Owner/admin delete: allowed once nothing is left to refund. Needs `transactions`. */
    public function canBeDeleted(): bool
    {
        return $this->amountLeftToRefund() <= 0;
    }

    /**
     * Public GHL-hosted invoice view page (not gated behind a GHL login,
     * unlike the GHL dashboard invoice URL) — e.g.
     * https://msgr.accuratedigitalsolutions.com/invoice/{ghl_invoice_id}.
     * GHL's invoice API doesn't return this URL directly, so it's derived
     * from the same white-label domain already present on the booking's own
     * `ghl_invoice_url` (the Text2Pay payment link, e.g. .../l/{code}) —
     * this keeps it correct per-tenant without hardcoding any one account's
     * domain.
     */
    public function ghlInvoiceViewUrl(): ?string
    {
        // A POS booking created in Lead Connector has that booking's own
        // invoice, which comes with no pay link; take the domain from any
        // other pay link of the organization (looked up once per request).
        $payLink = $this->ghl_invoice_url;
        if (! $payLink && $this->ghl_invoice_id && $this->engage_organization_location_id) {
            $payLink = self::$organizationPayLinks[$this->engage_organization_location_id]
                ??= (self::payLinkForOrganization($this->engage_organization_location_id) ?? '');
        }

        return self::invoiceViewUrlFor($this->ghl_invoice_id, $payLink ?: null);
    }

    /** @var array<string, string> Organization id => pay link ('' = none), per request. */
    private static array $organizationPayLinks = [];

    /**
     * The public invoice view page for any invoice id, given a pay link
     * (`ghl_invoice_url`) from the same organization to take the white-label
     * domain from. Also used for a transaction whose own booking has no pay
     * link stored (e.g. one synced in from Lead Connector).
     */
    /**
     * Any pay link of this organization, to take the invoice page's domain
     * from when a record has none of its own (the domain is the same for
     * the whole organization).
     */
    public static function payLinkForOrganization(string $locationId): ?string
    {
        return self::where('engage_organization_location_id', $locationId)
            ->whereNotNull('ghl_invoice_url')
            ->latest()
            ->value('ghl_invoice_url')
            ?? EngageProductTransaction::where('engage_organization_location_id', $locationId)
                ->whereNotNull('ghl_invoice_url')
                ->latest()
                ->value('ghl_invoice_url');
    }

    public static function invoiceViewUrlFor(?string $invoiceId, ?string $payLinkUrl): ?string
    {
        if (! $invoiceId || ! $payLinkUrl) {
            return null;
        }

        $host = parse_url($payLinkUrl, PHP_URL_HOST);
        $scheme = parse_url($payLinkUrl, PHP_URL_SCHEME) ?? 'https';

        if (! $host) {
            return null;
        }

        return "{$scheme}://{$host}/invoice/{$invoiceId}";
    }
}
