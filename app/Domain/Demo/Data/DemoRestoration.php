<?php

namespace App\Domain\Demo\Data;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What the parts of one restore build on.
 */
final readonly class DemoRestoration
{
    /**
     * @param  Collection<string, User>  $people  the logins and buyers, by their key in the data file
     * @param  Collection<string, int>  $categoryIds  by slug
     * @param  CarbonImmutable  $now  the moment every sample date counts from
     */
    public function __construct(
        public Store $store,
        public Collection $people,
        public Collection $categoryIds,
        public CarbonImmutable $now,
    ) {}

    /**
     * The day after the store opened, when its products, coupons and page were put up.
     */
    public function stockedAt(): CarbonImmutable
    {
        return $this->store->created_at->toImmutable()->addDay();
    }
}
