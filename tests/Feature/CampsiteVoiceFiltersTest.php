<?php

namespace Tests\Feature;

use App\Models\EngageProduct;
use App\Models\EngageProductRental;
use App\Models\EngageProductRentalCategory;
use App\Services\GhlServiceSyncService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

/** Phase 2 of the voice agent: site type per Service Category, max rig length per campsite. */
class CampsiteVoiceFiltersTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // Both saves push to Lead Connector first; not under test here.
        $this->app->instance(GhlServiceSyncService::class, Mockery::mock(GhlServiceSyncService::class)->shouldIgnoreMissing());
    }

    public function test_new_categories_get_a_site_type_from_their_name(): void
    {
        $org = $this->makeOrganization('Pines');
        $make = fn (string $name) => EngageProductRentalCategory::create([
            'name' => $name, 'engage_organization_location_id' => $org->id, 'is_active' => true,
        ]);

        $this->assertSame('pull_thru', $make('Pull-Thru RV Sites')->site_type);
        $this->assertSame('cabin', $make('Cabins')->site_type);
        $this->assertNull($make('Default')->site_type);

        // A type given explicitly is kept, even "none".
        $explicit = EngageProductRentalCategory::create([
            'name' => 'Tent Sites', 'site_type' => null, 'engage_organization_location_id' => $org->id,
        ]);
        $this->assertNull($explicit->site_type);
    }

    public function test_owner_sets_and_clears_a_category_site_type(): void
    {
        $org = $this->makeOrganization('Pines');
        $owner = $this->makeUser(['owner'], $org);
        $category = EngageProductRentalCategory::create(['name' => 'Lakeside', 'engage_organization_location_id' => $org->id]);
        $this->assertNull($category->site_type);

        $this->putJson("/api/v1/service-categories/{$category->id}", ['name' => 'Lakeside', 'site_type' => 'electric'], $this->tokenFor($owner, $org))
            ->assertOk()->assertJsonPath('data.site_type', 'electric');

        // Saving without site_type keeps it.
        $this->putJson("/api/v1/service-categories/{$category->id}", ['name' => 'Lakeside Sites'], $this->tokenFor($owner, $org))
            ->assertOk()->assertJsonPath('data.site_type', 'electric');

        $this->putJson("/api/v1/service-categories/{$category->id}", ['name' => 'Lakeside Sites', 'site_type' => null], $this->tokenFor($owner, $org))
            ->assertOk()->assertJsonPath('data.site_type', null);

        $this->putJson("/api/v1/service-categories/{$category->id}", ['name' => 'Lakeside Sites', 'site_type' => 'boat'], $this->tokenFor($owner, $org))
            ->assertStatus(422);
    }

    public function test_max_rig_length_is_saved_on_every_rental_row_of_the_campsite(): void
    {
        $org = $this->makeOrganization('Pines');
        $owner = $this->makeUser(['owner'], $org);
        $productId = $this->makeProduct($org, ['product_type' => 'SERVICE', 'name' => 'Site 9']);
        $base = EngageProductRental::create(['product_id' => $productId, 'name' => 'Regular', 'ghl_id' => 'g9', 'service_id' => 'g9', 'is_active' => true]);
        $variant = EngageProductRental::create(['product_id' => $productId, 'name' => 'Premium', 'ghl_id' => 'g9b', 'service_id' => 'g9', 'is_active' => true]);
        EngageProduct::whereKey($productId)->update(['product_rental_id' => $base->id]);

        $this->putJson("/api/v1/products/{$productId}", ['max_rig_length_ft' => 35], $this->tokenFor($owner, $org))
            ->assertOk()->assertJsonPath('data.max_rig_length_ft', 35);

        $this->assertSame(35, $base->fresh()->max_rig_length_ft);
        $this->assertSame(35, $variant->fresh()->max_rig_length_ft);

        // Empty = fits any rig.
        $this->putJson("/api/v1/products/{$productId}", ['max_rig_length_ft' => null], $this->tokenFor($owner, $org))->assertOk();
        $this->assertNull($base->fresh()->max_rig_length_ft);

        $this->putJson("/api/v1/products/{$productId}", ['max_rig_length_ft' => 0], $this->tokenFor($owner, $org))->assertStatus(422);
    }
}
