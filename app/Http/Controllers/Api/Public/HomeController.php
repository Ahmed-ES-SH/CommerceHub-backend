<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductCardResource;
use App\Http\Resources\StoreCardResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

#[Group('Public', weight: 1)]
class HomeController extends Controller
{
    /** @return array{data: array{featured: array<int, array<string, mixed>>, stores: array<int, array<string, mixed>>, windows: object, street_open: ?string}} */
    public function __invoke(Request $request): array
    {
        $featured = Product::query()->publiclyListed()->withCardRelations()
            ->where('featured_status', FeaturedStatus::Approved)->whereNotNull('featured_at')
            ->orderByDesc('featured_at')->limit(12)->get();
        $stores = Store::query()->sellable()
            ->withPublicProductCount()
            ->orderByDesc('id')->limit(12)->get();

        $windows = $stores->mapWithKeys(fn (Store $store): array => [
            $store->slug => $this->windowProducts($store, $request),
        ])->all();

        return [
            'data' => [
                'featured' => ProductCardResource::collection($featured)->resolve($request),
                'stores' => StoreCardResource::collection($stores)->resolve($request),
                'windows' => (object) $windows,
                'street_open' => $stores->first()?->slug,
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function windowProducts(Store $store, Request $request): array
    {
        $products = Product::query()->publiclyListed()
            ->where('store_id', $store->id)
            ->withCardRelations()
            ->orderByRaw('CASE WHEN featured_status = ? AND featured_at IS NOT NULL THEN 0 ELSE 1 END', [FeaturedStatus::Approved->value])
            ->orderByRaw('CASE WHEN featured_status = ? AND featured_at IS NOT NULL THEN featured_at END DESC NULLS LAST', [FeaturedStatus::Approved->value])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(3)
            ->get();

        return ProductCardResource::collection($products)->resolve($request);
    }
}
