<?php

use App\Domain\Catalog\Actions\ModerateFeaturedProduct;
use App\Domain\Catalog\Actions\UpdateProduct;
use App\Domain\Catalog\Enums\FeaturedDecision;
use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/**
 * A product with the featured status, requested three days ago and featured two days ago where the
 * status says so. Without a factory it is on sale.
 *
 * @param  Factory<Product>|null  $factory
 */
function productToModerate(FeaturedStatus $status, ?Factory $factory = null): Product
{
    $factory ??= Product::factory()->for(Store::factory()->sellable())->active();
    $requested = ['featured_nominated_at' => now()->subDays(3)];

    return match ($status) {
        FeaturedStatus::None => $factory->create(),
        FeaturedStatus::Nominated => $factory->nominated()->create($requested),
        FeaturedStatus::Approved => $factory->featured(now()->subDays(2))->create($requested),
        FeaturedStatus::Rejected => $factory->create(['featured_status' => $status, ...$requested]),
    };
}

function decideFeatured(Product $product, string $decision, ?User $admin = null): TestResponse
{
    return test()->actingAs($admin ?? User::factory()->platformAdmin()->create())
        ->postJson("/api/admin/products/{$product->id}/featured", ['decision' => $decision]);
}

describe('US11 US-FEAT-01 the admin decides about a featured product', function () {
    it('saves the status, the dates and the admin, and refreshes the home page only when it changed', function (
        string $decision,
        FeaturedStatus $from,
        string $to,
        ?string $nominatedAt,
        ?string $featuredAt,
        array $refreshed,
    ) {
        $this->travelTo('2026-12-10 12:00:00');
        $product = productToModerate($from);
        $admin = User::factory()->platformAdmin()->create();
        Queue::fake();

        decideFeatured($product, $decision, $admin)
            ->assertOk()
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.featured_status', $to);

        expect(featuredColumns($product))->toBe(['status' => $to, 'nominated_at' => $nominatedAt, 'featured_at' => $featuredAt, 'reviewer' => $admin->id])
            ->and(Queue::pushed(RevalidateStorefront::class)->pluck('target')->all())->toBe($refreshed);
    })->with([
        'approve a request' => ['approve', FeaturedStatus::Nominated, 'approved', '2026-12-07 12:00:00', '2026-12-10 12:00:00', ['platform-home']],
        'reject a request' => ['reject', FeaturedStatus::Nominated, 'rejected', '2026-12-07 12:00:00', null, []],
        'feature a product never requested' => ['feature', FeaturedStatus::None, 'approved', null, '2026-12-10 12:00:00', ['platform-home']],
        'feature a requested product' => ['feature', FeaturedStatus::Nominated, 'approved', '2026-12-07 12:00:00', '2026-12-10 12:00:00', ['platform-home']],
        'feature a rejected product' => ['feature', FeaturedStatus::Rejected, 'approved', '2026-12-07 12:00:00', '2026-12-10 12:00:00', ['platform-home']],
        'remove a featured product' => ['unfeature', FeaturedStatus::Approved, 'none', '2026-12-07 12:00:00', null, ['platform-home']],
    ]);

    it('returns 409 and changes nothing for a decision the featured status does not allow', function (string $decision, FeaturedStatus $from) {
        $product = productToModerate($from);
        $before = featuredColumns($product);
        Queue::fake();

        decideFeatured($product, $decision)->assertConflict()->assertJsonPath('code', 'ILLEGAL_TRANSITION');

        expect(featuredColumns($product))->toBe($before);
        Queue::assertNothingPushed();
    })->with([
        'approve without a request' => ['approve', FeaturedStatus::None],
        'approve a featured product' => ['approve', FeaturedStatus::Approved],
        'approve a rejected product' => ['approve', FeaturedStatus::Rejected],
        'reject without a request' => ['reject', FeaturedStatus::None],
        'reject a featured product' => ['reject', FeaturedStatus::Approved],
        'reject a rejected product' => ['reject', FeaturedStatus::Rejected],
        'feature a featured product' => ['feature', FeaturedStatus::Approved],
        'remove a product never featured' => ['unfeature', FeaturedStatus::None],
        'remove a requested product' => ['unfeature', FeaturedStatus::Nominated],
        'remove a rejected product' => ['unfeature', FeaturedStatus::Rejected],
    ]);

    it('returns 409 and changes nothing when the product to put on the home page is not on sale', function (string $decision, FeaturedStatus $from, Closure $offSale) {
        $product = productToModerate($from, $offSale());
        $before = featuredColumns($product);
        Queue::fake();

        decideFeatured($product, $decision)->assertConflict()->assertJsonPath('code', 'ILLEGAL_TRANSITION');

        expect(featuredColumns($product))->toBe($before);
        Queue::assertNothingPushed();
    })->with([
        'approve a draft' => ['approve', FeaturedStatus::Nominated, fn () => Product::factory()->for(Store::factory()->sellable())],
        'approve in a suspended store' => ['approve', FeaturedStatus::Nominated, fn () => Product::factory()->for(Store::factory()->suspended())->active()],
        'feature an archived product' => ['feature', FeaturedStatus::None, fn () => Product::factory()->for(Store::factory()->sellable())->archived()],
        'feature in a sandbox store' => ['feature', FeaturedStatus::None, fn () => Product::factory()->for(Store::factory()->sellable()->sandbox())->active()],
    ]);

    it('rejects and removes a product that is off sale', function (string $decision, FeaturedStatus $from, Closure $offSale, string $to) {
        $product = productToModerate($from, $offSale());

        decideFeatured($product, $decision)->assertOk()->assertJsonPath('data.featured_status', $to);

        expect(featuredColumns($product)['status'])->toBe($to);
    })->with([
        'reject an archived product' => ['reject', FeaturedStatus::Nominated, fn () => Product::factory()->for(Store::factory()->sellable())->archived(), 'rejected'],
        'remove in a suspended store' => ['unfeature', FeaturedStatus::Approved, fn () => Product::factory()->for(Store::factory()->suspended())->active(), 'none'],
    ]);

    it('returns 422 and changes nothing without a known decision', function (array $payload) {
        $product = productToModerate(FeaturedStatus::Nominated);

        $this->actingAs(User::factory()->platformAdmin()->create())
            ->postJson("/api/admin/products/{$product->id}/featured", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('decision');

        expect(featuredColumns($product)['status'])->toBe('nominated');
    })->with([
        'no decision' => [[]],
        'another word' => [['decision' => 'promote']],
    ]);

    it('refuses with 409 what changed after the product was read', function (Closure $changeMeanwhile) {
        $product = productToModerate(FeaturedStatus::Nominated);
        $asTheAdminReadIt = Product::query()->findOrFail($product->id);
        $admin = User::factory()->platformAdmin()->create();
        $changeMeanwhile($product);
        $before = featuredColumns($product);

        expect(fn () => app(ModerateFeaturedProduct::class)->handle($asTheAdminReadIt, FeaturedDecision::Approve, $admin))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));

        expect(featuredColumns($product))->toBe($before);
        $this->getJson('/api/home')->assertOk()->assertJsonPath('data.featured', []);
    })->with([
        'the seller archived it' => [fn (Product $product) => app(UpdateProduct::class)->handle($product, $product->store, ['status' => 'archived'])],
        'another admin rejected it' => [fn (Product $product) => app(ModerateFeaturedProduct::class)->handle($product, FeaturedDecision::Reject, User::factory()->platformAdmin()->create())],
    ]);

    it('throws the missing-model error, which answers 404, for a product deleted after it was read', function () {
        $product = productToModerate(FeaturedStatus::Nominated);
        $admin = User::factory()->platformAdmin()->create();
        Product::query()->whereKey($product->id)->delete();

        expect(fn () => app(ModerateFeaturedProduct::class)->handle($product, FeaturedDecision::Approve, $admin))
            ->toThrow(ModelNotFoundException::class);
    });
});
