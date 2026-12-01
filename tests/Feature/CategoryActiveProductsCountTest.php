<?php

namespace Tests\Feature;

use App\Models\EngageCategory;
use App\Models\EngageProduct;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\BuildsBillingFixtures;
use Tests\TestCase;

class CategoryActiveProductsCountTest extends TestCase
{
    use BuildsBillingFixtures;
    use DatabaseTransactions;

    public function test_category_list_counts_active_products_separately(): void
    {
        $org = $this->makeOrganization('Pines');
        $staff = $this->makeUser(['staff'], $org);

        $category = EngageCategory::create([
            'name' => 'Snacks',
            'slug' => 'snacks',
            'engage_organization_location_id' => $org->id,
            'is_active' => true,
            'industry_type' => 'pos',
            'sort_order' => 0,
        ]);

        foreach (['active', 'draft', 'archived'] as $status) {
            EngageProduct::factory()
                ->create(['engage_organization_location_id' => $org->id, 'status' => $status])
                ->categories()->attach($category->id);
        }

        $row = collect(
            $this->getJson('/api/v1/categories', $this->tokenFor($staff, $org))->assertOk()->json('data')
        )->firstWhere('id', $category->id);

        $this->assertSame(3, $row['products_count']);
        $this->assertSame(1, $row['active_products_count']);
    }
}
