<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The platform admin's two lists of featured products and the queue's total (contracts/admin.md
 * §Featured lists). The queue and its total hold only the requests that can be approved now.
 */
class ListFeaturedProducts
{
    private const int QUEUE_SIZE = 20;

    /**
     * The oldest requests whose product is on sale.
     *
     * @return Collection<int, Product>
     */
    public function nominated(): Collection
    {
        return $this->requestsOnSale()
            ->withAdminFeaturedRelations()
            ->orderBy('featured_nominated_at')
            ->orderBy('id')
            ->limit(self::QUEUE_SIZE)
            ->get();
    }

    public function nominatedTotal(): int
    {
        return $this->requestsOnSale()->count();
    }

    /**
     * Every featured product, those off sale too.
     *
     * @return Collection<int, Product>
     */
    public function featured(): Collection
    {
        return Product::query()->featuredNewestFirst()->withAdminFeaturedRelations()->get();
    }

    /**
     * @return Builder<Product>
     */
    private function requestsOnSale(): Builder
    {
        return Product::query()->publiclyListed()->where('featured_status', FeaturedStatus::Nominated);
    }
}
