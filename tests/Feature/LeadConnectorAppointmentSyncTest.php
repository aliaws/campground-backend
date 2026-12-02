<?php

namespace Tests\Feature;

use App\Integrations\GHL\GhlClient;
use App\Models\EngageBooking;
use App\Models\EngageOrganizationLocation;
use App\Models\EngageProductRental;
use App\Models\EngageRentalTransaction;
use App\Models\WebhookLog;
use App\Services\GhlAppointmentSyncService;
use App\Services\GhlFullSyncService;
use App\Services\GhlService;
use App\Services\RentalTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/**
 * Lead Connector rental appointments -> local bookings (Pull Data phase and
 * the Appointment* webhooks). Lead Connector is faked with appointment rows
 * shaped like the live account's search response.
 */
class LeadConnectorAppointmentSyncTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    private EngageOrganizationLocation $org;

    private EngageProductRental $rental;

    private string $customerId;

    /** @var array<int, array> */
    private array $appointments = [];

    private int $searchCalls = 0;

    /** @var array<int, array<int, array>> lists returned by the next searches, in order (then). */
    private array $searchSequence = [];

    /** The first N searches return nothing (a new appointment not listed yet). */
    private int $hiddenForCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->makeOrganization('Camp');
        $productId = $this->makeProduct($this->org, ['product_type' => 'SERVICE']);
        $this->rental = EngageProductRental::create([
            'product_id' => $productId,
            'name' => 'Site 5',
            'ghl_id' => 'cal-'.Str::random(8),
            'service_id' => 'svc',
            'is_active' => true,
        ]);
        $this->customerId = $this->makeCustomer([$this->org]);
        DB::table('engage_customers_locations')->where('customer_id', $this->customerId)->update(['ghl_contact_id' => 'contact-1']);

        $client = Mockery::mock(GhlClient::class);
        $client->shouldReceive('getTimezone')->andReturn('America/New_York');
        $client->shouldReceive('getLocationId')->andReturn($this->org->engage_location_id);
        $client->shouldReceive('postToBackend')->andReturnUsing(function () {
            $this->searchCalls++;
            $list = $this->searchCalls <= $this->hiddenForCalls ? [] : ($this->searchSequence ? array_shift($this->searchSequence) : $this->appointments);

            return ['count' => count($list), 'appointments' => $list];
        });
        $this->app->instance(GhlClient::class, $client);
    }

    private function appointment(string $id, string $paymentStatus, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id,
            'serviceBookingId' => 'sb-'.$id,
            'calendarId' => $this->rental->ghl_id,
            'contactId' => 'contact-1',
            'startTime' => '2026-12-16T17:00:00.000Z',
            'endTime' => '2026-12-22T17:00:00.000Z',
            'selectedTimezone' => 'America/New_York',
            'appointmentStatus' => 'confirmed',
            'deleted' => false,
            'quantity' => 1,
            'dateAdded' => '2026-11-01T10:00:00.000Z',
            'appointmentMeta' => ['eventType' => 'rental'],
            'paymentMeta' => ['invoiceIds' => ['inv-'.$id], 'bookingPaymentStatus' => $paymentStatus, 'totalAmount' => 228, 'amount' => 228],
        ], $overrides);
    }

    private function service(): GhlAppointmentSyncService
    {
        return $this->app->make(GhlAppointmentSyncService::class);
    }

    public function test_pull_imports_unpaid_partly_paid_and_paid_appointments_once(): void
    {
        $this->appointments = [
            $this->appointment('a1', 'pending'),
            $this->appointment('a2', 'partial', ['startTime' => '2027-01-25T17:00:00.000Z', 'endTime' => '2027-01-29T17:00:00.000Z']),
            $this->appointment('a3', 'completed', ['startTime' => '2026-11-20T05:00:00.000Z', 'endTime' => '2026-11-21T04:45:00.000Z']),
        ];

        $first = $this->service()->pullRentalAppointments($this->org->id);
        $second = $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame(3, $first['created']);
        $this->assertSame(0, $second['created']);

        $unpaid = EngageBooking::with('transactions')->where('ghl_appointment_id', 'a1')->firstOrFail();
        $this->assertSame('confirmed', $unpaid->status);
        $this->assertSame('2026-12-16', $unpaid->check_in_date->toDateString());
        $this->assertSame('2026-12-22', $unpaid->check_out_date->toDateString());
        $this->assertSame('sb-a1', $unpaid->ghl_booking_id);
        $this->assertSame('inv-a1', $unpaid->ghl_invoice_id);
        $this->assertSame(['pending'], $unpaid->transactions->pluck('status')->all());
        $this->assertSame(EngageBooking::SOURCE_LEAD_CONNECTOR_PULL, $unpaid->source);
        $this->assertTrue($unpaid->canVoidInvoice());

        $partial = EngageBooking::with('transactions')->where('ghl_appointment_id', 'a2')->firstOrFail();
        $this->assertSame('partially_paid', $partial->ghl_invoice_status);
        $this->assertFalse($partial->canVoidInvoice());

        // 00:00 -> 23:45 local on one day checks out the next day.
        $paid = EngageBooking::with('transactions')->where('ghl_appointment_id', 'a3')->firstOrFail();
        $this->assertSame('2026-11-20', $paid->check_in_date->toDateString());
        $this->assertSame('2026-11-21', $paid->check_out_date->toDateString());
        $this->assertTrue($paid->isPaid());
    }

    public function test_existing_booking_is_linked_and_follows_date_changes(): void
    {
        $this->appointments = [$this->appointment('a1', 'pending')];
        $this->service()->pullRentalAppointments($this->org->id);

        $this->appointments = [$this->appointment('a1', 'pending', ['endTime' => '2026-12-24T17:00:00.000Z'])];
        $result = $this->service()->pullRentalAppointments($this->org->id);

        $booking = EngageBooking::with('transactions')->where('ghl_appointment_id', 'a1')->firstOrFail();
        $this->assertSame(1, $result['updated']);
        $this->assertSame('2026-12-24', $booking->check_out_date->toDateString());
        $this->assertSame('2026-12-24', $booking->transactions->first()->check_out_date->toDateString());
        $this->assertSame(1, EngageBooking::where('engage_organization_location_id', $this->org->id)->count());
    }

    public function test_delete_webhook_cancels_unpaid_and_paid_bookings(): void
    {
        $this->appointments = [
            $this->appointment('a1', 'pending'),
            $this->appointment('a2', 'completed', ['startTime' => '2027-02-01T17:00:00.000Z', 'endTime' => '2027-02-03T17:00:00.000Z']),
        ];
        $this->service()->pullRentalAppointments($this->org->id);

        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1']], 'AppointmentDelete');
        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a2']], 'AppointmentDelete');

        $this->assertSame('cancelled', EngageBooking::where('ghl_appointment_id', 'a1')->value('status'));
        // Paid too (stops holding the site); the refund is still due and shown on it.
        $this->assertSame('cancelled', EngageBooking::where('ghl_appointment_id', 'a2')->value('status'));
        $this->assertTrue(EngageBooking::where('ghl_appointment_id', 'a2')->firstOrFail()->isPaid());
    }

    public function test_unpaid_booking_follows_a_price_change_made_in_lead_connector(): void
    {
        $this->appointments = [$this->appointment('a1', 'pending', ['paymentMeta' => ['amount' => 76, 'totalAmount' => 76]])];
        $this->service()->pullRentalAppointments($this->org->id);

        // Dates extended in Lead Connector: amount follows, totalAmount keeps the old price.
        $this->appointments = [$this->appointment('a1', 'pending', [
            'endTime' => '2026-12-24T17:00:00.000Z',
            'paymentMeta' => ['amount' => 152, 'totalAmount' => 76],
        ])];
        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1']], 'AppointmentUpdate');

        $booking = EngageBooking::with('transactions')->where('ghl_appointment_id', 'a1')->firstOrFail();
        $this->assertSame('2026-12-24', $booking->check_out_date->toDateString());
        $this->assertSame('152.00', (string) $booking->total_amount);
        $this->assertSame('152.00', (string) $booking->transactions->first()->amount);
    }

    public function test_update_webhook_waits_for_lead_connector_to_list_the_change(): void
    {
        config(['booking.appointment_webhook_retry_seconds' => [0, 0]]);
        $this->appointments = [$this->appointment('a1', 'pending', ['dateUpdated' => '2026-12-02T19:00:00.000Z'])];
        $this->service()->pullRentalAppointments($this->org->id);

        // The next search still returns the old version, the one after it the new one.
        $old = $this->appointment('a1', 'pending', ['dateUpdated' => '2026-12-02T19:00:00.000Z']);
        $new = $this->appointment('a1', 'pending', ['endTime' => '2026-12-24T17:00:00.000Z', 'dateUpdated' => '2026-12-02T19:07:44.504Z']);
        $this->searchSequence = [[$old]];
        $this->appointments = [$new];

        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1', 'dateUpdated' => '2026-12-02T19:07:44.504Z']], 'AppointmentUpdate');

        $this->assertSame('2026-12-24', EngageBooking::where('ghl_appointment_id', 'a1')->firstOrFail()->check_out_date->toDateString());
    }

    public function test_paid_booking_price_never_changes_from_lead_connector(): void
    {
        $this->appointments = [$this->appointment('a1', 'completed', ['paymentMeta' => ['amount' => 76, 'totalAmount' => 76]])];
        $this->service()->pullRentalAppointments($this->org->id);

        $this->appointments = [$this->appointment('a1', 'completed', ['paymentMeta' => ['amount' => 152, 'totalAmount' => 76]])];
        $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame('76.00', (string) EngageBooking::where('ghl_appointment_id', 'a1')->value('total_amount'));
    }

    public function test_booking_deleted_here_is_never_imported_again(): void
    {
        $this->appointments = [$this->appointment('a1', 'pending')];
        $this->service()->pullRentalAppointments($this->org->id);
        EngageBooking::where('ghl_appointment_id', 'a1')->firstOrFail()->delete();

        // Still listed in Lead Connector for a moment, plus the delete webhook echo.
        $result = $this->service()->pullRentalAppointments($this->org->id);
        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1']], 'AppointmentUpdate');
        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1']], 'AppointmentDelete');

        $this->assertSame(0, $result['created']);
        $this->assertSame(0, EngageBooking::where('engage_organization_location_id', $this->org->id)->count());
        $this->assertSame(1, EngageBooking::withTrashed()->where('engage_organization_location_id', $this->org->id)->count());
    }

    public function test_booking_follows_a_campsite_change_made_in_lead_connector(): void
    {
        $productId = $this->makeProduct($this->org, ['product_type' => 'SERVICE']);
        $other = EngageProductRental::create([
            'product_id' => $productId, 'name' => 'Site 9', 'ghl_id' => 'cal-'.Str::random(8), 'service_id' => 'svc9', 'is_active' => true,
        ]);
        $this->appointments = [$this->appointment('a1', 'pending')];
        $this->service()->pullRentalAppointments($this->org->id);

        $this->appointments = [$this->appointment('a1', 'pending', ['calendarId' => $other->ghl_id])];
        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1']], 'AppointmentUpdate');

        $booking = EngageBooking::with('transactions')->where('ghl_appointment_id', 'a1')->firstOrFail();
        $this->assertSame($other->id, $booking->product_rental_id);
        $this->assertSame($productId, $booking->product_id);
        $this->assertSame($other->id, $booking->transactions->first()->product_rental_id);
        $this->assertSame(1, EngageBooking::where('engage_organization_location_id', $this->org->id)->count());
    }

    public function test_create_webhook_imports_one_appointment_and_skips_one_being_saved_locally(): void
    {
        $this->appointments = [$this->appointment('a1', 'pending')];

        // Our own booking flow has saved the booking but not yet the Lead Connector id.
        $local = EngageBooking::create([
            'customer_id' => $this->customerId,
            'product_id' => $this->rental->product_id,
            'product_rental_id' => $this->rental->id,
            'check_in_date' => '2026-12-16',
            'check_out_date' => '2026-12-22',
            'quantity' => 1,
            'base_amount' => 228,
            'discount_amount' => 0,
            'total_amount' => 228,
            'security_deposit_amount' => 0,
            'status' => 'requested',
            'engage_organization_location_id' => $this->org->id,
        ]);

        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1']], 'AppointmentCreate');
        $this->assertSame(1, EngageBooking::where('engage_organization_location_id', $this->org->id)->count());

        $local->delete();
        $this->service()->handleWebhook($this->org->id, ['appointment' => ['id' => 'a1']], 'AppointmentCreate');
        $this->assertSame('sb-a1', EngageBooking::where('ghl_appointment_id', 'a1')->value('ghl_booking_id'));
    }

    public function test_create_webhook_marks_booking_as_from_webhook_and_links_the_log(): void
    {
        $this->appointments = [$this->appointment('a1', 'pending')];

        $this->app->make(GhlService::class)->handleInboundWebhook(
            ['type' => 'AppointmentCreate', 'locationId' => $this->org->engage_location_id, 'appointment' => ['id' => 'a1']],
            'AppointmentCreate'
        );

        $booking = EngageBooking::where('ghl_appointment_id', 'a1')->firstOrFail();
        $this->assertSame(EngageBooking::SOURCE_LEAD_CONNECTOR_WEBHOOK, $booking->source);

        $log = WebhookLog::where('event_type', 'AppointmentCreate')->latest('created_at')->firstOrFail();
        $this->assertSame('processed', $log->status);
        $this->assertSame('booking', $log->loggable_type);
        $this->assertSame($booking->id, $log->loggable_id);
    }

    public function test_repeat_invoice_paid_webhook_links_to_the_booking_without_changing_it(): void
    {
        $this->appointments = [$this->appointment('a1', 'completed')];
        $this->service()->pullRentalAppointments($this->org->id);
        $booking = EngageBooking::where('ghl_appointment_id', 'a1')->firstOrFail();
        $booking->update(['ghl_invoice_status' => 'paid']);

        $this->app->make(GhlService::class)->handleInboundWebhook(
            ['type' => 'InvoicePaid', 'locationId' => $this->org->engage_location_id, '_id' => 'inv-a1', 'status' => 'paid'],
            'InvoicePaid'
        );

        $log = WebhookLog::where('event_type', 'InvoicePaid')->latest('created_at')->firstOrFail();
        $this->assertSame('booking', $log->loggable_type);
        $this->assertSame($booking->id, $log->loggable_id);
    }

    public function test_create_webhook_retries_until_the_new_appointment_is_listed(): void
    {
        config(['booking.appointment_webhook_retry_seconds' => [0, 0]]);
        $this->appointments = [$this->appointment('a1', 'pending')];
        $this->hiddenForCalls = 2;

        $this->app->make(GhlService::class)->handleInboundWebhook(
            ['type' => 'AppointmentCreate', 'locationId' => $this->org->engage_location_id, 'appointment' => ['id' => 'a1']],
            'AppointmentCreate'
        );

        $this->assertSame(3, $this->searchCalls);
        $this->assertSame(EngageBooking::SOURCE_LEAD_CONNECTOR_WEBHOOK, EngageBooking::where('ghl_appointment_id', 'a1')->value('source'));
    }

    public function test_sync_import_of_an_appointment_the_webhook_missed_counts_as_webhook(): void
    {
        config(['booking.appointment_webhook_retry_seconds' => []]);
        $this->appointments = [$this->appointment('a1', 'pending')];
        $this->hiddenForCalls = 1;

        $this->app->make(GhlService::class)->handleInboundWebhook(
            ['type' => 'AppointmentCreate', 'locationId' => $this->org->engage_location_id, 'appointment' => ['id' => 'a1']],
            'AppointmentCreate'
        );
        $this->assertSame(0, EngageBooking::where('ghl_appointment_id', 'a1')->count());

        $this->service()->pullRentalAppointments($this->org->id);

        $booking = EngageBooking::where('ghl_appointment_id', 'a1')->firstOrFail();
        $this->assertSame(EngageBooking::SOURCE_LEAD_CONNECTOR_WEBHOOK, $booking->source);
        $log = WebhookLog::where('event_type', 'AppointmentCreate')->latest('created_at')->firstOrFail();
        $this->assertSame($booking->id, $log->loggable_id);
    }

    public function test_blocked_organizations_are_not_synced(): void
    {
        $blocked = $this->makeOrganization('Blocked');
        DB::table('engage_organization_locations')->where('id', $blocked->id)->update(['status' => 'blocked']);
        foreach ([$this->org, $blocked] as $org) {
            DB::table('engage_tokens')->insert([
                'id' => (string) Str::ulid(),
                'engage_organization_location_id' => $org->id,
                'token_type' => 'location',
                'access_token' => 'token',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $ids = GhlFullSyncService::locationIdsWithEngageSettings();

        $this->assertContains($this->org->id, $ids);
        $this->assertNotContains($blocked->id, $ids);
    }

    /** Three campsites booked in one Lead Connector order: one serviceBookingId, one invoice. */
    private function multiCampsiteOrder(string $paymentStatus = 'pending'): array
    {
        $rentals = [$this->rental];
        foreach (['Site 8', 'Site 9'] as $name) {
            $productId = $this->makeProduct($this->org, ['product_type' => 'SERVICE', 'name' => $name]);
            $rentals[] = EngageProductRental::create([
                'product_id' => $productId,
                'name' => $name,
                'ghl_id' => 'cal-'.Str::random(8),
                'ghl_product_id' => 'prod-'.Str::random(8),
                'service_id' => 'svc',
                'is_active' => true,
            ]);
        }
        $this->rental->update(['ghl_product_id' => 'prod-'.Str::random(8)]);

        $stays = [['2026-12-01', '2026-12-03', 38], ['2026-12-05', '2026-12-06', 58], ['2026-12-10', '2026-12-12', 52]];
        $this->appointments = [];
        foreach ($rentals as $i => $rental) {
            [$in, $out, $amount] = $stays[$i];
            $this->appointments[] = $this->appointment('m'.$i, $paymentStatus, [
                'serviceBookingId' => 'sb-order',
                'calendarId' => $rental->ghl_id,
                'startTime' => $in.'T17:00:00.000Z',
                'endTime' => $out.'T17:00:00.000Z',
                'paymentMeta' => ['invoiceIds' => ['inv-order'], 'totalAmount' => $amount, 'amount' => $amount],
            ]);
        }

        return $rentals;
    }

    public function test_pull_creates_one_booking_per_campsite_of_a_multi_campsite_order(): void
    {
        $rentals = $this->multiCampsiteOrder();

        $first = $this->service()->pullRentalAppointments($this->org->id);
        $second = $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame(3, $first['created']);
        $this->assertSame(0, $second['created'] + $second['updated']);

        $bookings = EngageBooking::with('transactions')->where('ghl_booking_id', 'sb-order')->orderBy('check_in_date')->get();
        $this->assertCount(3, $bookings);
        $this->assertSame(['m0', 'm1', 'm2'], $bookings->pluck('ghl_appointment_id')->all());
        $this->assertSame(collect($rentals)->pluck('id')->all(), $bookings->pluck('product_rental_id')->all());
        $this->assertSame(['2026-12-01', '2026-12-05', '2026-12-10'], $bookings->map(fn ($b) => $b->check_in_date->toDateString())->all());
        $this->assertSame([38.0, 58.0, 52.0], $bookings->map(fn ($b) => (float) $b->total_amount)->all());
        $this->assertSame([1, 1, 1], $bookings->map(fn ($b) => $b->transactions->count())->all());
        $this->assertSame(['inv-order'], $bookings->pluck('ghl_invoice_id')->unique()->values()->all());
    }

    public function test_webhooks_of_a_multi_campsite_order_each_create_and_link_their_own_booking(): void
    {
        $this->multiCampsiteOrder();
        $ghl = $this->app->make(GhlService::class);

        foreach (['m0', 'm1', 'm2'] as $id) {
            $ghl->handleInboundWebhook(['type' => 'AppointmentCreate', 'locationId' => $this->org->engage_location_id, 'appointment' => ['id' => $id]], 'AppointmentCreate');
        }

        $bookings = EngageBooking::where('ghl_booking_id', 'sb-order')->get()->keyBy('ghl_appointment_id');
        $this->assertCount(3, $bookings);
        $this->assertSame([EngageBooking::SOURCE_LEAD_CONNECTOR_WEBHOOK], $bookings->pluck('source')->unique()->values()->all());

        foreach (WebhookLog::where('event_type', 'AppointmentCreate')->get() as $log) {
            $this->assertSame($bookings[$log->payload['appointment']['id']]->id, $log->loggable_id);
        }

        // Paying the shared invoice marks all three paid.
        $ghl->handleInboundWebhook(['type' => 'InvoicePaid', 'locationId' => $this->org->engage_location_id, '_id' => 'inv-order', 'status' => 'paid'], 'InvoicePaid');
        foreach (EngageBooking::with('transactions')->where('ghl_booking_id', 'sb-order')->get() as $booking) {
            $this->assertTrue($booking->isPaid(), $booking->ghl_appointment_id.' should be paid');
        }
    }

    public function test_our_own_booking_is_linked_only_to_the_appointment_on_its_campsite(): void
    {
        $rentals = $this->multiCampsiteOrder();
        // Saved by our booking flow: Lead Connector booking/invoice id known, appointment id not.
        $own = $this->websiteBooking(false, [
            'product_id' => $rentals[1]->product_id,
            'product_rental_id' => $rentals[1]->id,
            'check_in_date' => '2026-12-05',
            'check_out_date' => '2026-12-06',
            'ghl_booking_id' => 'sb-order',
            'ghl_invoice_id' => 'inv-order',
        ]);
        $own->forceFill(['updated_at' => now()->subHour()])->saveQuietly();

        $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame('m1', $own->fresh()->ghl_appointment_id);
        $this->assertSame(3, EngageBooking::where('ghl_booking_id', 'sb-order')->count());
    }

    public function test_paid_invoice_pull_marks_each_campsite_booking_paid_without_creating_one(): void
    {
        $rentals = $this->multiCampsiteOrder();
        $this->service()->pullRentalAppointments($this->org->id);

        $invoice = [
            '_id' => 'inv-order',
            'status' => 'paid',
            'total' => 148,
            'contactDetails' => ['id' => 'contact-1'],
            'invoiceItems' => collect($rentals)->map(fn ($r) => ['productId' => $r->ghl_product_id, 'name' => $r->name, 'amount' => 50, 'qty' => 1])->all(),
        ];
        $sync = $this->app->make(GhlFullSyncService::class);
        $method = new \ReflectionMethod($sync, 'upsertPaidInvoice');
        $result = $method->invoke($sync, $this->org->id, $invoice, []);

        $this->assertTrue($result['rental']);
        $bookings = EngageBooking::with('transactions')->where('ghl_booking_id', 'sb-order')->get();
        $this->assertCount(3, $bookings);
        $this->assertSame(3, EngageRentalTransaction::where('ghl_invoice_id', 'inv-order')->count());
        foreach ($bookings as $booking) {
            $this->assertTrue($booking->isPaid());
        }
    }

    public function test_unknown_contact_and_cancelled_appointment_are_not_imported(): void
    {
        $this->appointments = [
            $this->appointment('a1', 'pending', ['contactId' => 'someone-else']),
            $this->appointment('a2', 'pending', ['appointmentStatus' => 'cancelled']),
        ];

        $result = $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['skipped_unknown_contact']);
        $this->assertSame(1, $result['skipped']);
    }

    private function websiteBooking(bool $paid, array $overrides = []): EngageBooking
    {
        $booking = EngageBooking::create($overrides + [
            'customer_id' => $this->customerId,
            'product_id' => $this->rental->product_id,
            'product_rental_id' => $this->rental->id,
            'check_in_date' => '2026-12-16',
            'check_out_date' => '2026-12-22',
            'quantity' => 1,
            'base_amount' => 228,
            'discount_amount' => 0,
            'total_amount' => 228,
            'security_deposit_amount' => 0,
            'status' => 'confirmed',
            'source' => EngageBooking::SOURCE_WEBSITE,
            'ghl_invoice_id' => 'text2pay-1',
            'engage_organization_location_id' => $this->org->id,
        ]);
        $booking->forceFill(['updated_at' => now()->subHour()])->saveQuietly();
        $this->app->make(RentalTransactionService::class)->createFromBooking($booking, 'card', $paid ? 'paid' : 'pending');

        return $booking;
    }

    public function test_appointment_links_to_a_local_booking_for_the_same_stay_instead_of_duplicating(): void
    {
        $website = $this->websiteBooking(paid: true);
        $this->appointments = [$this->appointment('a1', 'pending')];

        $result = $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame(1, $result['linked']);
        $this->assertSame(0, $result['created']);
        $this->assertSame(1, EngageBooking::where('engage_organization_location_id', $this->org->id)->count());
        $this->assertSame('sb-a1', $website->fresh()->ghl_booking_id);
        $this->assertSame('a1', $website->fresh()->ghl_appointment_id);
    }

    public function test_both_paid_for_the_same_stay_stays_two_bookings_for_a_refund(): void
    {
        $this->websiteBooking(paid: true);
        $this->appointments = [$this->appointment('a1', 'completed')];

        $result = $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame(1, $result['created']);
        $this->assertSame(2, EngageBooking::where('engage_organization_location_id', $this->org->id)->count());
    }

    public function test_booking_is_cancelled_when_its_appointment_disappears_from_a_complete_list(): void
    {
        $this->appointments = [
            $this->appointment('a1', 'pending'),
            $this->appointment('a2', 'completed', ['startTime' => '2027-02-01T17:00:00.000Z', 'endTime' => '2027-02-03T17:00:00.000Z']),
            $this->appointment('a3', 'pending', ['startTime' => '2027-03-01T17:00:00.000Z', 'endTime' => '2027-03-03T17:00:00.000Z']),
        ];
        $this->service()->pullRentalAppointments($this->org->id);

        // a1 (unpaid) and a2 (paid) deleted in Lead Connector; a3 still there.
        $this->appointments = [$this->appointment('a3', 'pending', ['startTime' => '2027-03-01T17:00:00.000Z', 'endTime' => '2027-03-03T17:00:00.000Z'])];
        $result = $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame(2, $result['cancelled']);
        $this->assertSame('cancelled', EngageBooking::where('ghl_appointment_id', 'a1')->value('status'));
        $this->assertSame('cancelled', EngageBooking::where('ghl_appointment_id', 'a2')->value('status'));
        $this->assertSame('confirmed', EngageBooking::where('ghl_appointment_id', 'a3')->value('status'));
    }

    public function test_nothing_is_cancelled_when_the_list_is_empty(): void
    {
        $this->appointments = [$this->appointment('a1', 'pending')];
        $this->service()->pullRentalAppointments($this->org->id);

        $this->appointments = [];
        $this->service()->pullRentalAppointments($this->org->id);

        $this->assertSame('confirmed', EngageBooking::where('ghl_appointment_id', 'a1')->value('status'));
    }
}
