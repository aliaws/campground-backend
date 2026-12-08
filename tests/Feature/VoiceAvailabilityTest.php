<?php

namespace Tests\Feature;

use App\Integrations\GHL\GhlServiceDetail;
use App\Models\EngageBooking;
use App\Models\EngageOrganizationLocation;
use App\Models\EngageProduct;
use App\Models\EngageProductRental;
use App\Models\EngageProductRentalCategory;
use App\Models\VoiceAgentKey;
use App\Services\GhlBookingService;
use App\Services\GhlRentalGateway;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Mockery;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/** Phase 3: GET /api/v1/voice/availability. */
class VoiceAvailabilityTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    private EngageOrganizationLocation $org;

    private string $key;

    /** Lead Connector service detail per ghl_id (nightly price, stock, min stay). */
    private array $ghl = [];

    /** ghl_ids Lead Connector says are taken. */
    private array $takenInLeadConnector = [];

    private bool $leadConnectorDown = false;

    private string $in;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = $this->makeOrganization('Pines');
        $this->org->update(['timezone' => 'America/Chicago']);
        $this->key = VoiceAgentKey::generateFor($this->org->id)->plainKey();
        $this->in = CarbonImmutable::now('America/Chicago')->addDays(30)->toDateString();
        $this->out = CarbonImmutable::parse($this->in)->addDays(3)->toDateString();

        $gateway = Mockery::mock(GhlRentalGateway::class);
        $gateway->shouldReceive('fetchServiceDetails')->andReturnUsing(function (array $ids) {
            if ($this->leadConnectorDown) {
                throw new \RuntimeException('Lead Connector unreachable');
            }

            return collect($ids)->filter(fn ($id) => isset($this->ghl[$id]))
                ->mapWithKeys(fn ($id) => [$id => new GhlServiceDetail($this->ghl[$id])])->all();
        });
        $this->app->instance(GhlRentalGateway::class, $gateway);

        $booking = Mockery::mock(GhlBookingService::class);
        $booking->shouldReceive('isRentalAvailable')->andReturnUsing(function (EngageProductRental $rental) {
            if ($this->leadConnectorDown) {
                throw new \RuntimeException('Lead Connector unreachable');
            }

            return ! in_array($rental->ghl_id, $this->takenInLeadConnector, true);
        });
        $this->app->instance(GhlBookingService::class, $booking);
    }

    private function category(string $name, ?string $type, ?EngageOrganizationLocation $org = null): string
    {
        $ghlId = 'cat-'.Str::random(8);
        EngageProductRentalCategory::create([
            'name' => $name, 'site_type' => $type, 'ghl_category_id' => $ghlId,
            'engage_organization_location_id' => ($org ?? $this->org)->id,
        ]);

        return $ghlId;
    }

    private function site(string $name, string $categoryGhlId, float $nightly, array $extra = [], ?EngageOrganizationLocation $org = null): EngageProductRental
    {
        $productId = $this->makeProduct($org ?? $this->org, ['product_type' => 'SERVICE', 'name' => $name]);
        $ghlId = 'svc-'.Str::random(8);
        $ghlExtra = $extra['_ghl'] ?? [];
        unset($extra['_ghl']);
        $rental = EngageProductRental::create($extra + [
            'product_id' => $productId, 'name' => 'Regular', 'ghl_id' => $ghlId, 'service_id' => $ghlId,
            'is_active' => true, 'service_category_id' => $categoryGhlId, 'quantity' => 1, 'listing_price' => $nightly,
        ]);
        EngageProduct::whereKey($productId)->update(['product_rental_id' => $rental->id]);
        $this->ghl[$ghlId] = [
            '_id' => $ghlId, 'quantity' => $extra['quantity'] ?? 1,
            'pricingRule' => ['basePrice' => ['value' => $nightly, 'strategy' => 'per_day'], 'rules' => []],
        ] + $ghlExtra;

        return $rental;
    }

    private function book(EngageProductRental $rental, string $in, string $out, string $status = 'confirmed'): void
    {
        $customerId = $this->makeCustomer([$this->org]);
        EngageBooking::create([
            'customer_id' => $customerId, 'product_id' => $rental->product_id, 'product_rental_id' => $rental->id,
            'check_in_date' => $in, 'check_out_date' => $out, 'quantity' => 1,
            'base_amount' => 0, 'discount_amount' => 0, 'total_amount' => 0, 'security_deposit_amount' => 0,
            'status' => $status, 'engage_organization_location_id' => $this->org->id,
        ]);
    }

    private function ask(array $query, ?string $key = null)
    {
        return $this->getJson('/api/v1/voice/availability?'.http_build_query($query), ['Authorization' => 'Bearer '.($key ?? $this->key)]);
    }

    public function test_returns_at_most_three_open_sites_cheapest_first(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $this->site('Site 1 – Lakeside Tent', $tent, 42);
        $this->site('Site 2 – Lakeside Tent', $tent, 42);
        $this->site('Site 3 – Wooded Tent', $tent, 35);
        $this->site('Site 4 – Hilltop Tent', $tent, 50);
        $booked = $this->site('Site 5 – Creek Tent', $tent, 20);
        $this->book($booked, $this->in, $this->out);

        $this->ask(['check_in' => $this->in, 'check_out' => $this->out, 'site_type' => 'tent'])
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('count', 3)
            ->assertJsonPath('nights', 3)
            ->assertJsonPath('options.0.name', 'Site 3 – Wooded Tent')
            ->assertJsonPath('options.0.nightly', 35)
            ->assertJsonPath('options.0.total', 105)
            ->assertJsonPath('options.2.name', 'Site 2 – Lakeside Tent')
            ->assertJsonPath('summary', 'Site 3 Wooded Tent, $35 a night, $105 total; Site 1 Lakeside Tent, $42 a night, $126 total; Site 2 Lakeside Tent, $42 a night, $126 total')
            ->assertJsonPath('message', '');
    }

    public function test_site_taken_in_lead_connector_is_skipped(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $cheap = $this->site('Site 3 – Wooded Tent', $tent, 35);
        $this->site('Site 1 – Lakeside Tent', $tent, 42);
        $this->takenInLeadConnector[] = $cheap->ghl_id;

        $this->ask(['check_in' => $this->in, 'check_out' => $this->out])
            ->assertJsonPath('count', 1)
            ->assertJsonPath('options.0.name', 'Site 1 – Lakeside Tent');
    }

    public function test_filters_by_loose_site_type_guests_and_rig_length(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $electric = $this->category('Electric Sites', 'electric');
        $pull = $this->category('Pull-Thru RV Sites', 'pull_thru');
        $this->site('Tent 1', $tent, 30);
        $this->site('Electric Short', $electric, 40, ['max_rig_length_ft' => 25]);
        $this->site('Electric Small', $electric, 41, ['max_guests' => 2]);
        $this->site('Pull Thru Any', $pull, 60);

        $names = fn ($r) => collect($r->json('options'))->pluck('name')->all();

        $this->assertSame(['Electric Short', 'Electric Small', 'Pull Thru Any'], $names($this->ask(['check_in' => $this->in, 'nights' => 3, 'site_type' => 'RV'])));
        $this->assertSame(['Electric Small', 'Pull Thru Any'], $names($this->ask(['check_in' => $this->in, 'nights' => 3, 'site_type' => 'camper', 'rig_length_ft' => '32 ft'])));
        $this->assertSame(['Electric Short', 'Pull Thru Any'], $names($this->ask(['check_in' => $this->in, 'nights' => 3, 'site_type' => 'rv', 'guests' => '4 people'])));
        $this->assertSame(['Tent 1'], $names($this->ask(['check_in' => $this->in, 'nights' => 3, 'site_type' => 'tent'])));
        $this->assertCount(3, $this->ask(['check_in' => $this->in, 'nights' => 3, 'site_type' => 'any'])->json('options'));
    }

    public function test_full_dates_return_the_nearest_open_dates(): void
    {
        $tent = $this->category('Tent Sites', 'tent');
        $site = $this->site('Site 1 – Lakeside Tent', $tent, 42);
        // Booked from 2 days before to 2 days after the asked stay: the first open
        // 3-night window is right after that booking ends.
        $blockFrom = CarbonImmutable::parse($this->in)->subDays(2)->toDateString();
        $blockTo = CarbonImmutable::parse($this->out)->addDays(2)->toDateString();
        $this->book($site, $blockFrom, $blockTo);

        $res = $this->ask(['check_in' => $this->in, 'check_out' => $this->out])
            ->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('count', 0)
            ->assertJsonPath('options', []);

        $this->assertStringStartsWith('Nothing open for those dates. The closest open dates are ', $res->json('message'));
        // Earlier window (ends on the booking's first night) or later one (starts when it ends).
        $this->assertContains($res->json('nearest_check_in'), [
            CarbonImmutable::parse($blockFrom)->subDays(3)->toDateString(),
            $blockTo,
        ]);
    }

    public function test_cancelled_reservations_do_not_block_a_site(): void
    {
        $site = $this->site('Site 1', $this->category('Tent Sites', 'tent'), 42);
        $this->book($site, $this->in, $this->out, 'cancelled');

        $this->ask(['check_in' => $this->in, 'check_out' => $this->out])->assertJsonPath('count', 1);
    }

    public function test_stay_shorter_than_the_minimum_is_not_offered(): void
    {
        $this->site('Two Night Min', $this->category('Tent Sites', 'tent'), 42, ['_ghl' => ['minDuration' => 5]]);

        $this->ask(['check_in' => $this->in, 'check_out' => $this->out])->assertJsonPath('available', false);
    }

    public function test_bad_input_returns_200_with_a_sentence(): void
    {
        $this->ask([])->assertOk()->assertJsonPath('available', false)->assertJsonPath('message', 'I need a check-in date.');

        $past = CarbonImmutable::now('America/Chicago')->subDays(3)->toDateString();
        $this->assertStringContainsString('already passed', $this->ask(['check_in' => $past, 'nights' => 2])->json('message'));

        $this->ask(['check_in' => $this->in, 'check_out' => $this->in])
            ->assertJsonPath('message', 'The check-out date must be after the check-in date.');

        $this->ask(['check_in' => $this->in])
            ->assertJsonPath('message', 'I need a check-out date or the number of nights.');

        $this->ask(['check_in' => 'someday', 'nights' => 2])->assertJsonPath('message', 'I need a check-in date.');
    }

    public function test_lead_connector_down_still_answers_from_local_prices(): void
    {
        $this->site('Site 1', $this->category('Tent Sites', 'tent'), 42);
        $this->leadConnectorDown = true;

        $this->ask(['check_in' => $this->in, 'nights' => 2])
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('options.0.total', 84);
    }

    public function test_never_shows_another_campgrounds_sites(): void
    {
        $other = $this->makeOrganization('Other');
        $otherKey = VoiceAgentKey::generateFor($other->id)->plainKey();
        $this->site('Mine', $this->category('Tent Sites', 'tent'), 42);
        $this->site('Theirs', $this->category('Tent Sites', 'tent', $other), 10, [], $other);

        $this->ask(['check_in' => $this->in, 'nights' => 2])->assertJsonPath('options.0.name', 'Mine')->assertJsonPath('count', 1);
        $this->ask(['check_in' => $this->in, 'nights' => 2], $otherKey)->assertJsonPath('options.0.name', 'Theirs')->assertJsonPath('count', 1);
    }
}
