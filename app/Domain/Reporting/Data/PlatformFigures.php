<?php

namespace App\Domain\Reporting\Data;

use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Collection;

/**
 * The numbers of the admin's Overview, about all time (contracts/admin.md §Platform stats).
 */
final readonly class PlatformFigures
{
    /**
     * @param  Collection<int, Store>  $topStores  each with `sales_volume_cents` and `commission_cents`
     */
    public function __construct(
        public int $salesVolumeCents,
        public int $commissionCents,
        public int $paidOutCents,
        public int $payoutCount,
        public int $storeBalanceCents,
        public int $ordersTotal,
        public int $activeStores,
        public Collection $topStores,
    ) {}
}
