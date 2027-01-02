<?php

namespace App\Domain\Catalog\Models;

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Stores\Models\Store;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A store's product (data-model.md §Product). Every product has at least one variant.
 */
#[UseFactory(ProductFactory::class)]
#[Fillable([
    'store_id', 'category_id', 'name', 'slug', 'description', 'status', 'featured_status',
    'featured_nominated_at', 'featured_at', 'featured_reviewed_by', 'archived_at',
])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProductStatus::class,
            'featured_status' => FeaturedStatus::class,
            'featured_nominated_at' => 'datetime',
            'featured_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /**
     * The name when anyone may see it, null while the product is not active.
     */
    public function publicName(): ?string
    {
        return $this->status === ProductStatus::Active ? $this->name : null;
    }

    /**
     * Whether shoppers can see the product now: publiclyListed() asked about this one.
     */
    public function isOnSale(): bool
    {
        return self::query()->publiclyListed()->whereKey($this->getKey())->exists();
    }

    /**
     * Products visible in public listings.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function publiclyListed(Builder $query): void
    {
        $query->where('status', ProductStatus::Active)
            ->whereHas('store', fn (Builder $storeQuery) => $storeQuery->sellable());
    }

    /**
     * Products whose name contains the term, both in the form normalize_search_text() gives, which
     * `products_name_trgm_index` is built on. `%`, `_` and `\` are matched as written. A term with
     * fewer than `$minLength` characters left in that form matches nothing.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function nameContains(Builder $query, string $term, int $minLength = 1): void
    {
        $query->whereRaw('char_length(normalize_search_text(?)) >= ?', [$term, $minLength])
            ->whereRaw("normalize_search_text(products.name) ILIKE '%' || normalize_search_text(?) || '%'", [addcslashes($term, '%_\\')]);
    }

    /**
     * Eager-loads the relations used by public product cards.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withCardRelations(Builder $query): void
    {
        $query->with([
            'store:id,slug,name,description,logo_object_key,theme',
            'variants' => fn (HasMany $variantQuery) => $variantQuery
                ->where('status', VariantStatus::Active)
                ->orderBy('position')
                ->orderBy('id'),
            'images' => fn (HasMany $imageQuery) => $imageQuery
                ->orderBy('sort_order')
                ->orderBy('id'),
        ]);
    }

    /**
     * The featured products, the last featured first: what the home page and the admin's list show,
     * in one order.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function featuredNewestFirst(Builder $query): void
    {
        $query->where('featured_status', FeaturedStatus::Approved)
            ->orderByDesc('featured_at')
            ->orderByDesc('id');
    }

    /**
     * Eager-loads what AdminFeaturedProductResource reads: the card's relations, the category and
     * the whole store, whose status the card's columns leave out.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withAdminFeaturedRelations(Builder $query): void
    {
        $query->withCardRelations()->with(['category', 'store']);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('position');
    }

    /**
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }
}
