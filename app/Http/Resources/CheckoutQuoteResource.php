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

        return [
            'store' => [
                'id' => $store->id,
                'slug' => $store->slug,
                'name' => $store->name,
                'can_sell' => $store->canSell(),
                'is_demo' => $store->is_demo,
            ],
            'items' => CartLineResource::collection($this->resource->cart->lines),
            'totals' => $this->resource->totals->amounts(),
            'coupon' => $this->coupon(),
        ];
    }

    /**
     * Null without a code. A code that isn't valid tells nothing but the reason.
     *
     * @return array<string, mixed>|null
     */
    private function coupon(): ?array
    {
        $check = $this->resource->couponCheck;

        if ($check === null) {
            return null;
        }

        $answer = ['code' => $check->code, 'applied' => $check->refusal === null, 'reason' => $check->refusal?->value];

        if ($check->coupon === null) {
            return $answer;
        }

        return [
            ...$answer,
            'type' => $check->coupon->type->value,
            'percent_bps' => $check->coupon->percent_bps,
            'amount_cents' => $check->coupon->amount_cents,
            'min_subtotal_cents' => $check->coupon->min_subtotal_cents,
            'below_free_shipping_notice' => $this->resource->totals->lostFreeShipping,
        ];
    }
}
