<?php

namespace App\Domain\Stores\Models;

use App\Domain\Catalog\Models\Product;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Enums\StoreStatus;
use App\Support\Casts\JsonObject;
use App\Support\ImageProcessor;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * A vendor's store (data-model.md §Store). `status` is written only by ChangeStoreStatus.
 */
#[UseFactory(StoreFactory::class)]
#[Fillable([
    'owner_id', 'name', 'slug', 'description', 'logo_object_key', 'theme', 'rejection_reason',
    'submitted_at', 'reviewed_at', 'reviewed_by', 'is_demo', 'is_sandbox',
])]
class Store extends Model
{
    /** @use HasFactory<StoreFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'theme' => JsonObject::class,
            'status' => StoreStatus::class,
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'is_demo' => 'boolean',
            'is_sandbox' => 'boolean',
        ];
    }

    /**
     * The single sellability rule (FR-007). sellable() is its query twin; nothing else decides it.
     */
    public function canSell(): bool
    {
        return $this->status === StoreStatus::Active;
    }

    /**
     * Stores listed to shoppers: the canSell() rule as SQL, matching the `stores_sellable_index`
     * predicate, minus sandbox copies, which are never listed.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function sellable(Builder $query): void
    {
        $query->where('status', StoreStatus::Active)
            ->where('is_sandbox', false);
    }

    /**
     * Counts the store's publicly listed products on each store card.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withPublicProductCount(Builder $query): void
    {
        $query->withCount(['products' => fn (Builder $products) => $products->publiclyListed()]);
    }

    /**
     * Adds the publicly listed product count to an already-loaded store.
     */
    public function loadPublicProductCount(): static
    {
        return $this->loadCount(['products' => fn (Builder $products) => $products->publiclyListed()]);
    }

    /**
     * A suspended store may only update fulfillment (FR-008, `EnsureStoreWritable`).
     */
    public function isWritable(): bool
    {
        return $this->status !== StoreStatus::Suspended;
    }

    /**
     * Public URLs of the logo renditions keyed by size (`config('commerce.image.logo_sizes')`), or
     * null without a logo. Reused by the public StoreCard resource.
     *
     * @return array<int, string>|null
     */
    public function logoUrls(): ?array
    {
        if ($this->logo_object_key === null) {
            return null;
        }

        $sizes = config('commerce.image.logo_sizes');
        $paths = ImageProcessor::logoPaths($this->logo_object_key);
        $disk = Storage::disk(config('commerce.image.disk'));
        $urls = [];

        foreach ($sizes as $index => $size) {
            $urls[(string) $size] = $disk->url($paths[$index]);
        }

        return $urls;
    }

    /**
     * Up to two upper-case initials from the first two words of the name, shown when there is no
     * logo (FR-009).
     */
    public function initials(): string
    {
        $words = preg_split('/\s+/u', trim($this->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return collect(array_slice($words, 0, 2))
            ->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))
            ->implode('');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return HasMany<StoreStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(StoreStatusChange::class);
    }

    /**
     * @return HasOne<StorePage, $this>
     */
    public function page(): HasOne
    {
        return $this->hasOne(StorePage::class);
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * @return HasMany<Coupon, $this>
     */
    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<VendorLedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(VendorLedgerEntry::class);
    }

    /**
     * @return HasMany<VendorPayout, $this>
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(VendorPayout::class);
    }
}
