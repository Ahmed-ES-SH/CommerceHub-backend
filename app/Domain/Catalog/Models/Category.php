<?php

namespace App\Domain\Catalog\Models;

use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Refreshes;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A global, two-level category (data-model.md §Category). `level` and `parent_level` are generated
 * by the database and never written.
 */
#[Refreshes(['level', 'parent_level'])]
#[UseFactory(CategoryFactory::class)]
#[Fillable(['parent_id', 'name', 'name_ar', 'slug', 'sort_order', 'is_active'])]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** Products on sale, and whether any product uses the category, whatever its status. */
    #[Scope]
    protected function withUsage(Builder $query): void
    {
        $query->withCount(['products as product_count' => fn (Builder $products) => $products->publiclyListed()])
            ->withExists('products');
    }

    /**
     * The category with this web address and, when it is a root one, its subcategories: what a
     * category filter stands for. Nothing for an unknown address.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inBranch(Builder $query, string $slug): void
    {
        $query->where('slug', $slug)
            ->orWhereIn('parent_id', self::query()->select('id')->where('slug', $slug)->whereNull('parent_id'));
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
