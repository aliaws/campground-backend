<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\FormatsPaginatedResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\QuoteBookingRequest;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Requests\UpdateBookingCheckInOutRequest;
use App\Http\Requests\UpdateBookingRequest;
use App\Http\Requests\UpdateBookingStatusRequest;
use App\Http\Resources\BookingMessageResource;
use App\Http\Resources\BookingResource;
use App\Models\EngageBooking;
use App\Models\User;
use App\Services\BookingService;
use App\Services\GhlBookingService;
use App\Services\GhlService;
use App\Services\RentalResolver;
use App\Services\RentalTransactionService;
use App\Support\PermissionMatrix;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingController extends Controller
{
    use FormatsPaginatedResponse;

    public function __construct(
        private BookingService $bookingService,
        private RentalTransactionService $rentalTransactionService,
        private RentalResolver $rentalResolver,
        private GhlBookingService $ghlBookingService,
        private GhlService $ghlService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = array_merge($request->all(), [
            'engage_organization_location_id' => $request->user()->resolveOrganizationLocationId(),
        ]);

        $bookings = $this->bookingService->list($filters);

        // Self-heals a stale payment status the same way show() already does
        // for a single booking — otherwise a booking's GHL invoice can get
        // paid (customer pays the emailed Text2Pay link) and this list would
        // still show "Unpaid" forever unless someone happens to open that one
        // booking's pay page. reconcileInvoiceStatusBatch() applies the exact
        // same per-row logic as reconcileInvoiceStatus() (cheap no-op for
        // anything already paid or without a ghl_invoice_id) but fires the
        // still-unpaid rows' live GHL lookups concurrently instead of one
        // after another — with the staff Bookings list now polling this
        // endpoint automatically while anything is unpaid, sequential calls
        // here would otherwise directly slow down how "live" that polling
        // feels. Only reload relations when the row actually changed (fresh()
        // drops them) — the common already-paid/no-invoice case returns the
        // same instance untouched, so no extra queries are added for the
        // rest of the page.
        $reconciled = $this->ghlService->reconcileInvoiceStatusBatch($bookings->getCollection());
        $bookings->setCollection(collect($reconciled)->map(function (EngageBooking $booking) {
            return $booking->relationLoaded('customer')
                ? $booking
                : $booking->load(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);
        }));

        return response()->json([
            'success' => true,
            'data' => $this->paginatedData($bookings, BookingResource::class),
            'message' => 'Reservations retrieved.',
        ]);
    }

    /** Price a booking (nightly breakdown + rule discounts) without creating it. */
    public function quote(QuoteBookingRequest $request): JsonResponse
    {
        $resolved = $this->rentalResolver->resolve(
            $request->validated('product_id'),
            $request->user()->resolveOrganizationLocationId()
        );

        if (! $resolved) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Service not found.',
            ], 404);
        }

        [$product, $rental] = $resolved;

        try {
            $quote = $this->bookingService->quote(
                $product,
                $rental,
                $request->validated('check_in_date'),
                $request->validated('check_out_date'),
                (int) ($request->validated('quantity') ?? 1)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Live availability is temporarily unavailable. Please try again.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $quote,
            'message' => 'Reservation quote calculated.',
        ]);
    }

    public function store(StoreBookingRequest $request): JsonResponse
    {
        $paymentMethod = $request->validated('payment_method') ?? 'card';

        try {
            // POS bookings (cash or card) are created in Lead Connector straight
            // away, unpaid — see BookingService::create().
            $booking = $this->bookingService->create(
                $request->validated() + [
                    'engage_organization_location_id' => $request->user()->resolveOrganizationLocationId(),
                    'created_by' => User::createdByLabel($request->user(), ''),
                    'source' => EngageBooking::SOURCE_POS,
                ],
                autoConfirm: true,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $e->getMessage(),
            ], 422);
        }

        $this->rentalTransactionService->createFromBooking($booking, $paymentMethod);
        $this->rentalTransactionService->syncGhlInvoiceIdFromBooking($booking);

        // createBooking() failures are logged, not thrown, so the local row is
        // always kept; it is then flagged "not in Lead Connector" with a retry.
        $ghlSyncFailed = ! $booking->ghl_booking_id;

        $booking->load(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => $ghlSyncFailed
                ? 'Reservation saved, but creating it in Lead Connector failed. Use "Create & Send Invoice" on the reservation to retry.'
                : ($paymentMethod === 'cash'
                    ? 'Reservation created in Lead Connector as unpaid. Record the cash payment from the Reservations list when it is collected.'
                    : 'Reservation created in Lead Connector as unpaid and the invoice was emailed to the customer.'),
        ], 201);
    }

    public function show(Request $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        // Self-heals when GHL's InvoicePaid webhook never reaches us (e.g. no
        // publicly reachable webhook URL in local dev) — the staff invoice page
        // polls this endpoint waiting for ghl_invoice_status to flip to paid.
        $booking = $this->ghlService->reconcileInvoiceStatus($booking);
        $booking->load(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => 'Reservation retrieved.',
        ]);
    }

    /** Texts and emails sent about this reservation (Voice AI confirmations, payment links), newest first. */
    public function messages(Request $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => BookingMessageResource::collection($booking->messages()->get()),
            'message' => 'Messages retrieved.',
        ]);
    }

    /**
     * Staff-triggered retry for a 'requested' booking that never got its
     * Text2Pay invoice (see BookingService::retryInvoice()'s doc comment) —
     * unlike the original create()-time failure (swallowed into a log
     * line), a deliberate retry click should surface a real error if it
     * fails again, not fail silently a second time.
     */
    public function retryInvoice(Request $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        try {
            $booking = $this->bookingService->retryInvoice($booking);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Failed to create the invoice: '.$e->getMessage(),
            ], 422);
        }

        $booking->loadMissing(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => 'Invoice created and sent — the customer can now pay online.',
        ]);
    }

    /** Staff edit (see BookingService::updateReservation()). */
    public function update(UpdateBookingRequest $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        try {
            $booking = $this->bookingService->updateReservation(
                $this->ghlService->reconcileInvoiceStatus($booking),
                $request->validated(),
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Failed to update the reservation: '.$e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => 'Reservation updated.',
        ]);
    }

    /** Owner/admin delete (see BookingService::deleteReservation()). */
    public function destroy(Request $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        try {
            $this->bookingService->deleteReservation(
                $this->ghlService->reconcileInvoiceStatus($booking),
                $request->user(),
                $data['reason'] ?? null,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Failed to delete the reservation in Lead Connector, nothing was changed: '.$e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'data' => null,
            'message' => 'Reservation deleted here and in Lead Connector.',
        ]);
    }

    /** Emails the customer their existing unpaid invoice again (see BookingService::resendInvoice()). */
    public function resendInvoice(Request $request, EngageBooking $booking): JsonResponse
    {
        return $this->invoiceAction(
            $request,
            $booking,
            fn (EngageBooking $b) => $this->bookingService->resendInvoice($b),
            'Invoice sent to the customer again.',
            'Failed to send the invoice',
        );
    }

    /** Voids an invoice unpaid for 24+ hours and cancels the booking (see BookingService::voidInvoice()). */
    public function voidInvoice(Request $request, EngageBooking $booking): JsonResponse
    {
        return $this->invoiceAction(
            $request,
            $booking,
            fn (EngageBooking $b) => $this->bookingService->voidInvoice($b),
            'Invoice voided and reservation cancelled.',
            'Failed to void the invoice',
        );
    }

    /** Creates and emails the invoice for a booking that has none yet (see BookingService::createAndSendInvoice()). */
    public function createInvoice(Request $request, EngageBooking $booking): JsonResponse
    {
        return $this->invoiceAction(
            $request,
            $booking,
            fn (EngageBooking $b) => $this->bookingService->createAndSendInvoice($b),
            'Invoice created and sent to the customer.',
            'Failed to create the invoice',
        );
    }

    /** Cancels a booking that never got an invoice (see BookingService::cancelWithoutInvoice()). */
    public function cancelUninvoiced(Request $request, EngageBooking $booking): JsonResponse
    {
        return $this->invoiceAction(
            $request,
            $booking,
            fn (EngageBooking $b) => $this->bookingService->cancelWithoutInvoice($b),
            'Reservation cancelled.',
            'Failed to cancel the reservation',
        );
    }

    /** Creates an unpaid booking in Lead Connector as Pending (see BookingService::createPendingInLeadConnector()). */
    public function createPendingInLeadConnector(Request $request, EngageBooking $booking): JsonResponse
    {
        $voidFailedFor = null;
        $response = $this->invoiceAction(
            $request,
            $booking,
            function (EngageBooking $b) use (&$voidFailedFor) {
                [$b, $voidFailedFor] = $this->bookingService->createPendingInLeadConnector($b);

                return $b;
            },
            'Reservation created in Lead Connector as Pending.',
            'Failed to create the reservation in Lead Connector',
        );

        if ($voidFailedFor && $response->getStatusCode() === 200) {
            $data = $response->getData(true);
            $data['message'] = "Reservation created in Lead Connector as Pending, but its old invoice ({$voidFailedFor}) could not be voided. Void it in Lead Connector so it can't be paid, then use Send again to email the new invoice.";
            $response->setData($data);
        }

        return $response;
    }

    /** Creates the missing Lead Connector booking for a paid booking (see BookingService::createMissingInLeadConnector()). */
    public function createInLeadConnector(Request $request, EngageBooking $booking): JsonResponse
    {
        return $this->invoiceAction(
            $request,
            $booking,
            fn (EngageBooking $b) => $this->bookingService->createMissingInLeadConnector($b),
            'Reservation created in Lead Connector.',
            'Failed to create the reservation in Lead Connector',
        );
    }

    /** Same, on other dates and/or another campsite (see BookingService::moveAndCreateInLeadConnector()). */
    public function moveAndCreateInLeadConnector(Request $request, EngageBooking $booking): JsonResponse
    {
        $data = $request->validate([
            'campsite_id' => ['required', 'string', 'max:255'],
            'check_in_date' => ['required', 'date_format:Y-m-d'],
            'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
        ]);

        return $this->invoiceAction(
            $request,
            $booking,
            fn (EngageBooking $b) => $this->bookingService->moveAndCreateInLeadConnector($b, $data['campsite_id'], $data['check_in_date'], $data['check_out_date']),
            'Reservation moved and created in Lead Connector.',
            'Failed to create the reservation in Lead Connector',
        );
    }

    /**
     * Shared shell for the staff invoice actions above. Checks Lead
     * Connector for a payment first (reconcileInvoiceStatus()) — the customer
     * may have paid moments ago without our copy knowing yet, and a paid
     * invoice must never be voided or chased.
     */
    private function invoiceAction(Request $request, EngageBooking $booking, callable $action, string $success, string $failure): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        try {
            $booking = $action($this->ghlService->reconcileInvoiceStatus($booking));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => $failure.': '.$e->getMessage()], 422);
        }

        $booking->loadMissing(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => $success,
        ]);
    }

    /** Marks a cash "pay later" reservation as paid; self-heals a missing GHL calendar booking first (see BookingService::payCash()). */
    public function payCash(Request $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        $booking = $this->bookingService->payCash($booking);
        $booking->loadMissing(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => $booking->ghl_booking_id
                ? 'Payment recorded and reservation confirmed.'
                : 'Payment recorded, but the reservation still failed to sync — check availability in Lead Connector and try again.',
        ]);
    }

    public function updateStatus(UpdateBookingStatusRequest $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        // Cancelling follows each campground's own rules: owner/admin only.
        if ($request->validated('status') === 'cancelled' && ! PermissionMatrix::allows($request->user(), 'booking.cancel')) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Only an owner or admin can cancel a reservation.'], 403);
        }

        try {
            $booking = $this->bookingService->updateStatus(
                $booking,
                $request->validated('status')
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $e->getMessage(),
            ], 422);
        }

        $booking->loadMissing(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => 'Reservation status updated.',
        ]);
    }

    public function updateCheckInOut(UpdateBookingCheckInOutRequest $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        try {
            $booking = $this->bookingService->updateCheckInOut($booking, $request->validated());
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => 'Check-in/out updated.',
        ]);
    }

    /**
     * Live GHL invoice detail for this booking, rendered in our own UI — GHL's
     * own invoice page requires a logged-in GHL session and 403s otherwise, so
     * we don't link out to it.
     */
    public function invoice(Request $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        $invoice = $this->ghlBookingService->fetchInvoiceDetail($booking);

        return response()->json([
            'success' => true,
            'data' => $invoice,
            'message' => $invoice ? 'Invoice retrieved.' : 'No invoice available for this reservation yet.',
        ]);
    }

    /** Staff confirms a customer-submitted request: syncs the contact to GHL, creates the booking/invoice, sends the payment email. */
    public function confirm(Request $request, EngageBooking $booking): JsonResponse
    {
        if ($booking->engage_organization_location_id !== $request->user()->resolveOrganizationLocationId()) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Reservation not found.'], 404);
        }

        try {
            $booking = $this->bookingService->confirm($booking);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Failed to confirm reservation: '.$e->getMessage(),
            ], 422);
        }

        $booking->loadMissing(['customer.customerAccount', 'product.rentals', 'productRental', 'transactions']);

        return response()->json([
            'success' => true,
            'data' => new BookingResource($booking),
            'message' => 'Reservation confirmed and payment link sent.',
        ]);
    }
}
