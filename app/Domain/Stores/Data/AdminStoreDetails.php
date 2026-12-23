<?php

namespace App\Domain\Stores\Data;

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Ledger\Data\BalanceSummary;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Collection;

/**
 * One store as the platform admin reviews it.
 */
final readonly class AdminStoreDetails
{
    /**
     * @param  Store  $store  loaded by LoadAdminStoreDetails, with its owner, history and counts
     * @param  Collection<int, ProductImage>  $windowPhotos
     */
    public function __construct(
        public Store $store,
        public BalanceSummary $balance,
        public Collection $windowPhotos,
    ) {}
}
