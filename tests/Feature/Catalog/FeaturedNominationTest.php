<?php

use App\Domain\Catalog\Actions\ModerateFeaturedProduct;
use App\Domain\Catalog\Actions\NominateProduct;
use App\Domain\Catalog\Actions\UpdateProduct;
use App\Domain\Catalog\Enums\FeaturedDecision;
use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/**
 * @param  array<string, mixed>  $payload
 */
function requestFeaturing(Store $store, Product $product, array $payload = []): TestResponse
{
    actingAsSellerOf($store);

    return test()->postJson("/api/vendor/products/{$product->id}/featured-nomination", $payload);
}

/**
 * @return Factory<Product>
 */
function productToRequest(): Factory
{
    return Product::factory()->for(Store::factory()->sellable())->active();
}

describe('US11 US-FEAT-01 the seller requests featuring', function () {
    it('saves a new request without a reviewer, answers the product and refreshes nothing', function (Closure $arrange) {
        $this->travelTo('2026-12-10 12:00:00');
        $product = $arrange();
        $variant = ProductVariant::factory()->for($product)->create();
        Queue::fake();

        requestFeaturing($product->store, $product)
            ->assertOk()
            ->assertJsonPath('data.featured_status', 'nominated')
            ->assertJsonPath('data.variants.0.id', $variant->id)
            ->assertJsonPath('data.images', []);

        expect(featuredColumns($product))->toBe(['status' => 'nominated', 'nominated_at' => '2026-12-10 12:00:00', 'featured_at' => null, 'reviewer' => null]);
        Queue::assertNothingPushed();
    })->with([
        'never requested' => [fn () => productToRequest()->create()],
        'rejected before' => [fn () => productToRequest()->create([
            'featured_status' => FeaturedStatus::Rejected,
            'featured_nominated_at' => now()->subWeek(),
            'featured_reviewed_by' => User::factory()->platformAdmin(),
        ])],
    ]);

    it('returns 409 and changes nothing for a product that cannot be requested', function (Closure $arrange) {
        $product = $arrange();
        $before = featuredColumns($product);

        requestFeaturing($product->store, $product)->assertConflict()->assertJsonPath('code', 'ILLEGAL_TRANSITION');

        expect(featuredColumns($product))->toBe($before);
    })->with([
        'already requested' => [fn () => productToRequest()->nominated()->create(['featured_nominated_at' => now()->subDay()])],
        'already featured' => [fn () => productToRequest()->featured(now()->subDay())->create()],
        'draft product' => [fn () => Product::factory()->for(Store::factory()->sellable())->create()],
        'archived product' => [fn () => Product::factory()->for(Store::factory()->sellable())->archived()->create()],
        'pending store' => [fn () => Product::factory()->for(Store::factory()->pending())->active()->create()],
        'rejected store' => [fn () => Product::factory()->for(Store::factory()->rejected())->active()->create()],
        'sandbox store' => [fn () => Product::factory()->for(Store::factory()->sellable()->sandbox())->active()->create()],
    ]);

    it('returns 403 STORE_NOT_WRITABLE and changes nothing for a suspended store', function () {
        $product = Product::factory()->for(Store::factory()->suspended())->active()->create();

        requestFeaturing($product->store, $product)->assertForbidden()->assertJsonPath('code', 'STORE_NOT_WRITABLE');

        expect(featuredColumns($product)['status'])->toBe('none');
    });

    it('returns 404 and changes nothing for the product of another store', function () {
        $othersProduct = productToRequest()->create();

        requestFeaturing(Store::factory()->sellable()->create(), $othersProduct)
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect(featuredColumns($othersProduct)['status'])->toBe('none');
    });

    it('returns 409 STORE_CHANGED and changes nothing for a store that is no longer the seller\'s', function () {
        $product = productToRequest()->create();

        requestFeaturing($product->store, $product, ['store_id' => $product->store_id + 1])
            ->assertConflict()
            ->assertJsonPath('code', 'STORE_CHANGED');

        expect(featuredColumns($product)['status'])->toBe('none');
    });

    it('refuses with 409 what changed after the product was read', function (Closure $changeMeanwhile) {
        $product = productToRequest()->create();
        $asTheSellerReadIt = Product::query()->findOrFail($product->id);
        $changeMeanwhile($product);
        $before = featuredColumns($product);

        expect(fn () => app(NominateProduct::class)->handle($asTheSellerReadIt))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));

        expect(featuredColumns($product))->toBe($before);
    })->with([
        'the seller archived it' => [fn (Product $product) => app(UpdateProduct::class)->handle($product, $product->store, ['status' => 'archived'])],
        'an admin featured it' => [fn (Product $product) => app(ModerateFeaturedProduct::class)->handle($product, FeaturedDecision::Feature, User::factory()->platformAdmin()->create())],
    ]);
});
