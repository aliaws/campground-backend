<?php

namespace Tests\Feature;

use App\Integrations\GHL\GhlClient;
use App\Integrations\GHL\GhlServiceDetail;
use App\Models\EngageBooking;
use App\Models\EngageProductRental;
use App\Services\GhlBookingService;
use App\Services\GhlRentalGateway;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/**
 * GhlBookingService::updateBooking() sends what Lead Connector's own
 * calendar page sends on Save (captured 2026-12-02): PUT backend
 * calendars/bookings/manage/{serviceBookingId}, same booking id.
 */
class LeadConnectorBookingUpdateTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    public function test_update_puts_the_new_stay_to_the_same_lead_connector_booking(): void
    {
        $org = $this->makeOrganization('Camp');
        $productId = $this->makeProduct($org, ['product_type' => 'SERVICE', 'name' => 'Site 5 – Open Meadow Tent']);
        $rental = EngageProductRental::create([
            'product_id' => $productId, 'name' => 'Regular', 'ghl_id' => '6a6e2eec6f03f1f5086a6318',
            'service_id' => '6a6e2eec6f03f1f5086a6318', 'is_active' => true,
        ]);
        $customerId = $this->makeCustomer([$org], ['name' => 'waqas sahh']);
        DB::table('engage_customers_locations')->where('customer_id', $customerId)->update(['ghl_contact_id' => 'fEkWBqGRKZZshx7jpFqs']);

        $booking = EngageBooking::create([
            'customer_id' => $customerId, 'product_id' => $productId, 'product_rental_id' => $rental->id,
            'check_in_date' => '2027-03-05', 'check_out_date' => '2027-03-07', 'quantity' => 1,
            'base_amount' => 76, 'discount_amount' => 0, 'total_amount' => 76, 'security_deposit_amount' => 0,
            'status' => 'pending', 'ghl_booking_id' => 'PwRxmufimRAIR4qjOjap',
            'engage_organization_location_id' => $org->id,
        ]);

        $gateway = Mockery::mock(GhlRentalGateway::class);
        $gateway->shouldReceive('fetchRentalDetail')->andReturn(new GhlServiceDetail([
            '_id' => $rental->ghl_id,
            'bookingPeriodType' => 'date-time-selection',
            'isVariantsEnabled' => false,
            'productId' => '6a6e2eec6642228b1bf41c83',
            'pricingRule' => ['basePrice' => ['value' => 38, 'strategy' => 'per_day'], 'rules' => []],
        ]));
        $this->app->instance(GhlRentalGateway::class, $gateway);

        $sent = null;
        $client = Mockery::mock(GhlClient::class);
        $client->shouldReceive('getLocationId')->andReturn('Ot9iyC7HpdN291xRtr6m');
        $client->shouldReceive('getTimezone')->andReturn('America/Chicago');
        $client->shouldReceive('putToBackend')->once()->andReturnUsing(function (string $endpoint, array $payload) use (&$sent) {
            $sent = [$endpoint, $payload];

            return ['ok' => true];
        });
        $this->app->instance(GhlClient::class, $client);

        $this->app->make(GhlBookingService::class)->updateBooking($booking);

        [$endpoint, $payload] = $sent;
        $this->assertSame('calendars/bookings/manage/PwRxmufimRAIR4qjOjap', $endpoint);
        $this->assertSame('Ot9iyC7HpdN291xRtr6m', $payload['locationId']);
        $this->assertSame('fEkWBqGRKZZshx7jpFqs', $payload['contactId']);
        $this->assertSame('calendar_page', $payload['source']);
        $this->assertSame('rental', $payload['industryType']);
        $this->assertSame('waqas sahh', $payload['appointmentTitle']);

        $service = $payload['selectedSlotInfo']['services'][0];
        $this->assertSame('6a6e2eec6f03f1f5086a6318', $service['id']);
        $this->assertSame('6a6e2eec6f03f1f5086a6318', $service['masterListingId']);
        $this->assertSame('6a6e2eec6642228b1bf41c83', $service['productId']);
        $this->assertSame('booked', $service['status']);
        $this->assertSame(76.0, $service['price']);
        // Same time on both days (no fixed campsite times): exactly 2 nights.
        $this->assertSame('2027-03-05T18:00:00.000Z', $service['startDate']);
        $this->assertSame('2027-03-07T18:00:00.000Z', $service['endDate']);
    }
}
