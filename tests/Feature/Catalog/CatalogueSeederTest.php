<?php

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Database\Seeders\CatalogueSeeder;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake([RevalidateStorefront::class]);
});

function seedSampleCatalogue(): void
{
    test()->seed([CategorySeeder::class, CatalogueSeeder::class]);
}

describe('CatalogueSeeder', function () {
    it('creates every sample store with its status, theme and vendor owner', function () {
        seedSampleCatalogue();

        $stores = Store::query()->with('owner')->get()->keyBy('slug');

        expect($stores->keys()->sort()->values()->all())->toBe([
            'byte-bazaar',
            'copper-kettle',
            'moss-and-mortar',
            'northwind-knits',
            'paper-and-pine',
            'rusty-spoke',
            'salt-lane-tea',
        ]);

        foreach ([
            'northwind-knits' => StoreStatus::Active,
            'salt-lane-tea' => StoreStatus::Active,
            'copper-kettle' => StoreStatus::Active,
            'paper-and-pine' => StoreStatus::Active,
            'byte-bazaar' => StoreStatus::Active,
            'moss-and-mortar' => StoreStatus::Active,
            'rusty-spoke' => StoreStatus::Suspended,
        ] as $slug => $status) {
            expect($stores[$slug]->status)->toBe($status)
                ->and($stores[$slug]->owner->email)->toBe("{$slug}@seed.commercehub.test");
        }

        $theme = $stores['copper-kettle']->theme;

        expect($theme['primary_color'])->toBe('#c8461e')
            ->and($theme['on_color'])->toBe('#ffffff')
            ->and($theme['text_color'])->toBe('#b23b0b')
            ->and($theme['tint_color'])->toBe('#fbe1d6')
            ->and($theme['face'])->toBe('big-shoulders')
            ->and($theme['bag']['handle'])->toBe('twist')
            ->and($theme['bag']['width'])->toBe(152)
            ->and($theme['bag']['height'])->toBe(184);
    });

    it('creates products with categories and variants with stock', function () {
        seedSampleCatalogue();

        $product = Product::query()->where('slug', 'merino-hoodie')->with(['category', 'variants'])->sole();

        expect($product->status)->toBe(ProductStatus::Active)
            ->and($product->featured_status->value)->toBe('approved')
            ->and($product->featured_at)->not->toBeNull()
            ->and($product->category->slug)->toBe('knitwear')
            ->and($product->variants)->toHaveCount(12);

        $variant = $product->variants->firstWhere('sku', 'NWK-101-1');

        expect($variant)->not->toBeNull()
            ->and($variant->attributes)->toEqual(['Color' => 'Oat', 'Size' => 'S'])
            ->and($variant->options_signature)->toBe('color:oat|size:s')
            ->and($variant->price_cents)->toBe(6400)
            ->and($variant->compare_at_price_cents)->toBe(7800)
            ->and($variant->position)->toBe(0)
            ->and($variant->on_hand)->toBe(4)
            ->and($variant->reserved)->toBe(0);

        expect(InventoryMovement::query()->where('variant_id', $variant->id)->sole())
            ->type->value->toBe('adjustment')
            ->on_hand_delta->toBe(4)
            ->note->toBe('Initial stock');

        expect(Product::query()->whereDoesntHave('variants')->exists())->toBeFalse()
            ->and(Product::query()->whereDoesntHave('category')->exists())->toBeFalse();
    });

    it('lists an active store products through the public endpoint', function () {
        seedSampleCatalogue();

        $response = $this->getJson('/api/stores/copper-kettle/products')->assertOk();

        expect($response->json('meta.total'))->toBe(14)
            ->and(collect($response->json('data'))->pluck('slug'))->toContain('speckled-stoneware-mug')
            ->and($response->json('data.0.store.theme.primary_color'))->toBe('#c8461e');

        $this->getJson('/api/stores/rusty-spoke/products')
            ->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE');
    });

    it('adds nothing on a second run', function () {
        seedSampleCatalogue();

        $counts = [
            'users' => User::query()->count(),
            'stores' => Store::query()->count(),
            'products' => Product::query()->count(),
            'variants' => ProductVariant::query()->count(),
            'movements' => InventoryMovement::query()->count(),
        ];

        expect($counts)->toBe([
            'users' => 7,
            'stores' => 7,
            'products' => 73,
            'variants' => 106,
            'movements' => 96,
        ]);

        $updatedAt = Product::query()->where('slug', 'merino-hoodie')->value('updated_at');

        $this->seed(CatalogueSeeder::class);

        expect([
            'users' => User::query()->count(),
            'stores' => Store::query()->count(),
            'products' => Product::query()->count(),
            'variants' => ProductVariant::query()->count(),
            'movements' => InventoryMovement::query()->count(),
        ])->toBe($counts)
            ->and(Product::query()->where('slug', 'merino-hoodie')->value('updated_at'))->toEqual($updatedAt);
    });

    it('leaves an existing store and product untouched', function () {
        $this->seed(CategorySeeder::class);

        $owner = User::factory()->create();
        $store = Store::factory()->active()->create([
            'owner_id' => $owner->id,
            'name' => 'Demo Store',
            'slug' => 'demo-store',
            'description' => 'Mine',
            'theme' => ['primary_color' => '#123456'],
        ]);
        $product = Product::factory()->for($store)->active()->create([
            'name' => 'My product',
            'slug' => 'my-product',
            'description' => 'Keep me',
        ]);

        $this->seed(CatalogueSeeder::class);

        expect($store->fresh())
            ->name->toBe('Demo Store')
            ->description->toBe('Mine')
            ->theme->toBe(['primary_color' => '#123456'])
            ->and($product->fresh())
            ->name->toBe('My product')
            ->description->toBe('Keep me')
            ->status->toBe(ProductStatus::Active);

        expect(Store::query()->count())->toBe(8)
            ->and(Product::query()->count())->toBe(74);
    });
});
