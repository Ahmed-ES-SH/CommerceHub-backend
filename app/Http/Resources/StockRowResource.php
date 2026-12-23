<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One option of a product with its stock (contracts/vendor.md `StockRow`).
 *
 * @mixin ProductVariant
 */
class StockRowResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'variant_id' => $this->id,
            'variant_label' => $this->label(),
            'sku' => $this->sku,
            'on_hand' => $this->on_hand,
            'reserved' => $this->reserved,
            'available' => $this->available(),
        ];
    }
}
