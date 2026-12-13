<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Stores\Models\Store;
use App\Support\Casts\JsonObject;
use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sellable variant (data-model.md §ProductVariant). `on_hand` and `reserved` are not fillable:
 * only the Inventory actions write them (research R9).
 */
#[UseFactory(ProductVariantFactory::class)]
#[Fillable([
    'store_id', 'product_id', 'sku', 'attributes', 'options_signature', 'price_cents',
    'compare_at_price_cents', 'status', 'position',
])]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attributes' => JsonObject::class,
            'price_cents' => 'integer',
            'compare_at_price_cents' => 'integer',
            'on_hand' => 'integer',
            'reserved' => 'integer',
            'status' => VariantStatus::class,
            'position' => 'integer',
        ];
    }

    /**
     * Units that can still be reserved.
     */
    public function available(): int
    {
        return $this->on_hand - $this->reserved;
    }

    /**
     * Whether shoppers can see the variant: it and its product are both active. Needs `product`
     * loaded; whether the store can sell is Store::canSell().
     */
    public function isListed(): bool
    {
        return $this->status === VariantStatus::Active && $this->product->status === ProductStatus::Active;
    }

    /**
     * The option values in the order of their names, e.g. "Red / M" for color and size; empty for
     * a simple product. PostgreSQL does not keep the key order of a jsonb object.
     */
    public function label(): string
    {
        $options = $this->getAttribute('attributes');
        ksort($options, SORT_STRING | SORT_FLAG_CASE);

        return implode(' / ', $options);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
