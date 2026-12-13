<?php

namespace App\Http\Resources;

use App\Domain\Checkout\Data\CheckoutQuote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The price of one store's cart (contracts/customer.md §Checkout and orders).
 *
 * @mixin CheckoutQuote
 */
class CheckoutQuoteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $store = $this->resource->cart->store;
        $totals = $this->resource->totals;

        return [
            'store' => [
                'id' => $store->id,
                'slug' => $store->slug,
                'name' => $store->name,
                'can_sell' => $store->canSell(),
            ],
            'items' => CartLineResource::collection($this->resource->cart->lines),
            'totals' => [
                'subtotal_cents' => $totals->subtotalCents,
                'discount_cents' => 0,
                'shipping_cents' => $totals->shippingCents,
                'tax_cents' => $totals->taxCents,
                'grand_total_cents' => $totals->grandTotalCents,
            ],
        ];
    }
}
