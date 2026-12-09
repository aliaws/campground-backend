<?php

namespace App\Services;

use App\Integrations\GHL\GhlServiceDetail;
use App\Models\EngageBooking;
use App\Models\EngageCustomer;
use App\Models\EngageProduct;
use App\Models\EngageProductRental;
use App\Models\EngageRentalTransaction;
use App\Models\User;
use App\Support\RecordSource;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BookingService
{
    public function __construct(
        private GhlBookingService $ghlBookingService,
        private RentalTransactionService $rentalTransactionService,
        private BookingPriceCalculator $priceCalculator,
        private GhlRentalGateway $gateway,
        private RentalResolver $resolver,
    ) {}

    /**
     * Columns the staff Bookings list can sort by (`sort_by`), mapped to
     * how each one is ordered. `record` is the list's own default order
     * (creation time) — the "Record #" column is a row number, not a stored
     * value, so sorting by it means sorting by when the booking was created.
     */
    private const SORTABLE = ['record', 'created', 'customer', 'campsite', 'dates', 'total', 'status', 'paid', 'source'];

    public function list(array $filters = []): LengthAwarePaginator
    {
        $query = EngageBooking::query();

        if (! empty($filters['engage_organization_location_id'])) {
            $query->where('engage_organization_location_id', $filters['engage_organization_location_id']);
        }

        // status / customer_ids / product_ids each accept one value, a
        // comma-separated list, or an array — so the Bookings page can keep
        // its multi-select filters as short, readable URL params.
        if ($statuses = $this->listFilter($filters['status'] ?? null)) {
            $query->whereIn('status', $statuses);
        }

        // Where the booking was made (pos / website / lead_connector).
        if ($sources = $this->listFilter($filters['source'] ?? null)) {
            $query->whereIn('source', RecordSource::expandFilter($sources));
        }

        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', $filters['customer_id']);
        }

        if ($customerIds = $this->listFilter($filters['customer_ids'] ?? null)) {
            $query->whereIn('customer_id', $customerIds);
        }

        if ($productIds = $this->listFilter($filters['product_ids'] ?? null)) {
            $query->whereIn('product_id', $productIds);
        }

        if (! empty($filters['date_from'])) {
            $query->where('check_in_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->where('check_out_date', '<=', $filters['date_to']);
        }

        // stay_from / stay_to (the Bookings page's date-range filter) match
        // any booking whose stay overlaps the range — unlike date_from /
        // date_to above, which require the stay to sit fully inside it.
        if (! empty($filters['stay_from'])) {
            $query->where('check_out_date', '>=', $filters['stay_from']);
        }

        if (! empty($filters['stay_to'])) {
            $query->where('check_in_date', '<=', $filters['stay_to']);
        }

        // When the booking was made (whole days, inclusive on both ends).
        if (! empty($filters['created_from'])) {
            $query->whereDate('created_at', '>=', $filters['created_from']);
        }

        if (! empty($filters['created_to'])) {
            $query->whereDate('created_at', '<=', $filters['created_to']);
        }

        // When the booking was paid (paid_at of its paid rental transaction),
        // as whole days in the caller's timezone. This is exactly what the
        // dashboard's Booking Revenue cards add up, so a card's link lists
        // the bookings behind its total — cancelled/unpaid ones never match.
        if (! empty($filters['paid_from']) || ! empty($filters['paid_to'])) {
            $timezone = in_array($filters['timezone'] ?? null, timezone_identifiers_list(), true)
                ? $filters['timezone']
                : config('app.timezone');

            $query->whereHas('transactions', function ($q) use ($filters, $timezone) {
                $q->where('status', 'paid');

                if (! empty($filters['paid_from'])) {
                    $q->where('paid_at', '>=', Carbon::parse($filters['paid_from'], $timezone)->startOfDay()->utc());
                }

                if (! empty($filters['paid_to'])) {
                    $q->where('paid_at', '<', Carbon::parse($filters['paid_to'], $timezone)->addDay()->startOfDay()->utc());
                }
            });
        }

        // Same definition of "paid" the frontend's isPaid() uses: at least
        // one linked rental transaction with status 'paid'.
        $paid = fn ($q) => $q->where('status', 'paid');
        if (($filters['payment_status'] ?? null) === 'paid') {
            $query->whereHas('transactions', $paid);
        } elseif (($filters['payment_status'] ?? null) === 'unpaid') {
            $query->whereDoesntHave('transactions', $paid);
        }

        // Paid bookings that never reached Lead Connector (see EngageBooking::isPaidMissingInLeadConnector()).
        if (($filters['lead_connector'] ?? null) === 'missing') {
            $query->paidMissingInLeadConnector();
        }

        $this->applySort($query, $filters['sort_by'] ?? null, $filters['sort_dir'] ?? null);

        return $query->with(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions', 'organizationLocation'])
            ->withSum('refunds as refunded_amount', 'amount')
            ->paginate($filters['per_page'] ?? 15);
    }

    /** Normalizes a single value, a comma-separated string, or an array into a clean list of strings. */
    private function listFilter(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn ($v) => is_scalar($v) ? trim((string) $v) : '',
            $value
        ), fn ($v) => $v !== ''));
    }

    private function applySort(Builder $query, mixed $sortBy, mixed $sortDir): void
    {
        $sortBy = in_array($sortBy, self::SORTABLE, true) ? $sortBy : 'record';
        $dir = $sortDir === 'asc' ? 'asc' : 'desc';
        $bookings = $query->getModel()->getTable();

        match ($sortBy) {
            'customer' => $query->orderBy(
                EngageCustomer::withTrashed()->select('name')->whereColumn('id', "{$bookings}.customer_id")->limit(1),
                $dir
            ),
            'campsite' => $query->orderBy(
                EngageProduct::withTrashed()->select('name')->whereColumn('id', "{$bookings}.product_id")->limit(1),
                $dir
            ),
            'dates' => $query->orderBy('check_in_date', $dir)->orderBy('check_out_date', $dir),
            'total' => $query->orderBy('total_amount', $dir),
            'status' => $query->orderBy('status', $dir),
            'source' => $query->orderBy('source', $dir),
            'paid' => $query->orderBy(
                EngageRentalTransaction::selectRaw('count(*)')
                    ->whereColumn('booking_id', "{$bookings}.id")
                    ->where('status', 'paid'),
                $dir
            ),
            default => null,
        };

        // Always finish on creation time (+ id) so rows with equal sort
        // values keep a stable order from one page to the next.
        // ('created' is the Created At column — the same order as 'record'.)
        $tieDir = in_array($sortBy, ['record', 'created'], true) ? $dir : 'desc';
        $query->orderBy("{$bookings}.created_at", $tieDir)->orderBy("{$bookings}.id", $tieDir);
    }

    /**
     * Price a booking without creating it. Pricing rules, duration bounds and
     * the stock ceiling all come LIVE from GHL (via the gateway's short cache);
     * only the overlapping-booking count is local. Never throws on
     * insufficient stock — returns remaining_quantity/is_available so the UI
     * can show "2 of 3 available" instead of an error. Duration violations
     * still throw (hard validation), and GHL being unreachable throws a
     * RuntimeException the controllers turn into a friendly 422.
     */
    public function quote(EngageProduct $product, EngageProductRental $rental, string $checkIn, string $checkOut, int $quantity = 1): array
    {
        $detail = $this->gateway->fetchRentalDetail($rental);

        return $this->quoteFromDetail($detail, $rental, $checkIn, $checkOut, $quantity);
    }

    private function quoteFromDetail(GhlServiceDetail $detail, EngageProductRental $rental, string $checkIn, string $checkOut, int $quantity): array
    {
        $this->assertDurationAllowed($detail, $checkIn, $checkOut);

        $remaining = $this->remainingStock($rental, $detail->quantity(), $checkIn, $checkOut);

        return $this->priceCalculator->quote($detail->pricingRule(), $checkIn, $checkOut, $quantity) + [
            'remaining_quantity' => $remaining,
            'is_available' => $remaining === null || $remaining >= $quantity,
        ];
    }

    /**
     * Units still bookable for this date range — null means unlimited. Stock
     * ceiling comes from the live GHL detail; bookings are counted locally
     * per rental variant (each variant's stock is independent).
     */
    public function remainingStock(EngageProductRental $rental, ?int $stock, string $checkIn, string $checkOut): ?int
    {
        if ($stock === null) {
            return null;
        }

        $booked = (int) EngageBooking::where('product_rental_id', $rental->id)
            ->where('status', '!=', 'cancelled')
            ->where('check_in_date', '<', $checkOut)
            ->where('check_out_date', '>', $checkIn)
            ->sum('quantity');

        return max($stock - $booked, 0);
    }

    /**
     * $data['product_id'] may be a products.id (default variant) or a
     * product_rentals.id (other variants) — resolved here; the booking
     * always stores product_id = base listing + product_rental_id = variant,
     * plus a snapshot of the GHL booking times taken at creation.
     *
     * @param  bool  $autoConfirm  When true (staff/POS-created, default), the booking is
     *                             created in Lead Connector straight away, unpaid, for every payment method, so the
     *                             site shows as taken there with payment Pending: cash gets no email (paid later via
     *                             payCash()), card/online gets Lead Connector's invoice emailed. When false
     *                             (customer-submitted on the website), it's created as a 'requested' record with a
     *                             Text2Pay invoice — the calendar booking follows once paid (autoConfirmAfterPayment()).
     */
    public function create(array $data, bool $autoConfirm = true): EngageBooking
    {
        $resolved = $this->resolver->resolve($data['product_id'], $data['engage_organization_location_id']);

        if (! $resolved) {
            throw new \InvalidArgumentException('Product must be a bookable service for reservations.');
        }

        [$product, $rental] = $resolved;
        $quantity = (int) ($data['quantity'] ?? 1);

        if (! empty($data['guests']) && $rental->max_guests !== null && (int) $data['guests'] > (int) $rental->max_guests * max($quantity, 1)) {
            throw new \InvalidArgumentException("This campsite takes at most {$rental->max_guests} guests.");
        }

        $detail = $this->gateway->fetchRentalDetail($rental);
        $quote = $this->quoteFromDetail($detail, $rental, $data['check_in_date'], $data['check_out_date'], $quantity);

        if (! $quote['is_available']) {
            throw new \InvalidArgumentException(
                "Not available for the selected dates. Remaining quantity: {$quote['remaining_quantity']}."
            );
        }

        // createBooking() sends overrideAvailability:true, so ask Lead Connector
        // first — it may hold bookings we haven't pulled yet. Website bookings
        // are only created in Lead Connector after payment (unchanged).
        if ($autoConfirm) {
            $this->assertFreeInLeadConnector($rental, $detail, $data['check_in_date'], $data['check_out_date'], $quantity);
        }

        $booking = EngageBooking::create(array_merge($data, [
            'product_id' => $product->id,
            'product_rental_id' => $rental->id,
            'quantity' => $quantity,
            'booking_start_time' => $detail->bookingStartTime(),
            'booking_end_time' => $detail->bookingEndTime(),
            'base_amount' => $quote['subtotal'],
            'discount_amount' => $quote['discount_amount'],
            'total_amount' => $quote['total_amount'],
            'security_deposit_amount' => $quote['security_deposit_amount'],
            'price_breakdown' => $quote,
            'status' => $autoConfirm ? 'pending' : 'requested',
        ]));

        if ($autoConfirm) {
            // POS: created in Lead Connector now, unpaid (its payment status
            // stays Pending until the invoice is paid). Cash: no email, the
            // payment is recorded on this invoice when collected (payCash()).
            // Card/online: Lead Connector emails its invoice to the customer.
            $isCash = ($data['payment_method'] ?? null) === 'cash';

            try {
                $this->createInLeadConnectorOnce(
                    $booking,
                    fn (EngageBooking $b) => $this->ghlBookingService->createBooking($b, skipPaymentEmail: $isCash),
                );
            } catch (\Exception $e) {
                Log::error('Lead Connector booking creation failed', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        } else {
            try {
                $this->ghlBookingService->createText2PayInvoice($booking);
                $this->rentalTransactionService->createFromBooking($booking);
                $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);
            } catch (\Exception $e) {
                Log::error('Lead Connector Text2Pay invoice creation failed', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $booking->fresh()->load(['customer', 'product', 'productRental']);
    }

    /**
     * Turns a customer-submitted 'requested' booking into a real one: syncs the
     * contact to GHL, creates the GHL booking + invoice (which emails the payment
     * link), marks it confirmed, and creates the local transaction record. This is
     * the ONLY path that should ever move a booking out of 'requested'.
     */
    public function confirm(EngageBooking $booking): EngageBooking
    {
        if ($booking->status !== 'requested') {
            throw new \InvalidArgumentException('Only requested reservations can be confirmed this way.');
        }

        if (! $this->createInLeadConnectorOnce($booking, fn (EngageBooking $b) => $this->ghlBookingService->createBooking($b))) {
            throw new \InvalidArgumentException('This reservation is being created in Lead Connector right now. Refresh in a moment.');
        }
        $booking->update(['status' => 'confirmed']);
        $this->rentalTransactionService->createFromBooking($booking);
        $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    /**
     * Retries the Text2Pay invoice for a 'requested' ('card'/online) booking
     * that never got one — the known gap where create()'s else branch (see
     * above) swallows a GHL failure into a log line, leaving a booking that
     * came back 201 with no invoice/transaction and no way for the customer
     * to pay. Unlike confirm() above, this does NOT skip straight to a real
     * GHL calendar booking + 'confirmed' status — it retries the *original*
     * step (create the invoice, leave the booking 'requested' awaiting the
     * customer's online payment), exactly as if create() had succeeded the
     * first time.
     *
     * Guarded on no invoice already existing — createText2PayInvoice()
     * would otherwise create a genuine duplicate invoice for a booking that
     * already has one, and createFromBooking() has no dedupe of its own
     * (always inserts a new row).
     */
    public function retryInvoice(EngageBooking $booking): EngageBooking
    {
        if ($booking->status !== 'requested') {
            throw new \InvalidArgumentException('Only a requested reservation can have its invoice retried.');
        }

        if ($booking->ghl_invoice_id || $booking->ghl_invoice_url) {
            throw new \InvalidArgumentException('This reservation already has an invoice.');
        }

        $this->ghlBookingService->createText2PayInvoice($booking);
        $this->rentalTransactionService->createFromBooking($booking);
        $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    /**
     * Staff "Create & Send": for an unpaid booking that has nothing in Lead
     * Connector yet (see EngageBooking::isAwaitingInvoice()). POS bookings get
     * their Lead Connector booking created (unpaid, invoice emailed); website
     * bookings get the pay-link invoice, which Lead Connector emails, and
     * from then on the booking is an ordinary online-payment booking:
     * `requested`, one unpaid card transaction, confirmed once it is paid.
     *
     * The invoice comes first: if Lead Connector refuses or can't be
     * reached, nothing changes locally. An existing unpaid transaction (a
     * cash booking has one) is switched to card instead of adding a second.
     */
    public function createAndSendInvoice(EngageBooking $booking): EngageBooking
    {
        $booking->loadMissing(['transactions', 'customer']);

        if (! $booking->isAwaitingInvoice()) {
            throw new \InvalidArgumentException('Only an unpaid reservation that has no invoice yet can have one created.');
        }

        if (! $booking->customer?->email) {
            throw new \InvalidArgumentException('This customer has no email address to send the invoice to.');
        }

        if ($booking->source === EngageBooking::SOURCE_WEBSITE) {
            // Website bookings keep their flow: a pay link, calendar booking after payment.
            $this->ghlBookingService->createText2PayInvoice($booking);
            $booking->update(['status' => 'requested']);
        } else {
            // POS: create the Lead Connector booking now, unpaid, and email its invoice.
            $rental = $booking->productRental;
            if ($rental) {
                $this->assertFreeInLeadConnector(
                    $rental,
                    $this->gateway->fetchRentalDetail($rental),
                    $booking->check_in_date->format('Y-m-d'),
                    $booking->check_out_date->format('Y-m-d'),
                    max((int) $booking->quantity, 1),
                );
            }
            if (! $this->createInLeadConnectorOnce($booking, fn (EngageBooking $b) => $this->ghlBookingService->createBooking($b))) {
                throw new \InvalidArgumentException('This reservation is already being created in Lead Connector. Refresh in a moment.');
            }
            $booking = $booking->fresh();
        }

        $transaction = $booking->transactions()->latest()->first();
        if ($transaction) {
            $transaction->update(['payment_method' => 'card']);
        } else {
            $this->rentalTransactionService->createFromBooking($booking);
        }
        $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    /**
     * Staff "Create Pending Booking": puts an unpaid booking that isn't in Lead
     * Connector yet (see EngageBooking::canCreatePendingInLeadConnector()) there
     * as a booked, payment-Pending booking, so the site shows as taken.
     *
     * Lead Connector's booking brings its own invoice, which becomes the
     * booking's invoice. If the booking already had a pay link (online/website),
     * that old invoice is voided so it can't be paid twice, and the new invoice
     * is emailed instead. Cash bookings get no email. If the old invoice can't
     * be voided, the booking is still created and the old invoice id is
     * returned so staff can void it in Lead Connector.
     *
     * @return array{0: EngageBooking, 1: ?string} the booking and, when voiding failed, the old invoice id
     */
    public function createPendingInLeadConnector(EngageBooking $booking): array
    {
        $booking->loadMissing(['transactions', 'customer', 'productRental']);

        if (! $booking->canCreatePendingInLeadConnector()) {
            throw new \InvalidArgumentException('Only an unpaid, not cancelled reservation that is not in Lead Connector yet can be created there as Pending.');
        }

        $rental = $booking->productRental;
        if (! $rental) {
            throw new \InvalidArgumentException('This reservation has no campsite linked to Lead Connector.');
        }

        $this->assertFreeInLeadConnector(
            $rental,
            $this->gateway->fetchRentalDetail($rental),
            $booking->check_in_date->format('Y-m-d'),
            $booking->check_out_date->format('Y-m-d'),
            max((int) $booking->quantity, 1),
        );

        $oldInvoiceId = $booking->ghl_invoice_id;
        $hadPayLink = (bool) $booking->ghl_invoice_url;
        $isCash = $booking->transactions()->latest()->value('payment_method') === 'cash';

        // Cash: no email. Otherwise email the new invoice, but only once the
        // old pay link is voided (below), so the customer never has two.
        $created = $this->createInLeadConnectorOnce(
            $booking,
            fn (EngageBooking $b) => $this->ghlBookingService->createBooking($b, skipPaymentEmail: true),
        );

        if (! $created) {
            throw new \InvalidArgumentException('This reservation is already being created in Lead Connector. Refresh in a moment.');
        }

        $booking = $booking->fresh();
        if (! $booking->ghl_booking_id) {
            throw new \RuntimeException('Lead Connector did not return a reservation.');
        }

        $updates = ['status' => 'pending'];
        if ($hadPayLink && $booking->ghl_invoice_id !== $oldInvoiceId) {
            // The old pay link belongs to the invoice being replaced.
            $updates['ghl_invoice_url'] = null;
        }
        $booking->update($updates);
        $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);

        $voidFailedFor = null;
        if ($oldInvoiceId && $oldInvoiceId !== $booking->ghl_invoice_id) {
            try {
                $this->ghlBookingService->voidInvoiceById($booking, $oldInvoiceId);
            } catch (\Exception $e) {
                $voidFailedFor = $oldInvoiceId;
                Log::error('Could not void the old invoice after creating the booking in Lead Connector', [
                    'booking_id' => $booking->id,
                    'old_invoice_id' => $oldInvoiceId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (! $isCash && $voidFailedFor === null) {
            $this->ghlBookingService->sendInvoicePaymentEmail($booking);
        }

        return [$booking->fresh()->load(['customer', 'product', 'transactions']), $voidFailedFor];
    }

    /**
     * Staff fix for a paid booking that never reached Lead Connector (see
     * EngageBooking::isPaidMissingInLeadConnector()): creates the calendar
     * booking for the dates already paid for. The new invoice Lead Connector
     * makes with it is recorded as paid at once, so the customer isn't asked
     * to pay twice — the same steps autoConfirmAfterPayment() runs.
     *
     * Refused when the same stay already exists in Lead Connector as another
     * booking (refund this one instead) or the site isn't free there.
     */
    public function createMissingInLeadConnector(EngageBooking $booking): EngageBooking
    {
        $booking->loadMissing(['transactions', 'productRental']);
        $this->assertFixableInLeadConnector($booking);

        if (! $booking->productRental
            || ! $this->ghlBookingService->isRentalAvailable(
                $booking->productRental,
                $booking->check_in_date->format('Y-m-d'),
                $booking->check_out_date->format('Y-m-d'),
                (int) $booking->quantity,
                $booking->booking_start_time,
                $booking->booking_end_time,
            )) {
            throw new \InvalidArgumentException('This campsite is not free in Lead Connector for these dates. Change the dates or campsite, or cancel and refund.');
        }

        if (! $this->createInLeadConnectorOnce($booking, fn (EngageBooking $b) => $this->ghlBookingService->createBooking($b, recordPaymentAs: 'card'))) {
            throw new \InvalidArgumentException('This reservation is being created in Lead Connector right now. Refresh in a moment.');
        }

        return $this->finishLeadConnectorFix($booking);
    }

    /**
     * Creates the Lead Connector calendar booking for $booking at most once.
     * Lead Connector sends each InvoicePaid webhook twice, and the customer
     * confirmation page re-checks the invoice every few seconds, so several
     * requests can get here at the same moment for one booking — each one
     * used to create its own calendar booking and invoice.
     *
     * Only the request holding the lock runs $create, and it re-reads the
     * booking first, so it skips the call when an earlier request already
     * created it. Returns false when another request holds the lock (it is
     * creating the booking right now); true otherwise.
     */
    private function createInLeadConnectorOnce(EngageBooking $booking, callable $create): bool
    {
        $lock = Cache::lock('booking:lead-connector-create:'.$booking->id, 120);

        if (! $lock->get()) {
            return false;
        }

        try {
            $booking->refresh();

            if (empty($booking->ghl_booking_id)) {
                $create($booking);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Same fix on other dates and/or another campsite (an offer agreed with
     * the customer). The amounts the customer paid are kept as they are.
     * Checked locally and in Lead Connector first; if creating the booking
     * in Lead Connector still fails, the booking goes back to what it was.
     */
    /**
     * Refuses a POS booking when Lead Connector says the site is taken for
     * these dates. If Lead Connector can't be asked (outage), the booking
     * goes ahead on our own availability check; creating it there will then
     * fail and it is flagged "not in Lead Connector".
     */
    private function assertFreeInLeadConnector(EngageProductRental $rental, GhlServiceDetail $detail, string $checkIn, string $checkOut, int $quantity): void
    {
        try {
            $free = $this->ghlBookingService->isRentalAvailable(
                $rental, $checkIn, $checkOut, $quantity, $detail->bookingStartTime(), $detail->bookingEndTime(),
            );
        } catch (\Exception $e) {
            Log::warning('Lead Connector availability check failed; using local availability only', [
                'product_rental_id' => $rental->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if (! $free) {
            throw new \InvalidArgumentException('This campsite is already booked in Lead Connector for the selected dates.');
        }
    }

    public function moveAndCreateInLeadConnector(EngageBooking $booking, string $campsiteId, string $checkIn, string $checkOut): EngageBooking
    {
        $booking->loadMissing(['transactions', 'product', 'productRental']);
        $this->assertFixableInLeadConnector($booking);

        if ($checkOut <= $checkIn) {
            throw new \InvalidArgumentException('Check-out must be after check-in.');
        }

        $resolved = $this->resolver->resolve($campsiteId, $booking->engage_organization_location_id);
        if (! $resolved) {
            throw new \InvalidArgumentException('That campsite was not found.');
        }
        [$product, $rental] = $resolved;

        $detail = $this->gateway->fetchRentalDetail($rental);
        $quantity = max((int) $booking->quantity, 1);

        // Local check, not counting this booking itself.
        if ($detail->quantity() !== null) {
            $booked = (int) EngageBooking::where('product_rental_id', $rental->id)
                ->where('id', '!=', $booking->id)
                ->where('status', '!=', 'cancelled')
                ->where('check_in_date', '<', $checkOut)
                ->where('check_out_date', '>', $checkIn)
                ->sum('quantity');

            if ($detail->quantity() - $booked < $quantity) {
                throw new \InvalidArgumentException('This campsite is already booked for those dates.');
            }
        }

        $startTime = $detail->bookingStartTime();
        $endTime = $detail->bookingEndTime();

        if (! $this->ghlBookingService->isRentalAvailable($rental, $checkIn, $checkOut, $quantity, $startTime, $endTime)) {
            throw new \InvalidArgumentException('This campsite is not free in Lead Connector for those dates.');
        }

        $original = $booking->only(['product_id', 'product_rental_id', 'check_in_date', 'check_out_date', 'booking_start_time', 'booking_end_time', 'notes']);
        $from = trim(($booking->product?->name ?? 'campsite').', '.$booking->check_in_date->format('M j').' – '.$booking->check_out_date->format('M j, Y'));

        $booking->update([
            'product_id' => $product->id,
            'product_rental_id' => $rental->id,
            'check_in_date' => $checkIn,
            'check_out_date' => $checkOut,
            'booking_start_time' => $startTime,
            'booking_end_time' => $endTime,
            'notes' => trim(($booking->notes ? $booking->notes."\n" : '')."Moved by staff from {$from}; amount paid kept."),
        ]);
        $booking->unsetRelation('product')->unsetRelation('productRental');

        try {
            $this->ghlBookingService->createBooking($booking, recordPaymentAs: 'card');
        } catch (\Exception $e) {
            $booking->update($original);

            throw $e;
        }

        $booking->transactions()->update([
            'product_id' => $product->id,
            'product_rental_id' => $rental->id,
            'rental_name' => $rental->name ?? $product->name,
            'check_in_date' => $checkIn,
            'check_out_date' => $checkOut,
        ]);

        return $this->finishLeadConnectorFix($booking);
    }

    private function assertFixableInLeadConnector(EngageBooking $booking): void
    {
        if (! $booking->isPaidMissingInLeadConnector()) {
            throw new \InvalidArgumentException('Only a paid reservation that is missing in Lead Connector can be fixed this way.');
        }

        if ($covering = $booking->coveringLeadConnectorBooking()) {
            throw new \InvalidArgumentException(
                'This stay is already booked in Lead Connector as another reservation (#'.strtoupper(substr($covering->id, -8)).'). The customer probably paid twice: cancel and refund this one instead.'
            );
        }
    }

    private function finishLeadConnectorFix(EngageBooking $booking): EngageBooking
    {
        $booking = $booking->fresh() ?? $booking;
        $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);

        if ($booking->status !== 'confirmed') {
            $booking->update(['status' => 'confirmed']);
        }

        return $booking->fresh()->load(['customer', 'product', 'productRental', 'transactions']);
    }

    /**
     * Staff "Cancel" (and the scheduled command) for a booking that never
     * got an invoice: cancels it locally, which frees its dates. There is
     * nothing in Lead Connector to undo.
     */
    public function cancelWithoutInvoice(EngageBooking $booking): EngageBooking
    {
        $booking->loadMissing('transactions');

        if (! $booking->isAwaitingInvoice()) {
            throw new \InvalidArgumentException('Only an unpaid reservation that has no invoice yet can be cancelled this way.');
        }

        $booking->update(['status' => 'cancelled']);

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    /**
     * Staff "send the invoice again": re-emails the customer the existing
     * unpaid invoice (same pay link — no new invoice is created).
     */
    public function resendInvoice(EngageBooking $booking): EngageBooking
    {
        $booking->loadMissing(['transactions', 'customer']);

        if (! $booking->canResendInvoice()) {
            throw new \InvalidArgumentException('Only an unpaid reservation with an open invoice can have its invoice sent again.');
        }

        if (! $booking->customer?->email) {
            throw new \InvalidArgumentException('This customer has no email address to send the invoice to.');
        }

        $this->ghlBookingService->resendInvoice($booking);

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    /**
     * Staff "void invoice": for an invoice that has gone unpaid for 24 hours
     * or more. Voids it in Lead Connector (its pay link stops working) and
     * cancels the booking, which frees the dates again.
     *
     * The void comes first and is not best-effort: if Lead Connector refuses
     * or can't be reached, nothing changes locally — otherwise the booking
     * would read "cancelled" here while the customer could still pay the
     * live invoice. Removing the calendar booking afterwards (only the
     * cash/pay-later flow has one before payment) is best-effort, the same
     * as every other cancellation.
     */
    public function voidInvoice(EngageBooking $booking): EngageBooking
    {
        $booking->loadMissing('transactions');

        if (! $booking->hasOpenUnpaidInvoice()) {
            throw new \InvalidArgumentException('Only an unpaid reservation with an open invoice can be voided.');
        }

        if (! $booking->canVoidInvoice()) {
            throw new \InvalidArgumentException(
                'An invoice can only be voided once it has been unpaid for '.EngageBooking::voidInvoiceAfterHours().' hours or more.'
            );
        }

        $this->ghlBookingService->voidInvoice($booking);

        return $this->cancelAfterInvoiceVoided($booking);
    }

    /**
     * Releases an unpaid Voice AI reservation after its hold time (Settings,
     * 24 hours by default; bookings:void-unpaid-invoices). Same as the Void
     * button — invoice voided in Lead Connector first, then the reservation
     * cancelled here and in Lead Connector — but without the button's 24-hour
     * minimum, since the campground chose the hold time. The caller checks the
     * invoice against Lead Connector first, so a just-paid one is never voided.
     */
    public function releaseUnpaidVoiceReservation(EngageBooking $booking): EngageBooking
    {
        $booking->loadMissing('transactions');

        if ($booking->source !== EngageBooking::SOURCE_VOICE_AI) {
            throw new \InvalidArgumentException('Only Voice AI reservations are released on the hold time.');
        }

        if (! $booking->hasOpenUnpaidInvoice() || $booking->ghl_invoice_status === 'partially_paid') {
            throw new \InvalidArgumentException('The reservation is paid or has no open unpaid invoice.');
        }

        $this->ghlBookingService->voidInvoice($booking);

        return $this->cancelAfterInvoiceVoided($booking);
    }

    /**
     * The invoice was voided in Lead Connector itself, not through
     * voidInvoice() above — found by Pull Data, the daily sync, a bookings
     * list reload or the InvoiceVoid webhook. Cancels the booking so its
     * dates are bookable again (remainingStock() skips cancelled bookings).
     *
     * A paid booking is never cancelled here: its invoice status is recorded
     * as void and the rest is left for staff, since a refund or a guest who
     * has already checked in can't be decided automatically. Safe to call
     * more than once.
     */
    public function cancelForVoidedInvoice(EngageBooking $booking): EngageBooking
    {
        $booking->loadMissing('transactions');

        if ($booking->isPaid()) {
            if ($booking->ghl_invoice_status !== 'void') {
                $booking->update(['ghl_invoice_status' => 'void']);
                Log::warning('Invoice voided in Lead Connector for a paid booking; booking left as is', [
                    'booking_id' => $booking->id,
                    'ghl_invoice_id' => $booking->ghl_invoice_id,
                ]);
            }

            return $booking;
        }

        // Same local state GhlBookingService::voidInvoice() leaves behind.
        $booking->update(['ghl_invoice_status' => 'void', 'ghl_invoice_url' => null]);

        if ($booking->isCancelled()) {
            return $booking;
        }

        Log::info('Booking cancelled because its invoice was voided in Lead Connector', [
            'booking_id' => $booking->id,
            'ghl_invoice_id' => $booking->ghl_invoice_id,
        ]);

        return $this->cancelAfterInvoiceVoided($booking);
    }

    /** Shared tail of both void paths: cancel locally, then remove the calendar booking (best-effort, only the cash/pay-later flow has one before payment). */
    private function cancelAfterInvoiceVoided(EngageBooking $booking): EngageBooking
    {
        $booking->update(['status' => 'cancelled']);

        if ($booking->ghl_booking_id) {
            try {
                $this->ghlBookingService->cancelBooking($booking);
            } catch (\Exception $e) {
                Log::error('Lead Connector booking removal failed after voiding its invoice', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    /**
     * Auto-confirm a booking whose payment was just marked paid (webhook,
     * invoice reconciliation, cash pay, or RentalTransactionService::confirmPayment()).
     *
     * Applies to both customer/online (`requested`) and staff cash (`pending`)
     * bookings. Tries to create the real GHL calendar booking when missing,
     * but ALWAYS flips local status to `confirmed` once payment is paid —
     * a GHL outage must not leave the booking stuck as Paid + requested.
     *
     * Idempotent / webhook-safe: no-op when already confirmed or cancelled.
     */
    public function autoConfirmAfterPayment(EngageBooking $booking): EngageBooking
    {
        if (in_array($booking->status, ['confirmed', 'cancelled'], true)) {
            return $booking;
        }

        if (! in_array($booking->status, ['requested', 'pending'], true)) {
            return $booking;
        }

        $alreadyInLeadConnector = (bool) $booking->ghl_booking_id;

        // Guard against duplicate real GHL calendar bookings: this runs from
        // the InvoicePaid webhook (which Lead Connector sends twice), live
        // invoice-status reconciliation (the confirmation page polls it),
        // cash pay, and payment-status updates — often at the same moment.
        if (! $booking->ghl_booking_id) {
            try {
                $created = $this->createInLeadConnectorOnce(
                    $booking,
                    fn (EngageBooking $b) => $this->ghlBookingService->createBooking($b, recordPaymentAs: 'card'),
                );

                // Another request is creating it right now and will confirm it.
                if (! $created) {
                    return $booking->fresh()->load(['customer', 'product', 'transactions']);
                }

                $booking = $booking->fresh() ?? $booking;
            } catch (\Exception $e) {
                // Payment is already collected — confirm locally anyway so the
                // booking never sticks at Paid + requested/pending in production
                // when GHL is briefly unreachable or the slot sync fails.
                Log::error('Lead Connector calendar booking failed during auto-confirm after payment', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($booking->status !== 'confirmed') {
            $booking->update(['status' => 'confirmed']);

            // An unpaid POS booking was already created in Lead Connector
            // ("booked", payment Pending); now that it's paid, mark it
            // confirmed there too. A booking created just above by
            // createBooking() is left as Lead Connector made it, as before.
            if ($alreadyInLeadConnector) {
                try {
                    $this->ghlBookingService->updateBookingStatus($booking, 'confirmed');
                } catch (\Exception $e) {
                    Log::error('Lead Connector booking status update after payment failed', [
                        'booking_id' => $booking->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    /**
     * Marks a cash reservation as paid, triggered from the Bookings list's Pay
     * action. A POS cash booking is already in Lead Connector, unpaid (see
     * create()); this records the cash payment on its invoice. A booking that
     * never reached Lead Connector (older bookings, or a failed sync) is
     * created there first when possible.
     * Payment-status update itself triggers autoConfirmAfterPayment(); we still
     * call it explicitly when the transaction was already paid so a stuck
     * Paid + pending/requested row can self-heal on a second Pay click.
     */
    public function payCash(EngageBooking $booking): EngageBooking
    {
        if (! $booking->ghl_booking_id) {
            try {
                $this->createInLeadConnectorOnce(
                    $booking,
                    fn (EngageBooking $b) => $this->ghlBookingService->createBooking($b, skipPaymentEmail: true),
                );
            } catch (\Exception $e) {
                Log::error('Lead Connector booking creation failed (cash pay retry)', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
            $booking = $booking->fresh() ?? $booking;
            $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);
        }

        $transaction = $booking->transactions()->latest()->first();
        if ($transaction && ! $transaction->isPaid()) {
            // confirmPayment() also auto-confirms the linked booking.
            $this->rentalTransactionService->confirmPayment($transaction);
        } else {
            $this->autoConfirmAfterPayment($booking);
        }

        return $booking->fresh()->load(['customer', 'product', 'transactions']);
    }

    public function updateStatus(EngageBooking $booking, string $status): EngageBooking
    {
        if ($booking->status === 'requested' && $status === 'confirmed') {
            throw new \InvalidArgumentException('Use the confirm action to confirm a requested reservation.');
        }

        $booking->update(['status' => $status]);

        try {
            $this->ghlBookingService->updateBookingStatus($booking, $status);
        } catch (\Exception $e) {
            Log::error('Lead Connector booking status update failed', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $booking->fresh()->load(['customer', 'product']);
    }

    /**
     * Record actual customer check-in/check-out times locally. Not synced to GHL.
     * Only allowed when the booking is confirmed and fully paid.
     */
    public function updateCheckInOut(EngageBooking $booking, array $data): EngageBooking
    {
        if ($booking->status !== 'confirmed') {
            throw new \InvalidArgumentException('Check-in/out can only be updated for confirmed reservations.');
        }

        if (! $booking->isPaid()) {
            throw new \InvalidArgumentException('Check-in/out can only be updated after payment is received.');
        }

        $checkIn = $data['check_in'] ?? null;
        $checkOut = $data['check_out'] ?? null;

        if ($checkIn && $checkOut && now()->parse($checkOut)->lt(now()->parse($checkIn))) {
            throw new \InvalidArgumentException('Check-out must be on or after check-in.');
        }

        $booking->update([
            'check_in' => $checkIn,
            'check_out' => $checkOut,
        ]);

        return $booking->fresh()->load(['customer', 'product', 'productRental', 'transactions']);
    }

    /** Enforce the min/max stay length from the live GHL booking config. */
    private function assertDurationAllowed(GhlServiceDetail $detail, string $checkIn, string $checkOut): void
    {
        $nights = max((int) now()->parse($checkIn)->startOfDay()->diffInDays(now()->parse($checkOut)->startOfDay()), 1);
        $unit = $detail->durationUnit() ?? 'day';

        if ($detail->minDuration() && $nights < $detail->minDuration()) {
            throw new \InvalidArgumentException("Minimum stay is {$detail->minDuration()} {$unit}(s).");
        }

        if ($detail->maxDuration() && $nights > $detail->maxDuration()) {
            throw new \InvalidArgumentException("Maximum stay is {$detail->maxDuration()} {$unit}(s).");
        }
    }

    /**
     * Staff edit of a reservation: campsite, dates, guest count, guest
     * details, notes and (unpaid only) price. Availability is checked
     * first, not counting this reservation, so an edit can't double-book.
     *
     * A reservation in Lead Connector is moved there first, the same single
     * booking (GhlBookingService::updateBooking()), and only saved here once
     * that succeeds. Its campsite can't change (Lead Connector doesn't allow it). An unpaid stay moved to other dates or another site is
     * re-priced unless staff set a price; a paid one keeps what was paid.
     * Guests and notes are local; guest details sync to the contact.
     *
     * @param  array{campsite_id?:string, check_in_date?:string, check_out_date?:string, guests?:int|null, notes?:string|null, total_amount?:float|string, customer?:array{name?:string, email?:string|null, phone?:string|null}}  $data
     */
    public function updateReservation(EngageBooking $booking, array $data): EngageBooking
    {
        $booking->loadMissing(['transactions', 'product', 'productRental', 'customer']);

        if ($booking->trashed() || $booking->isCancelled()) {
            throw new \InvalidArgumentException('A cancelled or deleted reservation cannot be edited.');
        }

        $inLeadConnector = ! empty($booking->ghl_booking_id);
        $changes = [];

        // Campsite and dates.
        $product = $booking->product;
        $rental = $booking->productRental;
        if (! empty($data['campsite_id'])) {
            $resolved = $this->resolver->resolve($data['campsite_id'], $booking->engage_organization_location_id);
            if (! $resolved) {
                throw new \InvalidArgumentException('That campsite was not found.');
            }
            [$product, $rental] = $resolved;
        }

        $checkIn = $data['check_in_date'] ?? $booking->check_in_date->toDateString();
        $checkOut = $data['check_out_date'] ?? $booking->check_out_date->toDateString();
        if ($checkOut <= $checkIn) {
            throw new \InvalidArgumentException('Check-out must be after check-in.');
        }

        $moved = ($rental?->id !== $booking->product_rental_id)
            || $checkIn !== $booking->check_in_date->toDateString()
            || $checkOut !== $booking->check_out_date->toDateString();

        // Lead Connector doesn't allow a booking's campsite to change (its own
        // screen locks it; its API accepts it but leaves the old site blocked,
        // checked 2026-12-02). Only dates move there.
        if ($inLeadConnector && $rental?->id !== $booking->product_rental_id) {
            throw new \InvalidArgumentException('Lead Connector doesn\'t allow changing the campsite of a booking. Change the dates here, or cancel and book the new campsite.');
        }

        if ($moved) {
            $this->assertCampsiteFree($booking, $rental, $checkIn, $checkOut);

            $changes += [
                'product_id' => $product->id,
                'product_rental_id' => $rental->id,
                'check_in_date' => $checkIn,
                'check_out_date' => $checkOut,
            ];
        }

        // Guest count, against the (possibly new) campsite's capacity.
        if (array_key_exists('guests', $data)) {
            $guests = $data['guests'] === null ? null : (int) $data['guests'];
            $capacity = $rental?->max_guests;
            if ($guests !== null && $capacity !== null && $guests > (int) $capacity * max((int) $booking->quantity, 1)) {
                throw new \InvalidArgumentException("This campsite takes at most {$capacity} guests.");
            }
            $changes['guests'] = $guests;
        } elseif ($moved && $booking->guests && $rental?->max_guests !== null
            && $booking->guests > (int) $rental->max_guests * max((int) $booking->quantity, 1)) {
            throw new \InvalidArgumentException("The new campsite takes at most {$rental->max_guests} guests; lower the guest count.");
        }

        if (array_key_exists('notes', $data)) {
            $changes['notes'] = $data['notes'];
        }

        // Price: never on a paid reservation.
        $newTotal = null;
        if (array_key_exists('total_amount', $data) && $data['total_amount'] !== null
            && round((float) $data['total_amount'], 2) !== round((float) $booking->total_amount, 2)) {
            if ($booking->isPaid()) {
                throw new \InvalidArgumentException('The price of a paid reservation cannot be changed.');
            }
            if (! empty($booking->ghl_invoice_id) && ! $inLeadConnector) {
                throw new \InvalidArgumentException('Changing the price of a reservation that has a Lead Connector invoice but no Lead Connector booking is not available.');
            }
            $newTotal = round((float) $data['total_amount'], 2);
            $changes['total_amount'] = $newTotal;
        } elseif ($moved && ! $booking->isPaid()) {
            // Unpaid and moved: price it for the new stay (live campsite pricing).
            try {
                $quote = $this->quote($product, $rental, $checkIn, $checkOut, max((int) $booking->quantity, 1));
                $newTotal = round((float) $quote['total_amount'], 2);
                $changes += [
                    'base_amount' => $quote['subtotal'],
                    'discount_amount' => $quote['discount_amount'],
                    'total_amount' => $newTotal,
                    'price_breakdown' => $quote,
                ];
            } catch (\Exception $e) {
                Log::warning('Could not re-price a moved reservation; price kept', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
            }
        }

        // Lead Connector first, from the new values; nothing is saved here if it fails.
        $pushToLeadConnector = $inLeadConnector && ($moved || $newTotal !== null);
        if ($pushToLeadConnector) {
            $booking->fill($changes);
            if ($moved) {
                $booking->setRelation('product', $product)->setRelation('productRental', $rental);
            }

            try {
                $this->ghlBookingService->updateBooking($booking);
            } catch (\Exception $e) {
                $booking->refresh();

                throw $e;
            }
        }

        DB::transaction(function () use ($booking, $changes, $newTotal, $moved, $product, $rental, $checkIn, $checkOut) {
            if ($changes) {
                $booking->update($changes);
            }

            $transactionChanges = [];
            if ($moved) {
                $transactionChanges += [
                    'product_id' => $product->id,
                    'product_rental_id' => $rental->id,
                    'rental_name' => $rental->name ?? $product->name,
                    'check_in_date' => $checkIn,
                    'check_out_date' => $checkOut,
                ];
            }
            if ($transactionChanges) {
                $booking->transactions()->update($transactionChanges);
            }
            if ($newTotal !== null) {
                $booking->transactions()->where('status', '!=', 'paid')->update([
                    'amount' => $newTotal,
                    'unit_price' => round($newTotal / max((int) $booking->quantity, 1), 2),
                ]);
            }
        });

        // Guest details live on the customer (shared by their other reservations).
        if (! empty($data['customer']) && $booking->customer) {
            $booking->customer->update(array_intersect_key($data['customer'], array_flip(['name', 'email', 'phone'])));

            try {
                app(GhlService::class)->syncContactToGhl($booking->customer->fresh(), $booking->engage_organization_location_id);
            } catch (\Exception $e) {
                Log::error('Lead Connector contact sync failed after a reservation edit', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $booking->fresh()->load(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);
    }

    /**
     * Owner/admin delete. A paid reservation must be refunded first (in
     * full); never deleted silently. Lead Connector goes first — the linked
     * booking is deleted there and an unpaid invoice voided, so the site
     * opens up online — and only then is the reservation cancelled and
     * soft-deleted here with who and when. A Lead Connector failure leaves
     * everything unchanged.
     */
    public function deleteReservation(EngageBooking $booking, User $user, ?string $reason = null): void
    {
        $booking->loadMissing('transactions');

        if ($booking->trashed()) {
            throw new \InvalidArgumentException('This reservation is already deleted.');
        }

        $left = $booking->amountLeftToRefund();
        if ($left > 0) {
            throw new \InvalidArgumentException('This reservation is paid. Refund the remaining $'.number_format($left, 2).' first, then delete it.');
        }

        if ($booking->ghl_booking_id) {
            if ($booking->isCancelled()) {
                // Already removed when it was cancelled (e.g. Refund + cancel); a second delete may 404.
                try {
                    $this->ghlBookingService->cancelBooking($booking);
                } catch (\Exception $e) {
                    Log::info('Lead Connector booking of a cancelled reservation could not be deleted (likely already gone)', [
                        'booking_id' => $booking->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            } else {
                $this->ghlBookingService->cancelBooking($booking);
            }
        }

        // Void an unpaid invoice so its pay link dies, unless other campsites
        // of the same Lead Connector order still use it.
        if ($booking->ghl_invoice_id && ! $booking->isPaid()
            && ! in_array($booking->ghl_invoice_status, ['paid', 'void', 'partially_paid'], true)) {
            $sharedWithOthers = EngageBooking::where('ghl_invoice_id', $booking->ghl_invoice_id)
                ->where('id', '!=', $booking->id)
                ->where('status', '!=', 'cancelled')
                ->exists();

            if (! $sharedWithOthers) {
                $this->ghlBookingService->voidInvoice($booking);
            }
        }

        DB::transaction(function () use ($booking, $user, $reason) {
            $booking->update([
                'status' => 'cancelled',
                'deleted_by_user_id' => $user->id,
                'deleted_by' => User::createdByLabel($user, ''),
                'delete_reason' => $reason,
            ]);
            $booking->delete();
        });

        Log::info('Reservation deleted by staff', ['booking_id' => $booking->id, 'user_id' => $user->id]);
    }

    /** Local stock (stored per campsite) and Lead Connector, not counting this booking. */
    private function assertCampsiteFree(EngageBooking $booking, EngageProductRental $rental, string $checkIn, string $checkOut): void
    {
        $quantity = max((int) $booking->quantity, 1);

        if ($rental->quantity !== null) {
            $booked = (int) EngageBooking::where('product_rental_id', $rental->id)
                ->where('id', '!=', $booking->id)
                ->where('status', '!=', 'cancelled')
                ->where('check_in_date', '<', $checkOut)
                ->where('check_out_date', '>', $checkIn)
                ->sum('quantity');

            if ((int) $rental->quantity - $booked < $quantity) {
                throw new \InvalidArgumentException('This campsite is already booked for those dates.');
            }
        }

        try {
            $detail = $this->gateway->fetchRentalDetail($rental);
        } catch (\Exception $e) {
            Log::warning('Lead Connector campsite detail unavailable; using local availability only', [
                'product_rental_id' => $rental->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        foreach ($this->nightsNotHeldYet($booking, $rental, $checkIn, $checkOut) as [$from, $to]) {
            $this->assertFreeInLeadConnector($rental, $detail, $from, $to, $quantity);
        }
    }

    /**
     * The date ranges Lead Connector must be asked about. Its availability
     * check can't leave this booking out, so for a booking already there on
     * the same campsite only the added nights are checked.
     *
     * @return array<int, array{0:string, 1:string}>
     */
    private function nightsNotHeldYet(EngageBooking $booking, EngageProductRental $rental, string $checkIn, string $checkOut): array
    {
        $oldIn = $booking->getOriginal('check_in_date');
        $oldOut = $booking->getOriginal('check_out_date');
        $oldIn = $oldIn instanceof \DateTimeInterface ? $oldIn->format('Y-m-d') : substr((string) $oldIn, 0, 10);
        $oldOut = $oldOut instanceof \DateTimeInterface ? $oldOut->format('Y-m-d') : substr((string) $oldOut, 0, 10);

        $sameHeldSite = $booking->ghl_booking_id && $booking->getOriginal('product_rental_id') === $rental->id && ! $booking->isCancelled();
        if (! $sameHeldSite || $checkOut <= $oldIn || $checkIn >= $oldOut) {
            return [[$checkIn, $checkOut]];
        }

        $ranges = [];
        if ($checkIn < $oldIn) {
            $ranges[] = [$checkIn, $oldIn];
        }
        if ($checkOut > $oldOut) {
            $ranges[] = [$oldOut, $checkOut];
        }

        return $ranges;
    }
}
