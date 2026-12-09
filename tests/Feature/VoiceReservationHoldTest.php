<?php

namespace Tests\Feature;

use App\Models\EngageBooking;
use App\Models\EngageBookingMessage;
use App\Models\EngageOrganizationLocation;
use App\Models\EngageRentalTransaction;
use App\Models\OrganizationSetting;
use App\Services\GhlBookingService;
use App\Services\GhlService;
use App\Services\Messaging\LeadConnectorSmsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Mockery;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/** Phase 6: unpaid Voice AI reservations are released after the campground's hold time. Lead Connector is faked. */
class VoiceReservationHoldTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    private EngageOrganizationLocation $org;

    private string $productId;

    /** @var list<string> */
    private array $voided = [];

    /** @var list<string> */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->makeOrganization('Pines');
        $this->productId = $this->makeProduct($this->org, ['product_type' => 'SERVICE', 'name' => 'Site 5']);

        $ghlBooking = Mockery::mock(GhlBookingService::class);
        $ghlBooking->shouldReceive('voidInvoice')->andReturnUsing(function (EngageBooking $b) {
            $this->voided[] = $b->id;
        });
        $ghlBooking->shouldReceive('cancelBooking');
        $this->app->instance(GhlBookingService::class, $ghlBooking);

        $ghl = Mockery::mock(GhlService::class)->makePartial();
        $ghl->shouldReceive('reconcileInvoiceStatus')->andReturnUsing(fn (EngageBooking $b) => $b);
        $this->app->instance(GhlService::class, $ghl);

        $sms = Mockery::mock(LeadConnectorSmsService::class);
        $sms->shouldReceive('send')->andReturnUsing(function ($customer, $orgId, string $message) {
            $this->texts[] = $message;

            return 'msg-1';
        });
        $this->app->instance(LeadConnectorSmsService::class, $sms);
    }

    private function reservation(int $hoursAgo, array $extra = []): EngageBooking
    {
        $customerId = $this->makeCustomer([$this->org], ['phone' => '+15550102030']);
        $id = $this->makeBooking($this->org, $customerId, $this->productId);
        EngageBooking::whereKey($id)->update($extra + [
            'source' => 'voice_ai',
            'status' => 'pending',
            'ghl_booking_id' => 'lcb-'.Str::random(6),
            'ghl_invoice_id' => 'inv-'.Str::random(6),
            'check_in_date' => '2027-02-15',
            'check_out_date' => '2027-02-17',
            'created_at' => now()->subHours($hoursAgo),
        ]);

        return EngageBooking::findOrFail($id);
    }

    private function runJob(array $options = []): void
    {
        $this->artisan('bookings:void-unpaid-invoices', $options + ['--location' => $this->org->id]);
    }

    public function test_unpaid_voice_reservation_past_24_hours_is_released_and_the_guest_texted(): void
    {
        $old = $this->reservation(25);
        $fresh = $this->reservation(20);

        $this->runJob();

        $this->assertSame('cancelled', $old->fresh()->status);
        $this->assertSame('pending', $fresh->fresh()->status);
        $this->assertSame([$old->id], $this->voided);

        $this->assertCount(1, $this->texts);
        $this->assertStringContainsString('Site 5, Feb 15–17, 2027, was released because it wasn\'t paid in time', $this->texts[0]);
        $this->assertSame('sent', EngageBookingMessage::where('booking_id', $old->id)->where('purpose', 'released')->sole()->status);
    }

    public function test_campground_hold_time_is_used(): void
    {
        OrganizationSetting::create(['engage_organization_location_id' => $this->org->id, 'voice_hold_hours' => 2]);
        $booking = $this->reservation(3);

        $this->runJob();

        $this->assertSame('cancelled', $booking->fresh()->status);
    }

    public function test_paid_and_non_voice_reservations_are_left_alone(): void
    {
        $paid = $this->reservation(30);
        EngageRentalTransaction::create([
            'engage_organization_location_id' => $this->org->id, 'booking_id' => $paid->id,
            'customer_id' => $paid->customer_id, 'product_id' => $this->productId,
            'amount' => 100, 'status' => 'paid', 'payment_method' => 'card',
        ]);
        $partly = $this->reservation(30, ['ghl_invoice_status' => 'partially_paid']);
        $pos = $this->reservation(30, ['source' => 'pos']);

        $this->runJob();

        $this->assertSame('pending', $paid->fresh()->status);
        $this->assertSame('pending', $partly->fresh()->status);
        $this->assertSame('pending', $pos->fresh()->status);
        $this->assertSame([], $this->voided);
        $this->assertSame([], $this->texts);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $booking = $this->reservation(25);

        $this->runJob(['--dry-run' => true]);

        $this->assertSame('pending', $booking->fresh()->status);
        $this->assertSame([], $this->voided);
    }

    public function test_owner_sets_the_hold_time_in_settings(): void
    {
        $owner = $this->makeUser(['owner'], $this->org);
        $headers = $this->tokenFor($owner, $this->org);

        $this->getJson('/api/v1/organization/settings', $headers)->assertJsonPath('data.voice_agent.hold_hours', 24);
        $this->putJson('/api/v1/organization/settings', ['voice_hold_hours' => 6], $headers)
            ->assertOk()->assertJsonPath('data.voice_agent.hold_hours', 6);
        $this->putJson('/api/v1/organization/settings', ['voice_hold_hours' => 0], $headers)->assertUnprocessable();
        $this->putJson('/api/v1/organization/settings', ['voice_hold_hours' => 500], $headers)->assertUnprocessable();

        $this->assertSame(6, OrganizationSetting::voiceHoldHoursFor($this->org->id));
    }
}
