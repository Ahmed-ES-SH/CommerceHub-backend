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
    /** @return array{data: array{featured: array<int, array<string, mixed>>, stores: array<int, array<string, mixed>>}} */
    public function __invoke(Request $request): array
    {
        $featured = Product::query()->publiclyListed()->withCardRelations()
            ->where('featured_status', FeaturedStatus::Approved)->whereNotNull('featured_at')
            ->orderByDesc('featured_at')->limit(12)->get();
        $stores = Store::query()->sellable()->orderByDesc('id')->limit(12)->get();

        return [
            'data' => [
                'featured' => ProductCardResource::collection($featured)->resolve($request),
                'stores' => StoreCardResource::collection($stores)->resolve($request),
            ],
        ];
    }
}
