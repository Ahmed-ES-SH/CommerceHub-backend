<?php

namespace App\Domain\Inventory\Exceptions;

use App\Domain\Catalog\Models\ProductVariant;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Database\Eloquent\Collection;

/**
 * A stock change no longer fits the stock: `on_hand` moved since the seller looked, or the result
 * would be below what is reserved. Rendered as `409 STOCK_CHANGED` with the current numbers of every
 * requested variant in `details.variants`.
 */
class StockChanged extends ApiException
{
    /**
     * @param  Collection<int, ProductVariant>  $variants  the requested variants as they are now
     */
    public function __construct(Collection $variants)
    {
        parent::__construct(ErrorCode::StockChanged, 'The stock changed since you looked.', [
            'variants' => $variants->map(fn (ProductVariant $variant): array => [
                'variant_id' => $variant->id,
                'on_hand' => $variant->on_hand,
                'reserved' => $variant->reserved,
                'available' => $variant->available(),
            ])->all(),
        ]);
    }
}
