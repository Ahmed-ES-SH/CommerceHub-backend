<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * Adds one variant to a product (US-CAT-01). Its initial stock is written through AdjustStock as
 * an `adjustment` movement, never directly (data-model.md `ProductVariant`).
 */
class AddVariant
{
    public function __construct(private AdjustStock $adjustStock) {}

    /** @param array{sku: string, attributes: array<string, string|int|float>, price_cents: int, compare_at_price_cents?: ?int, on_hand?: int, position?: int} $attributes */
    public function handle(Product $product, Store $store, User $vendor, array $attributes): ProductVariant
    {
        $variant = DB::transaction(function () use ($product, $store, $vendor, $attributes): ProductVariant {
            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));

            return $this->createWithInitialStock($product, $store, $vendor, $attributes);
        });

        return $variant->refresh();
    }

    /**
     * Creates the variant and its initial stock movement. Callers own the transaction: CreateProduct
     * runs it once per variant inside the product's own transaction.
     *
     * @param  array{sku: string, attributes: array<string, string|int|float>, price_cents: int, compare_at_price_cents?: ?int, on_hand?: int, position?: int}  $attributes
     */
    public function createWithInitialStock(Product $product, Store $store, User $vendor, array $attributes): ProductVariant
    {
        $variant = $product->variants()->create([
            'store_id' => $store->id,
            'sku' => $attributes['sku'],
            'attributes' => $attributes['attributes'],
            'options_signature' => OptionsSignature::from($attributes['attributes']),
            'price_cents' => $attributes['price_cents'],
            'compare_at_price_cents' => $attributes['compare_at_price_cents'] ?? null,
            'position' => $attributes['position'] ?? 0,
            'status' => VariantStatus::Active,
        ]);

        $initialStock = $attributes['on_hand'] ?? 0;
        if ($initialStock > 0) {
            $this->adjustStock->handle($variant, $initialStock, 'Initial stock', $vendor);
        }

        return $variant;
    }
}
