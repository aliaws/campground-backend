<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCategoryRequest;
use App\Http\Resources\CategoryResource;
use App\Models\EngageCategory;
use App\Services\GhlProductSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CategoryController extends Controller
{
    public function __construct(
        private GhlProductSyncService $ghlProductSyncService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = EngageCategory::where('engage_organization_location_id', $request->user()->resolveOrganizationLocationId())
            ->withCount([
                'products',
                // The Camp Store hides a category with no active products.
                'products as active_products_count' => fn ($q) => $q->where('status', 'active'),
            ]);

        if ($request->filled('industry_type')) {
            $query->where('industry_type', $request->industry_type);
        }

        $categories = $query->orderBy('sort_order')->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => CategoryResource::collection($categories),
            'message' => 'Categories retrieved.',
        ]);
    }

    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['engage_organization_location_id'] = $request->user()->resolveOrganizationLocationId();

        if (empty($data['slug'])) {
            $data['slug'] = Str::slug($data['name']);
        }

        $category = EngageCategory::create($data);

        return response()->json([
            'success' => true,
            'data' => new CategoryResource($category),
            'message' => 'Category created.',
        ], 201);
    }

    public function show(EngageCategory $category): JsonResponse
    {
        $category->loadCount('products');

        return response()->json([
            'success' => true,
            'data' => new CategoryResource($category),
            'message' => 'Category retrieved.',
        ]);
    }

    public function update(StoreCategoryRequest $request, EngageCategory $category): JsonResponse
    {
        $data = $request->validated();

        if (isset($data['name']) && empty($data['slug'])) {
            $data['slug'] = Str::slug($data['name']);
        }

        $category->update($data);

        return response()->json([
            'success' => true,
            'data' => new CategoryResource($category->fresh()->loadCount('products')),
            'message' => 'Category updated.',
        ]);
    }

    public function destroy(EngageCategory $category): JsonResponse
    {
        $category->products()->detach();
        $category->delete();

        return response()->json(['success' => true, 'message' => 'Category deleted.']);
    }

    public function syncToGhl(EngageCategory $category): JsonResponse
    {
        try {
            $category = $this->ghlProductSyncService->syncCategoryToGhl($category);

            return response()->json([
                'success' => true,
                'data' => new CategoryResource($category),
                'message' => 'Category synced to Lead Connector.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Sync failed: '.$e->getMessage(),
            ], 422);
        }
    }

    public function bulkSync(Request $request): JsonResponse
    {
        $results = $this->ghlProductSyncService->bulkSyncCategories($request->user()->resolveOrganizationLocationId());

        return response()->json([
            'success' => true,
            'data' => $results,
            'message' => "Synced {$results['synced']} categories, {$results['errors']} errors.",
        ]);
    }

    public function pullFromGhl(Request $request): JsonResponse
    {
        $results = $this->ghlProductSyncService->pullCategoriesFromGhl($request->user()->resolveOrganizationLocationId());

        return response()->json([
            'success' => true,
            'data' => $results,
            'message' => "Pulled {$results['pulled']} categories from Lead Connector ({$results['created']} new), {$results['errors']} errors.",
        ]);
    }
}
