<?php

namespace App\Http\Resources;

use App\Domain\Orders\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * A line of an order: what was bought, as copied at checkout, with the product's current address
 * and photo.
 *
 * @mixin OrderItem
 */
class OrderItemResource extends JsonResource
{
    /**
     * @return array{product_id: int, variant_id: int, product_name: string, product_slug: string, variant_label: string, sku: string, unit_price_cents: int, quantity: int, line_total_cents: int, image: array{urls: object, alt_text: ?string}|null}
     */
    public function toArray(Request $request): array
    {
        $product = $this->variant->product;

        return [
            'product_id' => $product->id,
            'variant_id' => $this->variant_id,
            'product_name' => $this->product_name,
            'product_slug' => $product->slug,
            'variant_label' => $this->variant_label,
            'sku' => $this->sku,
            'unit_price_cents' => $this->unit_price_cents,
            'quantity' => $this->quantity,
            'line_total_cents' => $this->line_total_cents,
            'image' => self::photo($this->resource, $request),
        ];
    }

    /**
     * The first of the product's current photos, or null without one. Load the line with
     * `Order::itemRelations()`, which sorts the photos.
     *
     * @return array{urls: object, alt_text: ?string}|null
     */
    public static function photo(OrderItem $item, Request $request): ?array
    {
        $image = $item->variant->product->images->first();

        return $image === null ? null : Arr::only(ProductImageResource::make($image)->resolve($request), ['urls', 'alt_text']);
    }
}
