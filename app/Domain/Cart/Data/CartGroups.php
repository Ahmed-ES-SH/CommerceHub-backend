<?php

namespace App\Domain\Cart\Data;

/**
 * A priced cart grouped by store, with every change the shopper must be told about
 * (contracts/public.md §Cart preview).
 */
final readonly class CartGroups
{
    /**
     * @param  list<CartStoreGroup>  $stores
     * @param  list<CartAdjustment>  $adjustments
     */
    public function __construct(
        public array $stores,
        public array $adjustments,
    ) {}

    /**
     * Units across all stores, as shown on the header cart badge.
     */
    public function itemCount(): int
    {
        return array_sum(array_map(static fn (CartStoreGroup $group): int => $group->itemCount(), $this->stores));
    }

    /**
     * @param  list<CartAdjustment>  $adjustments
     */
    public function withEarlierAdjustments(array $adjustments): self
    {
        return new self($this->stores, [...$adjustments, ...$this->adjustments]);
    }
}
