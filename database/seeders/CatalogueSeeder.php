<?php

namespace Database\Seeders;

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Actions\CreateStore;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Seeds the sample catalogue from data/catalogue/. The frontend finds a demo store's look and a
 * product's icon by their slugs. Every row is looked up by its natural key (store and product slug,
 * variant SKU) and created only when missing, so a second run changes nothing and user data stays.
 * Two exceptions: a sample store owner from an earlier run that is not marked `is_demo` yet, and a
 * sample store's landing page that is still the default one (SampleStorePage).
 */
class CatalogueSeeder extends Seeder
{
    /** @var list<string> */
    private const array STORE_SLUGS = [
        'northwind-knits',
        'salt-lane-tea',
        'copper-kettle',
        'paper-and-pine',
        'byte-bazaar',
        'moss-and-mortar',
        'rusty-spoke',
    ];

    public function __construct(
        private readonly CreateStore $createStore,
        private readonly ChangeStoreStatus $changeStoreStatus,
        private readonly AdjustStock $adjustStock,
        private readonly SampleStorePage $sampleStorePage,
    ) {}

    public function run(): void
    {
        $categoryIds = Category::query()->pluck('id', 'slug');

        foreach (self::STORE_SLUGS as $slug) {
            $data = $this->storeData($slug);
            $store = $this->seedStore($data);
            $this->seedProducts($store, $data['products'], $categoryIds);

            if (isset($data['page'])) {
                $this->sampleStorePage->seed($store, $data, $categoryIds);
            }
        }

        $this->markOwnersAsSeededPeople();
    }

    /**
     * @return array{
     *     slug: string,
     *     name: string,
     *     description: string,
     *     status: string,
     *     rejection_reason?: string,
     *     theme: array<string, mixed>,
     *     products: list<array{
     *         slug: string,
     *         name: string,
     *         description: string,
     *         category: string,
     *         featured?: int,
     *         variants: list<array{
     *             sku: string,
     *             attributes: array<string, string>,
     *             price_cents: int,
     *             compare_at_price_cents: int|null,
     *             on_hand: int
     *         }>
     *     }>,
     *     page?: list<array{type: string, props: array<string, mixed>}>
     * }
     */
    private function storeData(string $slug): array
    {
        return require __DIR__.'/data/catalogue/'.$slug.'.php';
    }

    /**
     * @param  array{
     *     slug: string,
     *     name: string,
     *     description: string,
     *     status: string,
     *     rejection_reason?: string,
     *     theme: array<string, mixed>,
     *     products: list<array<string, mixed>>
     * }  $data
     */
    private function seedStore(array $data): Store
    {
        $store = Store::query()->where('slug', $data['slug'])->first();

        if ($store !== null) {
            return $store;
        }

        return DB::transaction(function () use ($data): Store {
            $owner = $this->seedOwner($data['slug'], $data['name']);
            $store = $this->createStore->handle($owner, $data['name'], $data['slug'], $data['description']);
            $store->update(['theme' => $data['theme']]);
            $this->setStatus($store, StoreStatus::from($data['status']), $data['rejection_reason'] ?? null);

            return $store->refresh();
        });
    }

    private function seedOwner(string $storeSlug, string $storeName): User
    {
        $owner = User::query()->firstOrNew(['email' => $this->ownerEmail($storeSlug)]);

        if ($owner->exists) {
            return $owner;
        }

        $owner->forceFill([
            'name' => $storeName,
            'password' => Str::random(64),
            'email_verified_at' => now(),
        ])->save();

        return $owner;
    }

    private function ownerEmail(string $storeSlug): string
    {
        return $storeSlug.'@seed.commercehub.test';
    }

    /**
     * Sample owners are not real people, so demo viewers may see them (FR-049). One update covers the
     * owners created by this run and by earlier ones.
     */
    private function markOwnersAsSeededPeople(): void
    {
        User::query()
            ->whereIn('email', array_map($this->ownerEmail(...), self::STORE_SLUGS))
            ->where('is_demo', false)
            ->update(['is_demo' => true]);
    }

    private function setStatus(Store $store, StoreStatus $status, ?string $rejectionReason): void
    {
        if ($store->status === $status) {
            return;
        }

        if ($status === StoreStatus::Suspended) {
            $this->changeStoreStatus->handle($store, StoreStatus::Active, StoreActorType::System);
            $this->changeStoreStatus->handle($store, StoreStatus::Suspended, StoreActorType::System, reason: 'Suspended sample store.');

            return;
        }

        if ($status === StoreStatus::Rejected) {
            $this->changeStoreStatus->handle(
                $store,
                StoreStatus::Rejected,
                StoreActorType::System,
                reason: $rejectionReason ?? 'Rejected sample store.',
            );

            return;
        }

        $this->changeStoreStatus->handle($store, $status, StoreActorType::System);
    }

    /**
     * @param  list<array{
     *     slug: string,
     *     name: string,
     *     description: string,
     *     category: string,
     *     featured?: int,
     *     variants: list<array{
     *         sku: string,
     *         attributes: array<string, string>,
     *         price_cents: int,
     *         compare_at_price_cents: int|null,
     *         on_hand: int
     *     }>
     * }>  $products
     * @param  Collection<string, int>  $categoryIds
     */
    private function seedProducts(Store $store, array $products, Collection $categoryIds): void
    {
        foreach ($products as $productData) {
            $this->seedProduct($store, $productData, $categoryIds);
        }
    }

    /**
     * @param  array{
     *     slug: string,
     *     name: string,
     *     description: string,
     *     category: string,
     *     featured?: int,
     *     variants: list<array{
     *         sku: string,
     *         attributes: array<string, string>,
     *         price_cents: int,
     *         compare_at_price_cents: int|null,
     *         on_hand: int
     *     }>
     * }  $productData
     * @param  Collection<string, int>  $categoryIds
     */
    private function seedProduct(Store $store, array $productData, Collection $categoryIds): void
    {
        $categoryId = $this->categoryId($categoryIds, $productData);
        $product = $this->firstOrCreateProduct($store, $productData, $categoryId);

        foreach ($productData['variants'] as $position => $variantData) {
            $this->seedVariant($store, $product, $variantData, $position);
        }
    }

    /**
     * @param  Collection<string, int>  $categoryIds
     * @param  array{slug: string, category: string}  $productData
     */
    private function categoryId(Collection $categoryIds, array $productData): int
    {
        $categoryId = $categoryIds->get($productData['category']);

        if ($categoryId === null) {
            throw new RuntimeException(
                "Category [{$productData['category']}] for product [{$productData['slug']}] does not exist.",
            );
        }

        return $categoryId;
    }

    /**
     * @param  array{
     *     slug: string,
     *     name: string,
     *     description: string,
     *     featured?: int,
     *     variants: list<array<string, mixed>>
     * }  $productData
     */
    private function firstOrCreateProduct(Store $store, array $productData, int $categoryId): Product
    {
        $featured = isset($productData['featured']);

        return Product::query()->firstOrCreate(
            ['store_id' => $store->id, 'slug' => $productData['slug']],
            [
                'category_id' => $categoryId,
                'name' => $productData['name'],
                'description' => $productData['description'],
                'status' => ProductStatus::Active,
                'featured_status' => $featured ? FeaturedStatus::Approved : FeaturedStatus::None,
                'featured_at' => $featured ? now()->subMinutes($productData['featured']) : null,
            ],
        );
    }

    /**
     * @param  array{
     *     sku: string,
     *     attributes: array<string, string>,
     *     price_cents: int,
     *     compare_at_price_cents: int|null,
     *     on_hand: int
     * }  $variantData
     */
    private function seedVariant(Store $store, Product $product, array $variantData, int $position): void
    {
        $variant = ProductVariant::query()->firstOrCreate(
            ['store_id' => $store->id, 'sku' => $variantData['sku']],
            [
                'product_id' => $product->id,
                'attributes' => $variantData['attributes'],
                'options_signature' => OptionsSignature::from($variantData['attributes']),
                'price_cents' => $variantData['price_cents'],
                'compare_at_price_cents' => $variantData['compare_at_price_cents'],
                'status' => VariantStatus::Active,
                'position' => $position,
            ],
        );

        if ($variant->wasRecentlyCreated && $variantData['on_hand'] > 0) {
            $this->adjustStock->handle($variant, $variantData['on_hand'], 'Initial stock', $store->owner);
        }
    }
}
