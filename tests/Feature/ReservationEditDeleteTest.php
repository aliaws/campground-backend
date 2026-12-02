<?php

namespace Tests\Feature;

use App\Integrations\GHL\GhlServiceDetail;
use App\Models\EngageBooking;
use App\Models\EngageOrganizationLocation;
use App\Models\EngageProductRental;
use App\Models\EngageRefund;
use App\Models\User;
use App\Services\BookingService;
use App\Services\GhlBookingService;
use App\Services\GhlRentalGateway;
use App\Services\GhlService;
use App\Services\RentalTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/**
 * Staff edit and delete of a reservation (PUT / DELETE /bookings/{id}).
 * Lead Connector is mocked: the delete must remove the linked Lead
 * Connector booking first and change nothing locally when that fails.
 */
class ReservationEditDeleteTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    private EngageOrganizationLocation $org;

    private EngageProductRental $site1;

    private EngageProductRental $site2;

    private string $customerId;

    private User $owner;

    private User $staff;

    /** @var array<int, string> */
    private array $lcDeleted = [];

    /** @var array<int, string> */
    private array $lcVoided = [];

    private bool $lcDeleteFails = false;

    private bool $lcFree = true;

    /** @var array<int, array{0:string, 1:string}> date ranges asked to Lead Connector */
    private array $lcAvailabilityAsked = [];

    /** @var array<int, array> what updateBooking() was asked to send */
    private array $lcUpdates = [];

    private bool $lcUpdateFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->makeOrganization('Camp');
        $this->site1 = $this->makeSite('Site 1', 4);
        $this->site2 = $this->makeSite('Site 2', 2);
        $this->customerId = $this->makeCustomer([$this->org]);
        $this->owner = $this->makeUser(['owner'], $this->org);
        $this->staff = $this->makeUser(['staff'], $this->org);

        $gateway = Mockery::mock(GhlRentalGateway::class);
        $gateway->shouldReceive('fetchRentalDetail')->andReturnUsing(fn (EngageProductRental $r) => new GhlServiceDetail([
            '_id' => $r->ghl_id,
            'pricingRule' => ['basePrice' => ['value' => 40, 'strategy' => 'per_day'], 'rules' => []],
        ]));
        $this->app->instance(GhlRentalGateway::class, $gateway);

        $ghlBooking = Mockery::mock(GhlBookingService::class);
        $ghlBooking->shouldReceive('isRentalAvailable')->andReturnUsing(function ($rental, string $in, string $out) {
            $this->lcAvailabilityAsked[] = [$in, $out];

            return $this->lcFree;
        });
        $ghlBooking->shouldReceive('updateBooking')->andReturnUsing(function (EngageBooking $b) {
            if ($this->lcUpdateFails) {
                throw new \RuntimeException('Lead Connector refused');
            }
            $this->lcUpdates[] = [
                'ghl_booking_id' => $b->ghl_booking_id,
                'rental' => $b->product_rental_id,
                'in' => $b->check_in_date->toDateString(),
                'out' => $b->check_out_date->toDateString(),
                'total' => (float) $b->total_amount,
                'saved' => $b->isDirty() ? 'not yet' : 'already',
            ];
        });
        $ghlBooking->shouldReceive('cancelBooking')->andReturnUsing(function (EngageBooking $b) {
            if ($this->lcDeleteFails) {
                throw new \RuntimeException('Lead Connector unreachable');
            }
            $this->lcDeleted[] = $b->ghl_booking_id;
        });
        $ghlBooking->shouldReceive('voidInvoice')->andReturnUsing(function (EngageBooking $b) {
            $this->lcVoided[] = $b->ghl_invoice_id;
        });
        $this->app->instance(GhlBookingService::class, $ghlBooking);

        $ghl = Mockery::mock(GhlService::class);
        $ghl->shouldReceive('reconcileInvoiceStatus')->andReturnUsing(fn (EngageBooking $b) => $b);
        $ghl->shouldReceive('reconcileInvoiceStatusBatch')->andReturnUsing(fn ($rows) => collect($rows)->all());
        $ghl->shouldReceive('syncContactToGhl')->andReturnNull();
        $this->app->instance(GhlService::class, $ghl);
    }

    private function makeSite(string $name, ?int $capacity): EngageProductRental
    {
        $productId = $this->makeProduct($this->org, ['product_type' => 'SERVICE', 'status' => 'active', 'name' => $name]);
        $rental = EngageProductRental::create([
            'product_id' => $productId,
            'name' => 'Regular',
            'ghl_id' => 'cal-'.Str::random(8),
            'is_active' => true,
            'quantity' => 1,
            'max_guests' => $capacity,
        ]);
        DB::table('engage_products')->where('id', $productId)->update(['product_rental_id' => $rental->id]);

        return $rental;
    }

    private function booking(array $attributes = [], bool $paid = false): EngageBooking
    {
        $booking = EngageBooking::create($attributes + [
            'customer_id' => $this->customerId,
            'product_id' => $this->site1->product_id,
            'product_rental_id' => $this->site1->id,
            'check_in_date' => '2027-03-10',
            'check_out_date' => '2027-03-12',
            'quantity' => 1,
            'base_amount' => 80,
            'discount_amount' => 0,
            'total_amount' => 80,
            'security_deposit_amount' => 0,
            'status' => 'pending',
            'engage_organization_location_id' => $this->org->id,
        ]);
        app(RentalTransactionService::class)->createFromBooking($booking, 'cash', $paid ? 'paid' : 'pending');

        return $booking->fresh();
    }

    private function inLeadConnector(array $attributes = [], bool $paid = false): EngageBooking
    {
        return $this->booking($attributes + [
            'ghl_booking_id' => 'sb-'.Str::random(6),
            'ghl_appointment_id' => 'ap-'.Str::random(6),
            'ghl_invoice_id' => 'inv-'.Str::random(6),
            'ghl_invoice_status' => $paid ? 'paid' : 'sent',
        ], $paid);
    }

    public function test_staff_can_edit_guests_notes_and_guest_details_of_a_lead_connector_booking(): void
    {
        $booking = $this->inLeadConnector();

        $response = $this->putJson("/api/v1/bookings/{$booking->id}", [
            'guests' => 3,
            'notes' => 'Late arrival',
            'customer' => ['name' => 'Jane Camper', 'phone' => '555-0101'],
        ], $this->tokenFor($this->staff, $this->org));

        $response->assertOk()->assertJsonPath('data.guests', 3)->assertJsonPath('data.capacity', 4);
        $this->assertSame('Late arrival', $booking->fresh()->notes);
        $this->assertSame('Jane Camper', DB::table('engage_customers')->where('id', $this->customerId)->value('name'));
    }

    public function test_guest_count_cannot_go_over_the_campsite_capacity(): void
    {
        $booking = $this->booking();

        $this->putJson("/api/v1/bookings/{$booking->id}", ['guests' => 5], $this->tokenFor($this->staff, $this->org))
            ->assertStatus(422)->assertJsonPath('message', 'This campsite takes at most 4 guests.');
    }

    public function test_lead_connector_booking_moves_the_same_booking_there_first(): void
    {
        $booking = $this->inLeadConnector();

        $this->putJson("/api/v1/bookings/{$booking->id}", ['check_out_date' => '2027-03-14'], $this->tokenFor($this->owner, $this->org))
            ->assertOk();

        $fresh = $booking->fresh('transactions');
        $this->assertSame('2027-03-14', $fresh->check_out_date->toDateString());
        $this->assertSame($booking->ghl_booking_id, $fresh->ghl_booking_id);
        // Sent before saving here, for the same Lead Connector booking, re-priced for 4 nights.
        $this->assertCount(1, $this->lcUpdates);
        $this->assertSame($booking->ghl_booking_id, $this->lcUpdates[0]['ghl_booking_id']);
        $this->assertSame('2027-03-14', $this->lcUpdates[0]['out']);
        $this->assertSame('not yet', $this->lcUpdates[0]['saved']);
        $this->assertSame(160.0, $this->lcUpdates[0]['total']);
        $this->assertSame('160.00', (string) $fresh->total_amount);
        // Only the added nights were asked: Lead Connector can't leave the booking itself out.
        $this->assertSame([['2027-03-12', '2027-03-14']], $this->lcAvailabilityAsked);
        $this->assertSame(1, EngageBooking::where('engage_organization_location_id', $this->org->id)->count());
    }

    public function test_lead_connector_move_changes_nothing_here_when_it_fails_there(): void
    {
        $booking = $this->inLeadConnector();
        $this->lcUpdateFails = true;

        $this->putJson("/api/v1/bookings/{$booking->id}", ['check_in_date' => '2027-05-01', 'check_out_date' => '2027-05-03'], $this->tokenFor($this->owner, $this->org))
            ->assertStatus(422);

        $fresh = $booking->fresh();
        $this->assertSame('2027-03-10', $fresh->check_in_date->toDateString());
        $this->assertSame('80.00', (string) $fresh->total_amount);
    }

    public function test_campsite_of_a_lead_connector_booking_cannot_change(): void
    {
        $booking = $this->inLeadConnector();

        $this->putJson("/api/v1/bookings/{$booking->id}", ['campsite_id' => $this->site2->product_id], $this->tokenFor($this->owner, $this->org))
            ->assertStatus(422);

        $this->assertSame($this->site1->id, $booking->fresh()->product_rental_id);
        $this->assertSame([], $this->lcUpdates);
    }

    public function test_paid_lead_connector_booking_moves_but_keeps_what_was_paid(): void
    {
        $booking = $this->inLeadConnector([], paid: true);

        $this->putJson("/api/v1/bookings/{$booking->id}", ['check_in_date' => '2027-03-20', 'check_out_date' => '2027-03-22'], $this->tokenFor($this->owner, $this->org))
            ->assertOk();

        $this->assertSame('80.00', (string) $booking->fresh()->total_amount);
        $this->assertSame(80.0, $this->lcUpdates[0]['total']);
        $this->assertSame([['2027-03-20', '2027-03-22']], $this->lcAvailabilityAsked);
    }

    public function test_local_booking_moves_dates_and_site_with_availability_checked(): void
    {
        $booking = $this->booking(['guests' => 2]);
        $this->booking(['product_id' => $this->site2->product_id, 'product_rental_id' => $this->site2->id, 'check_in_date' => '2027-04-01', 'check_out_date' => '2027-04-03']);

        // Site 2 is taken on Apr 1-3: refused, nothing changes.
        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'campsite_id' => $this->site2->product_id, 'check_in_date' => '2027-04-02', 'check_out_date' => '2027-04-05',
        ], $this->tokenFor($this->owner, $this->org))->assertStatus(422);
        $this->assertSame($this->site1->id, $booking->fresh()->product_rental_id);

        // Free in Lead Connector too: moves, transaction follows.
        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'campsite_id' => $this->site2->product_id, 'check_in_date' => '2027-04-10', 'check_out_date' => '2027-04-12',
        ], $this->tokenFor($this->owner, $this->org))->assertOk();
        $fresh = $booking->fresh('transactions');
        $this->assertSame($this->site2->id, $fresh->product_rental_id);
        $this->assertSame('2027-04-10', $fresh->transactions->first()->check_in_date->toDateString());

        // Taken in Lead Connector: refused.
        $this->lcFree = false;
        $this->putJson("/api/v1/bookings/{$booking->id}", ['check_out_date' => '2027-04-13'], $this->tokenFor($this->owner, $this->org))
            ->assertStatus(422);
    }

    public function test_price_cannot_change_on_a_paid_booking(): void
    {
        $booking = $this->booking([], paid: true);

        $this->putJson("/api/v1/bookings/{$booking->id}", ['total_amount' => 50], $this->tokenFor($this->owner, $this->org))
            ->assertStatus(422)->assertJsonPath('message', 'The price of a paid reservation cannot be changed.');
    }

    public function test_unpaid_local_booking_price_changes_on_the_booking_and_its_transaction(): void
    {
        $booking = $this->booking();

        $this->putJson("/api/v1/bookings/{$booking->id}", ['total_amount' => 65], $this->tokenFor($this->owner, $this->org))->assertOk();
        $this->assertSame('65.00', (string) $booking->fresh()->total_amount);
        $this->assertSame('65.00', (string) $booking->fresh('transactions')->transactions->first()->amount);
    }

    public function test_delete_removes_the_lead_connector_booking_then_soft_deletes_and_frees_the_site(): void
    {
        $booking = $this->inLeadConnector();
        $headers = $this->tokenFor($this->owner, $this->org);

        $this->deleteJson("/api/v1/bookings/{$booking->id}", ['reason' => 'Guest called'], $headers)->assertOk();

        $this->assertSame([$booking->ghl_booking_id], $this->lcDeleted);
        $this->assertSame([$booking->ghl_invoice_id], $this->lcVoided);
        $this->assertNull(EngageBooking::find($booking->id));
        $trashed = EngageBooking::withTrashed()->find($booking->id);
        $this->assertSame('cancelled', $trashed->status);
        $this->assertSame($this->owner->id, $trashed->deleted_by_user_id);
        $this->assertSame('Guest called', $trashed->delete_reason);

        $this->assertSame(1, app(BookingService::class)->remainingStock($this->site1, 1, '2027-03-10', '2027-03-12'));
        $ids = collect($this->getJson('/api/v1/bookings', $headers)->json('data.data'))->pluck('id');
        $this->assertNotContains($booking->id, $ids);
        $this->getJson("/api/v1/bookings/{$booking->id}", $headers)->assertNotFound();
    }

    public function test_delete_changes_nothing_when_lead_connector_fails(): void
    {
        $booking = $this->inLeadConnector();
        $this->lcDeleteFails = true;

        $this->deleteJson("/api/v1/bookings/{$booking->id}", [], $this->tokenFor($this->owner, $this->org))->assertStatus(422);

        $this->assertNotNull(EngageBooking::find($booking->id));
        $this->assertSame('pending', $booking->fresh()->status);
    }

    public function test_paid_booking_must_be_refunded_in_full_before_delete(): void
    {
        $booking = $this->inLeadConnector([], paid: true);
        $headers = $this->tokenFor($this->owner, $this->org);

        $this->deleteJson("/api/v1/bookings/{$booking->id}", [], $headers)
            ->assertStatus(422)->assertJsonPath('message', 'This reservation is paid. Refund the remaining $80.00 first, then delete it.');

        $refund = fn (float $amount) => EngageRefund::create([
            'engage_organization_location_id' => $this->org->id,
            'rental_transaction_id' => $booking->transactions()->first()->id,
            'booking_id' => $booking->id,
            'customer_id' => $this->customerId,
            'amount' => $amount,
            'status' => EngageRefund::STATUS_RECORDED,
        ]);

        $refund(30);
        $this->deleteJson("/api/v1/bookings/{$booking->id}", [], $headers)->assertStatus(422);

        $refund(50);
        $this->getJson("/api/v1/bookings/{$booking->id}", $headers)->assertJsonPath('data.can_delete', true);
        $this->deleteJson("/api/v1/bookings/{$booking->id}", [], $headers)->assertOk();
        $this->assertSame([], $this->lcVoided, 'A paid invoice is never voided.');
    }

    public function test_staff_cannot_delete_or_cancel(): void
    {
        $booking = $this->booking();
        $headers = $this->tokenFor($this->staff, $this->org);

        $this->deleteJson("/api/v1/bookings/{$booking->id}", [], $headers)->assertForbidden();
        $this->patchJson("/api/v1/bookings/{$booking->id}/status", ['status' => 'cancelled'], $headers)->assertForbidden();
        $this->assertSame('pending', $booking->fresh()->status);
    }

    public function test_another_organization_cannot_edit_or_delete(): void
    {
        $other = $this->makeOrganization('Other');
        $headers = $this->tokenFor($this->makeUser(['owner'], $other), $other);
        $booking = $this->booking();

        $this->putJson("/api/v1/bookings/{$booking->id}", ['notes' => 'x'], $headers)->assertNotFound();
        $this->deleteJson("/api/v1/bookings/{$booking->id}", [], $headers)->assertNotFound();
    }
}
