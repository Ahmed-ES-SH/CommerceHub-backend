<?php

namespace App\Domain\Cart\Data;

use App\Domain\Stores\Models\Store;

/**
 * The cart lines of one store, which are checked out together.
 */
final readonly class CartStoreGroup
{
    /**
     * @param  non-empty-list<CartLine>  $lines
     */
    public function __construct(
        public Store $store,
        public array $lines,
    ) {}

    public function subtotalCents(): int
    {
        return array_sum(array_map(static fn (CartLine $line): int => $line->totalCents(), $this->lines));
    }

    public function itemCount(): int
    {
        return array_sum(array_map(static fn (CartLine $line): int => $line->quantity, $this->lines));
    }

    /**
     * @return array<int, int> variant id => quantity
     */
    public function quantities(): array
    {
        $quantities = [];

        foreach ($this->lines as $line) {
            $quantities[$line->variant->id] = $line->quantity;
        }

        return $quantities;
    }
}
