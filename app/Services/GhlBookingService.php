<?php

namespace App\Services;

use App\Integrations\GHL\GhlClient;
use App\Integrations\GHL\GhlServiceDetail;
use App\Models\EngageBooking;
use App\Models\EngageCustomer;
use App\Models\EngageProduct;
use App\Models\EngageProductRental;
use App\Models\EngageProductTransaction;
use App\Models\WebhookLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Creates GHL rental bookings via the backend rental checkout API.
 *
 *   Step 1 — POST backend/calendars/bookings/processing-fees-and-taxes
 *            products[].id = engage_product_id, overridePrice = quoted total
 *
 *   Step 2 — POST backend/calendars/bookings/create (POS/admin flow)
 *            selectedSlotInfo + contact → status booked (visible on Rentals map)
 *
 *   Step 3 — POST services/invoices/:invoiceId/send (payment email to customer)
 *
 *   Step 4 — POST services/invoices/:invoiceId/record-payment (when POS marks paid)
 */
class GhlBookingService
{
    /**
     * Version header Lead Connector's Invoices API documents for the void
     * and send endpoints (both also still accept the older 2021-07-28).
     */
    private const INVOICE_API_VERSION = 'v3';

    /** Check-in and check-out time for a campsite with no fixed times (see stayWindow()). */
    private const DEFAULT_STAY_TIME = '12:00';

    public function __construct(
        private GhlClient $client,
        private GhlService $ghlService,
        private GhlRentalGateway $gateway,
    ) {}

    /**
     * @param  bool  $skipPaymentEmail  When true, no payment-link email is sent for the invoice
     *                                  this call auto-generates (e.g. cash collected in person — the local
     *                                  transaction is marked paid separately by the caller).
     * @param  string|null  $recordPaymentAs  When set, the invoice this call auto-generates is immediately
     *                                        recorded as paid (via this mode) instead of emailed — used when the customer
     *                                        already paid via a separate Text2Pay invoice before staff/webhook confirmed
     *                                        the calendar slot, so they're never asked to pay twice for the same booking.
     *                                        Implies skipping the email regardless of $skipPaymentEmail.
     */
    public function createBooking(EngageBooking $booking, bool $skipPaymentEmail = false, ?string $recordPaymentAs = null): ?string
    {
        $booking->loadMissing(['customer', 'product', 'productRental']);
        $product = $booking->product;
        $rental = $booking->productRental;

        if (! $rental?->ghl_id) {
            throw new \InvalidArgumentException(
                'This product is not linked to a GHL rental service. Pull services from GHL first.'
            );
        }

        // Everything variant-specific — the per-variant payments productId,
        // pricing-rule deposit flags, booking period type — comes live from GHL.
        $detail = $this->gateway->fetchRentalDetail($rental);
        $baseDetail = ($rental->service_id && $rental->service_id !== $rental->ghl_id)
            ? $this->gateway->fetchServiceDetail($rental->service_id)
            : $detail;

        if (! $detail->paymentsProductId()) {
            throw new \InvalidArgumentException(
                'GHL did not return a payments product for this rental service.'
            );
        }

        $customer = $booking->customer;
        $ghlContactId = $this->ensureGhlContactId($customer, $booking->engage_organization_location_id);

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            throw new \RuntimeException('GHL location not configured. Please authorize via OAuth.');
        }

        $timezone = $this->client->getTimezone();
        $productsPayload = [[
            'id' => $detail->paymentsProductId(),
            'qty' => max((int) $booking->quantity, 1),
            'overridePrice' => round((float) $booking->total_amount, 2),
        ]];
        $feesPayload = [
            'locationId' => $locationId,
            'module' => 'rental',
            'products' => $productsPayload,
        ];

        try {
            $feesResponse = $this->client->postToBackend(
                'calendars/bookings/processing-fees-and-taxes',
                $feesPayload,
            );
            $this->logOutbound('booking.processing-fees', $feesPayload, $feesResponse, $booking);

            $createPayload = $this->buildCreatePayload(
                $booking,
                $product,
                $rental,
                $detail,
                $baseDetail,
                $customer,
                $ghlContactId,
                $locationId,
                $timezone,
            );

            $createResponse = $this->client->postToBackend(
                'calendars/bookings/create',
                $createPayload,
            );
            $this->logOutbound('booking.created', $createPayload, $createResponse, $booking);

            $bookingId = $this->extractBookingId($createResponse);
            $invoiceId = $this->extractInvoiceId($createResponse);

            $updates = array_filter([
                'ghl_booking_id' => $bookingId,
                'ghl_invoice_id' => $invoiceId,
            ]);

            if ($updates !== []) {
                $booking->update($updates);
            }

            if ($invoiceId) {
                $this->syncInvoiceMetadata($booking, $invoiceId);

                if ($recordPaymentAs !== null) {
                    $this->recordInvoicePayment($booking, (float) $booking->total_amount, $recordPaymentAs);
                } elseif (! $skipPaymentEmail) {
                    $this->sendInvoicePaymentEmail($booking);
                }
            }

            return $bookingId;
        } catch (\Exception $e) {
            $this->logOutbound('booking.created', $feesPayload, ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    /**
     * Asks Lead Connector whether the campsite is free for these dates, the
     * same check its own booking page makes (POST backend
     * calendars/bookings/rental/validate). createBooking() sends
     * overrideAvailability:true, so without this check a booking created
     * after the fact could double-book a site. Times default like
     * createBooking() does when the campsite has none.
     */
    public function isRentalAvailable(EngageProductRental $rental, string $checkIn, string $checkOut, int $quantity = 1, ?string $startTime = null, ?string $endTime = null): bool
    {
        if (! $rental->ghl_id) {
            throw new \InvalidArgumentException('This campsite is not linked to Lead Connector. Pull services first.');
        }

        $timezone = $this->client->getTimezone();
        $payload = [
            'serviceId' => $rental->ghl_id,
            ...$this->stayWindow($checkIn, $checkOut, $startTime, $endTime, $timezone, 'startTime', 'endTime'),
            'quantity' => max($quantity, 1),
            'timezone' => $timezone,
        ];

        $response = $this->client->postToBackend('calendars/bookings/rental/validate', $payload);
        $this->logOutbound('booking.validate', $payload, $response, $rental);

        return (bool) ($response['isAvailable'] ?? false);
    }

    /**
     * Create a standalone GHL "Text2Pay" invoice for a customer booking and persist
     * its hosted payment URL — no calendar booking required. Used to let a customer pay
     * immediately (e.g. via a QR code) without waiting for staff to confirm availability.
     */
    public function createText2PayInvoice(EngageBooking $booking): void
    {
        $booking->loadMissing(['customer', 'product']);
        $product = $booking->product;
        $customer = $booking->customer;

        $ghlContactId = $this->ensureGhlContactId($customer, $booking->engage_organization_location_id);

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            throw new \RuntimeException('GHL location not configured. Please authorize via OAuth.');
        }

        $payload = [
            'altId' => $locationId,
            'altType' => 'location',
            'name' => "Reservation — {$product->name}",
            'currency' => 'USD',
            'items' => [[
                'name' => $product->name,
                'currency' => 'USD',
                'amount' => round((float) $booking->total_amount, 2),
                'qty' => 1,
            ]],
            'contactDetails' => [
                'id' => $ghlContactId,
                'name' => $customer->name,
                'phoneNo' => $this->normalizePhoneForGhl($customer->phone) ?? '',
                'email' => $customer->email ?? '',
            ],
            'issueDate' => now()->format('Y-m-d'),
            'sentTo' => [
                'email' => [$customer->email],
            ],
            // false to match this GHL location's connected payment processor — every
            // invoice created via the calendar-booking flow comes back liveMode=false too.
            // Flip to true only once a live Stripe/NMI account is connected, or every
            // Text2Pay invoice will fail at checkout with "No valid payment method available."
            'liveMode' => false,
            'action' => 'send',
            'userId' => $this->client->getUserId(),
        ];

        try {
            $response = $this->client->post('invoices/text2pay', $payload, [], '2021-07-28');
            $this->logOutbound('invoice.text2pay', $payload, $response, $booking);

            $invoice = $response['invoice'] ?? [];
            $this->persistInvoiceMetadata($booking, $invoice, $response['invoiceUrl'] ?? null);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.text2pay', $payload, ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    /**
     * Create a GHL invoice for a booking-less ProductTransaction — a direct
     * POS product sale. Branches exactly like the booking flow's cash/card
     * split (createBooking()'s $skipPaymentEmail/$recordPaymentAs):
     *   - cash: paid in person already — invoice created as 'draft' (no
     *     email) and immediately recorded as paid via record-payment.
     *   - card: mirrors the booking "Online" flow — invoice created with
     *     action:'send' (emails the customer a real payment link) and left
     *     unpaid; the sale's local status was already set to 'pending' by
     *     ProductTransactionService::create() for this case, and only
     *     flips to 'paid' later via the InvoicePaid webhook or
     *     GhlService::reconcileProductTransactionInvoiceStatus()'s self-heal.
     * Persists ghl_invoice_* onto the ProductTransaction row (not a Booking
     * — this is the ProductTransaction-typed sibling of
     * createText2PayInvoice()/recordInvoicePayment(), kept separate so
     * those Booking-typed methods and their signatures stay untouched).
     *
     * @param  array<int, array{name:string, currency:string, amount:float, qty:int, product_id:?string, price_id:?string}>  $lineItems
     */
    public function createProductSaleInvoice(EngageProductTransaction $transaction, array $lineItems): void
    {
        if (empty($lineItems)) {
            return;
        }

        $isCash = $transaction->payment_method === 'cash';

        $transaction->loadMissing('customer');
        $customer = $transaction->customer;

        if (! $customer) {
            return;
        }

        $ghlContactId = $this->ensureGhlContactId($customer, $transaction->engage_organization_location_id);

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            throw new \RuntimeException('GHL location not configured. Please authorize via OAuth.');
        }

        $currency = $lineItems[0]['currency'] ?? 'USD';

        $payload = [
            'altId' => $locationId,
            'altType' => 'location',
            'name' => 'POS Product Sale',
            'currency' => $currency,
            'items' => array_map(fn (array $item) => array_filter([
                'name' => $item['name'],
                'currency' => $item['currency'],
                'amount' => round((float) $item['amount'], 2),
                'qty' => $item['qty'],
                'productId' => $item['product_id'] ?? null,
                'priceId' => $item['price_id'] ?? null,
            ], fn ($value) => $value !== null), $lineItems),
            'contactDetails' => [
                'id' => $ghlContactId,
                'name' => $customer->name,
                'phoneNo' => $this->normalizePhoneForGhl($customer->phone) ?? '',
                'email' => $customer->email ?? '',
            ],
            'issueDate' => now()->format('Y-m-d'),
            'liveMode' => false,
            // Cash: 'draft', no email — already paid in person, a "please
            // pay" email would be wrong. Card: 'send' — emails the customer
            // a real payment link, exactly like the booking Online flow.
            // Forced to 'draft' regardless of payment method when there's no
            // email at all (e.g. a phone-only guest Shop checkout) — GHL
            // rejects `sentTo.email` outright when it isn't a real email
            // ("sentTo.each value in email must be an email"), and 'draft'
            // still returns a real, usable invoiceUrl (the caller hands that
            // straight to the customer itself, so an email isn't the only
            // way they ever see it).
            'action' => ($isCash || ! $customer->email) ? 'draft' : 'send',
            'userId' => $this->client->getUserId(),
        ];

        if ($customer->email) {
            $payload['sentTo'] = ['email' => [$customer->email]];
        }

        $response = $this->client->post('invoices/text2pay', $payload, [], '2021-07-28');
        $this->logOutbound('product-sale.invoice-created', $payload, $response, $transaction);

        $invoice = $response['invoice'] ?? [];
        $invoiceId = $invoice['_id'] ?? null;

        $this->persistTransactionInvoiceMetadata($transaction, $invoice, $response['invoiceUrl'] ?? null);

        if ($isCash && $invoiceId) {
            $this->recordProductSaleInvoicePayment($transaction, $invoiceId, (float) $transaction->amount);
        }
    }

    private function recordProductSaleInvoicePayment(EngageProductTransaction $transaction, string $invoiceId, float $amount): void
    {
        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            return;
        }

        $payload = [
            'altId' => $locationId,
            'altType' => 'location',
            'mode' => $this->mapPaymentMode($transaction->payment_method),
            'amount' => round($amount, 2),
            'notes' => 'Recorded from Campground POS (Product Sale)',
        ];

        $response = $this->client->post("invoices/{$invoiceId}/record-payment", $payload);
        $this->logOutbound('product-sale.invoice-payment-recorded', $payload, $response, $transaction);

        $invoice = $response['invoice'] ?? null;
        if (is_array($invoice)) {
            $this->persistTransactionInvoiceMetadata($transaction, $invoice);
        }
    }

    private function persistTransactionInvoiceMetadata(EngageProductTransaction $transaction, array $invoice, ?string $invoiceUrl = null): void
    {
        $prefix = $invoice['invoiceNumberPrefix'] ?? 'INV-';
        $number = $invoice['invoiceNumber'] ?? null;

        $transaction->update(array_filter([
            'ghl_invoice_id' => $invoice['_id'] ?? $transaction->ghl_invoice_id,
            'ghl_invoice_number' => $number ? $prefix.$number : $transaction->ghl_invoice_number,
            'ghl_invoice_status' => $invoice['status'] ?? $transaction->ghl_invoice_status,
            'ghl_invoice_url' => $invoiceUrl ?? $transaction->ghl_invoice_url,
        ], fn ($value) => $value !== null));
    }

    /**
     * Email the customer a GHL invoice with online payment link.
     */
    public function sendInvoicePaymentEmail(EngageBooking $booking): void
    {
        if (! $booking->ghl_invoice_id) {
            return;
        }

        $booking->loadMissing('customer');
        $email = $booking->customer?->email;
        if (! $email) {
            return;
        }

        $locationId = $this->client->getLocationId();
        $userId = $this->client->getUserId();
        if (! $locationId || ! $userId) {
            return;
        }

        // liveMode must match how the invoice was created (see resendInvoice());
        // fall back to the previous fixed value if the invoice can't be read.
        $liveMode = true;
        try {
            $invoice = $this->client->get("invoices/{$booking->ghl_invoice_id}", [
                'altId' => $locationId,
                'altType' => 'location',
            ], self::INVOICE_API_VERSION);
            $liveMode = (bool) ($invoice['liveMode'] ?? true);
        } catch (\Exception $e) {
            Log::warning('Could not read invoice before sending it; sending with liveMode true', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        $payload = [
            'altId' => $locationId,
            'altType' => 'location',
            'liveMode' => $liveMode,
            'action' => 'email',
            'userId' => $userId,
            'sentTo' => [
                'email' => [$email],
            ],
        ];

        try {
            $response = $this->client->post(
                "invoices/{$booking->ghl_invoice_id}/send",
                $payload,
                [],
                '2021-07-28',
            );
            $this->logOutbound('invoice.sent', $payload, $response, $booking);
            $this->syncInvoiceMetadataFromResponse($booking, $response);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.sent', $payload, ['error' => $e->getMessage()], $booking);
        }
    }

    /**
     * Staff-initiated "send the invoice again" (POST /invoices/{id}/send).
     *
     * Unlike sendInvoicePaymentEmail() above — a best-effort step inside the
     * booking-creation flow that swallows failures — this is a deliberate
     * click, so anything that stops the email from going out is thrown for
     * the caller to show. `liveMode` is read from the invoice itself (it
     * must match how the invoice was created, see createText2PayInvoice()),
     * and the same lookup refuses an invoice Lead Connector already has as
     * paid or void, whatever our local copy says.
     */
    public function resendInvoice(EngageBooking $booking): void
    {
        if (! $booking->ghl_invoice_id) {
            throw new \InvalidArgumentException('This reservation has no invoice to send.');
        }

        $locationId = $this->client->getLocationId();
        $userId = $this->client->getUserId();
        if (! $locationId || ! $userId) {
            throw new \RuntimeException('Lead Connector is not connected. Please authorize via OAuth.');
        }

        $invoice = $this->client->get("invoices/{$booking->ghl_invoice_id}", [
            'altId' => $locationId,
            'altType' => 'location',
        ], self::INVOICE_API_VERSION);

        $liveStatus = strtolower((string) ($invoice['status'] ?? ''));
        if (in_array($liveStatus, ['paid', 'void'], true)) {
            throw new \InvalidArgumentException("This invoice is already {$liveStatus} in Lead Connector and can't be sent again.");
        }

        $payload = [
            'altId' => $locationId,
            'altType' => 'location',
            'userId' => $userId,
            'action' => 'email',
            'liveMode' => (bool) ($invoice['liveMode'] ?? false),
        ];

        try {
            $response = $this->client->post(
                "invoices/{$booking->ghl_invoice_id}/send",
                $payload,
                [],
                self::INVOICE_API_VERSION,
            );
            $this->logOutbound('invoice.resent', $payload, $response, $booking);
            $this->syncInvoiceMetadataFromResponse($booking, $response);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.resent', $payload, ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    /**
     * Record a manual POS payment against the GHL invoice for this booking.
     */
    public function recordInvoicePayment(EngageBooking $booking, float $amount, string $paymentMethod = 'cash'): void
    {
        if (! $booking->ghl_invoice_id) {
            return;
        }

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            throw new \RuntimeException('GHL location not configured. Please authorize via OAuth.');
        }

        $payload = [
            'altId' => $locationId,
            'altType' => 'location',
            'mode' => $this->mapPaymentMode($paymentMethod),
            'amount' => round($amount, 2),
            'notes' => 'Recorded from Campground POS',
        ];

        try {
            $response = $this->client->post(
                "invoices/{$booking->ghl_invoice_id}/record-payment",
                $payload,
            );
            $this->logOutbound('invoice.payment-recorded', $payload, $response, $booking);

            $this->syncInvoiceMetadataFromResponse($booking, $response);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.payment-recorded', $payload, ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    private function mapPaymentMode(string $paymentMethod): string
    {
        return match ($paymentMethod) {
            'card' => 'card',
            'cash' => 'cash',
            default => 'other',
        };
    }

    public function updateBookingStatus(EngageBooking $booking, string $localStatus): void
    {
        if ($localStatus === 'cancelled') {
            // Real calendar booking exists → DELETE calendars/services/bookings/{id}
            // (GHL Delete Service Booking). Customer Text2Pay rows often have only an
            // invoice until paid, so also void that unpaid invoice so pay links die.
            if ($booking->ghl_booking_id) {
                $this->cancelBooking($booking);
            }

            if ($booking->ghl_invoice_id && $booking->ghl_invoice_status !== 'paid') {
                $this->voidInvoice($booking);
            }

            return;
        }

        if (! $booking->ghl_booking_id) {
            return;
        }

        $ghlStatus = match ($localStatus) {
            'pending' => 'new',
            'confirmed' => 'confirmed',
            default => $localStatus,
        };

        $payload = ['status' => $ghlStatus];

        try {
            $response = $this->client->put(
                "calendars/services/bookings/{$booking->ghl_booking_id}",
                $payload,
                [],
                GhlClient::BOOKING_API_VERSION,
            );

            $this->logOutbound('booking.updated', $payload, $response, $booking);
        } catch (\Exception $e) {
            $this->logOutbound('booking.updated', $payload, ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    /**
     * Moves the existing Lead Connector booking (dates, campsite, quantity,
     * price) — the same single booking, never a new one. Same call Lead
     * Connector's own calendar page makes on Save (captured 2026-12-02):
     * PUT backend.../calendars/bookings/manage/{serviceBookingId}. Reads the
     * new values from $booking (may be unsaved). Throws on failure.
     */
    public function updateBooking(EngageBooking $booking): void
    {
        if (! $booking->ghl_booking_id) {
            throw new \InvalidArgumentException('This reservation is not in Lead Connector.');
        }

        $booking->loadMissing(['customer', 'product', 'productRental']);
        $product = $booking->product;
        $rental = $booking->productRental;

        if (! $rental?->ghl_id) {
            throw new \InvalidArgumentException('This campsite is not linked to Lead Connector. Pull services first.');
        }

        $detail = $this->gateway->fetchRentalDetail($rental);
        $baseDetail = ($rental->service_id && $rental->service_id !== $rental->ghl_id)
            ? $this->gateway->fetchServiceDetail($rental->service_id)
            : $detail;

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            throw new \RuntimeException('GHL location not configured. Please authorize via OAuth.');
        }

        $customer = $booking->customer;
        $quantity = max((int) $booking->quantity, 1);
        $service = $this->buildSelectedService($booking, $product, $rental, $detail, $baseDetail, $this->client->getTimezone());
        $service['skipSchedulingNotice'] = false;
        $service['status'] = 'booked';
        $service['unitPrice'] = round((float) $booking->total_amount / $quantity, 2);
        $service['deleted'] = false;
        $service['addOns'] = [];
        $service['additionalEntities'] = [];

        $payload = [
            'locationId' => $locationId,
            'contactId' => $this->ensureGhlContactId($customer, $booking->engage_organization_location_id),
            'source' => 'calendar_page',
            'selectedSlotInfo' => ['services' => [$service]],
            'slotIntervalMinutes' => 15,
            'appointmentTitle' => $customer?->name ?? 'Reservation',
            'industryType' => 'rental',
        ];

        try {
            $response = $this->client->putToBackend("calendars/bookings/manage/{$booking->ghl_booking_id}", $payload);
            $this->logOutbound('booking.updated', $payload, $response, $booking);
        } catch (\Exception $e) {
            $this->logOutbound('booking.updated', $payload, ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    public function cancelBooking(EngageBooking $booking): void
    {
        if (! $booking->ghl_booking_id) {
            return;
        }

        try {
            $response = $this->client->delete(
                "calendars/services/bookings/{$booking->ghl_booking_id}",
                [],
                GhlClient::BOOKING_API_VERSION,
            );

            $this->logOutbound('booking.deleted', ['bookingId' => $booking->ghl_booking_id], $response, $booking);
        } catch (\Exception $e) {
            $this->logOutbound('booking.deleted', ['bookingId' => $booking->ghl_booking_id], ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    /**
     * Void an unpaid GHL invoice so Text2Pay/payment links stop accepting payment.
     * POST /invoices/{id}/void
     */
    /**
     * Voids an invoice the booking no longer points at (the pay link it had
     * before its Lead Connector booking brought its own invoice), so the old
     * link can't be paid. Throws on failure.
     */
    public function voidInvoiceById(EngageBooking $booking, string $invoiceId): void
    {
        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            throw new \RuntimeException('GHL location not configured. Please authorize via OAuth.');
        }

        $payload = ['altId' => $locationId, 'altType' => 'location'];

        try {
            $response = $this->client->post("invoices/{$invoiceId}/void", $payload, [], self::INVOICE_API_VERSION);
            $this->logOutbound('invoice.voided', $payload + ['invoiceId' => $invoiceId], $response, $booking);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.voided', $payload + ['invoiceId' => $invoiceId], ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    public function voidInvoice(EngageBooking $booking): void
    {
        if (! $booking->ghl_invoice_id || $booking->ghl_invoice_status === 'paid') {
            return;
        }

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            throw new \RuntimeException('GHL location not configured. Please authorize via OAuth.');
        }

        $payload = [
            'altId' => $locationId,
            'altType' => 'location',
        ];

        try {
            $response = $this->client->post(
                "invoices/{$booking->ghl_invoice_id}/void",
                $payload,
                [],
                self::INVOICE_API_VERSION,
            );
            $this->logOutbound('invoice.voided', $payload, $response, $booking);

            $booking->update([
                'ghl_invoice_status' => 'void',
                'ghl_invoice_url' => null,
            ]);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.voided', $payload, ['error' => $e->getMessage()], $booking);
            throw $e;
        }
    }

    private function buildCreatePayload(
        EngageBooking $booking,
        EngageProduct $product,
        EngageProductRental $rental,
        GhlServiceDetail $detail,
        GhlServiceDetail $baseDetail,
        EngageCustomer $customer,
        string $ghlContactId,
        string $locationId,
        string $timezone,
    ): array {
        $securityDeposit = round((float) $booking->security_deposit_amount, 2);
        [$firstName, $lastName] = $this->splitName($customer->name);

        return [
            'locationId' => $locationId,
            'contactId' => $ghlContactId,
            'source' => 'rental',
            'formData' => $this->buildContactFormData($customer, $firstName, $lastName, $locationId, $timezone),
            'selectedSlotInfo' => [
                'services' => [$this->buildSelectedService($booking, $product, $rental, $detail, $baseDetail, $timezone)],
                'subAccountId' => $locationId,
                'timezone' => $timezone,
            ],
            'industryType' => 'rental',
            'securityDeposit' => $securityDeposit,
            'securityDepositCharged' => 0,
        ];
    }

    private function buildContactFormData(
        EngageCustomer $customer,
        string $firstName,
        string $lastName,
        string $locationId,
        string $timezone,
    ): array {
        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'phone' => $this->normalizePhoneForGhl($customer->phone) ?? '',
            'email' => $customer->email ?? '',
            'location_id' => $locationId,
            'sessionId' => (string) Str::uuid(),
            'Timezone' => $this->formatTimezoneLabel($timezone),
            'paymentContactId' => new \stdClass,
            'internalSource' => [
                'type' => 'calendar',
                'id' => $locationId,
            ],
            'source' => 'service_booking',
        ];
    }

    private function buildSelectedService(
        EngageBooking $booking,
        EngageProduct $product,
        EngageProductRental $rental,
        GhlServiceDetail $detail,
        GhlServiceDetail $baseDetail,
        string $timezone,
    ): array {
        $pricingRule = $detail->pricingRule() ?? [];
        $securityDeposit = round((float) $booking->security_deposit_amount, 2);

        return [
            'id' => $rental->ghl_id,
            'position' => 0,
            'skipSchedulingNotice' => true,
            ...$this->stayWindow(
                $booking->check_in_date->format('Y-m-d'),
                $booking->check_out_date->format('Y-m-d'),
                $booking->booking_start_time ?? $detail->bookingStartTime(),
                $booking->booking_end_time ?? $detail->bookingEndTime(),
                $timezone,
                'startDate',
                'endDate',
            ),
            'quantity' => max((int) $booking->quantity, 1),
            'overrideAvailability' => true,
            'skipLookBusy' => false,
            'securityDeposit' => $securityDeposit,
            'securityDepositRefundable' => $pricingRule['security_deposit_refundable'] ?? true,
            'name' => $product->name,
            'variantName' => $rental->name ?? 'Regular',
            'price' => round((float) $booking->total_amount, 2),
            'masterListingId' => $rental->service_id ?? $rental->ghl_id,
            'bookingPeriodType' => $baseDetail->bookingPeriodType() ?? 'date-selection',
            'isVariantsEnabled' => $baseDetail->isVariantsEnabled(),
            'productId' => $detail->paymentsProductId(),
        ];
    }

    /**
     * Start and end of the stay sent to Lead Connector. It prices a rental by
     * the hours booked (whole days, rounded up), so the times decide what the
     * invoice it creates will total. Fixed check-in/out times from the
     * campsite are used as they are. A campsite without them (date-time
     * selection, no times set) gets the same time on both days, so Lead
     * Connector counts exactly the nights the customer paid for — the old
     * 9:00 -> 17:00 default added a day and left the invoice partially paid.
     *
     * @return array<string, string>
     */
    private function stayWindow(string $checkIn, string $checkOut, ?string $startTime, ?string $endTime, string $timezone, string $startKey, string $endKey): array
    {
        $startTime ??= $endTime ?? self::DEFAULT_STAY_TIME;
        $endTime ??= $startTime;

        return [
            $startKey => $this->buildIsoDateTime($checkIn, $startTime, $timezone),
            $endKey => $this->buildIsoDateTime($checkOut, $endTime, $timezone),
        ];
    }

    private function buildIsoDateTime(string $date, string $time, string $timezone): string
    {
        $normalizedTime = strlen($time) === 5 ? "{$time}:00" : $time;

        return Carbon::parse("{$date} {$normalizedTime}", $timezone)->utc()->format('Y-m-d\TH:i:s.000\Z');
    }

    /**
     * GHL's invoice/booking APIs reject any phone number that isn't strict E.164
     * (e.g. "Phone number must be in E.164 format") — a single bad value 422s the
     * whole invoice/booking call. Numbers already stored with a country code
     * (leading "+" or "00") are normalized; anything else has no reliable country
     * code to assume, so it's dropped rather than sent as a guaranteed-invalid value.
     */
    private function normalizePhoneForGhl(?string $phone): ?string
    {
        $trimmed = trim($phone ?? '');

        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, '+')) {
            $digits = preg_replace('/\D/', '', substr($trimmed, 1));
        } elseif (str_starts_with($trimmed, '00')) {
            $digits = preg_replace('/\D/', '', substr($trimmed, 2));
        } else {
            return null;
        }

        return $digits !== '' ? '+'.$digits : null;
    }

    /** @return array{0: string, 1: string} */
    private function splitName(?string $name): array
    {
        $name = trim($name ?? '');
        if ($name === '') {
            return ['Customer', ''];
        }

        $parts = preg_split('/\s+/', $name, 2);

        return [$parts[0], $parts[1] ?? ''];
    }

    private function formatTimezoneLabel(string $timezone): string
    {
        try {
            $offset = Carbon::now($timezone)->format('P');

            return "{$timezone} (GMT{$offset})";
        } catch (\Exception) {
            return $timezone;
        }
    }

    private function extractBookingId(array $response): ?string
    {
        return $response['id']
            ?? $response['serviceBookingId']
            ?? $response['bookingId']
            ?? $response['booking']['id']
            ?? $response['booking']['_id']
            ?? null;
    }

    private function extractInvoiceId(array $response): ?string
    {
        if (! empty($response['invoiceId'])) {
            return $response['invoiceId'];
        }

        $invoiceIds = $response['paymentMeta']['invoiceIds'] ?? [];

        return $invoiceIds[0] ?? null;
    }

    public function refreshInvoiceMetadata(EngageBooking $booking): void
    {
        $this->syncInvoiceMetadata($booking);
    }

    /**
     * Live invoice detail for display — GHL's invoice page itself
     * (msgr.../invoice/{id}) requires a logged-in GHL session and 403s for
     * anyone else, so this is fetched and rendered inside our own UI instead
     * of linking out to it. Returns null if there's no invoice yet or the
     * live fetch fails (never persisted — this is read-only, for display).
     */
    public function fetchInvoiceDetail(EngageBooking $booking): ?array
    {
        if (! $booking->ghl_invoice_id) {
            return null;
        }

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            return null;
        }

        try {
            $invoice = $this->client->get("invoices/{$booking->ghl_invoice_id}", [
                'altId' => $locationId,
                'altType' => 'location',
            ]);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.fetched', ['invoiceId' => $booking->ghl_invoice_id], ['error' => $e->getMessage()], $booking);

            return null;
        }

        return [
            'invoice_number' => isset($invoice['invoiceNumber'])
                ? ($invoice['invoiceNumberPrefix'] ?? 'INV-').$invoice['invoiceNumber']
                : null,
            'status' => $invoice['status'] ?? null,
            'currency' => $invoice['currency'] ?? 'USD',
            'total' => (float) ($invoice['invoiceTotal'] ?? $invoice['total'] ?? 0),
            'amount_due' => (float) ($invoice['amountDue'] ?? 0),
            'amount_paid' => (float) ($invoice['amountPaid'] ?? 0),
            'issue_date' => $invoice['issueDate'] ?? null,
            'due_date' => $invoice['dueDate'] ?? null,
            'business_name' => $invoice['businessDetails']['name'] ?? null,
            'items' => array_map(fn (array $item) => [
                'name' => $item['name'] ?? 'Item',
                'quantity' => $item['qty'] ?? 1,
                'amount' => (float) ($item['amount'] ?? 0),
            ], $invoice['invoiceItems'] ?? []),
        ];
    }

    private function syncInvoiceMetadata(EngageBooking $booking, ?string $invoiceId = null): void
    {
        $invoiceId = $invoiceId ?? $booking->ghl_invoice_id;
        if (! $invoiceId) {
            return;
        }

        $locationId = $this->client->getLocationId();
        if (! $locationId) {
            return;
        }

        try {
            $invoice = $this->client->get("invoices/{$invoiceId}", [
                'altId' => $locationId,
                'altType' => 'location',
            ]);
            $this->persistInvoiceMetadata($booking, $invoice);
        } catch (\Exception $e) {
            $this->logOutbound('invoice.fetched', ['invoiceId' => $invoiceId], ['error' => $e->getMessage()], $booking);
        }
    }

    private function syncInvoiceMetadataFromResponse(EngageBooking $booking, array $response): void
    {
        $invoice = $response['invoice'] ?? null;
        if (is_array($invoice)) {
            $this->persistInvoiceMetadata($booking, $invoice);

            return;
        }

        $this->syncInvoiceMetadata($booking);
    }

    private function persistInvoiceMetadata(EngageBooking $booking, array $invoice, ?string $invoiceUrl = null): void
    {
        $prefix = $invoice['invoiceNumberPrefix'] ?? 'INV-';
        $number = $invoice['invoiceNumber'] ?? null;

        $booking->update(array_filter([
            'ghl_invoice_id' => $invoice['_id'] ?? $booking->ghl_invoice_id,
            'ghl_invoice_number' => $number ? $prefix.$number : $booking->ghl_invoice_number,
            'ghl_invoice_status' => $invoice['status'] ?? $booking->ghl_invoice_status,
            'ghl_invoice_url' => $invoiceUrl ?? $booking->ghl_invoice_url,
        ], fn ($value) => $value !== null));
    }

    private function logOutbound(string $eventType, array $requestPayload, array $responsePayload, ?Model $record = null): void
    {
        WebhookLog::create([
            'source' => 'ghl',
            'event_type' => "outbound.{$eventType}",
            'payload' => [
                'request' => $requestPayload,
                'response' => $responsePayload,
            ],
            'status' => 'processed',
            'loggable_type' => $record?->getMorphClass(),
            'loggable_id' => $record ? (string) $record->getKey() : null,
        ]);
    }

    /**
     * Resolves this customer's GHL contact id at a specific location,
     * syncing them to GHL first if they don't have one yet there. Needed
     * because — unlike main, where Customer.ghl_contact_id is a single
     * global column — this branch's Customer can belong to multiple
     * locations (customers_locations junction), so the contact id is
     * per-location (EngageCustomer::ghlContactIdFor()).
     */
    private function ensureGhlContactId(EngageCustomer $customer, ?string $orgLocationId): string
    {
        $ghlContactId = $customer->ghlContactIdFor($orgLocationId);

        if ($ghlContactId) {
            return $ghlContactId;
        }

        $this->ghlService->syncContactToGhl($customer, $orgLocationId);
        $ghlContactId = $customer->fresh()->ghlContactIdFor($orgLocationId);

        if (! $ghlContactId) {
            throw new \RuntimeException('Unable to sync customer to GHL.');
        }

        return $ghlContactId;
    }
}
