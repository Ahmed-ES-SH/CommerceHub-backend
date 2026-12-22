<?php

namespace App\Http\Resources;

use App\Domain\Cart\Data\CartAdjustment;
use App\Domain\Cart\Data\CartGroups;
use App\Domain\Cart\Data\CartStoreGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cart grouped by store (contracts/public.md §Cart preview).
 *
 * @mixin CartGroups
 */
class CartGroupsResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'stores' => array_map(fn (CartStoreGroup $group): array => [
                'store' => [
                    'id' => $group->store->id,
                    'slug' => $group->store->slug,
                    'name' => $group->store->name,
                    'can_sell' => $group->store->canSell(),
                    'theme' => (object) $group->store->theme,
                ],
                'items' => CartLineResource::collection($group->lines),
                'subtotal_cents' => $group->allowedSubtotalCents(),
            ], $this->resource->stores),
            'adjustments' => array_map(fn (CartAdjustment $adjustment): array => [
                'variant_id' => $adjustment->variantId,
                'product_name' => $adjustment->productName,
                'type' => $adjustment->type->value,
                'from' => $adjustment->fromQuantity,
                'to' => $adjustment->toQuantity,
            ], $this->resource->adjustments),
            'item_count' => $this->resource->itemCount(),
        ];
    }
}
