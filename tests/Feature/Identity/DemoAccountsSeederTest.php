<?php

use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Database\Seeders\DemoAccountsSeeder;

require_once __DIR__.'/../Demo/RestoreDemoHelpers.php';

/*
 * The three shared accounts shown on the frontend login page (US-DEMO-01 AC1). Their passwords are
 * public, so the seeder runs only on developer machines. What it writes besides them is covered by
 * the RestoreDemo tests.
 */

describe('US-DEMO-01 demo accounts', function () {
    beforeEach(fn () => prepareDemo());

    it('lets each account log in with the credentials on the login page', function (string $role, string $password, bool $isAdmin, ?string $storeStatus) {
        $this->seed(DemoAccountsSeeder::class);

        $this->postJson('/api/auth/login', ['email' => "{$role}@commercehub.test", 'password' => $password])
            ->assertOk()
            ->assertJsonPath('data.user.is_demo', true)
            ->assertJsonPath('data.user.demo_role', $role)
            ->assertJsonPath('data.user.is_platform_admin', $isAdmin)
            ->assertJsonPath('data.user.store.status', $storeStatus);
    })->with([
        'customer' => ['customer', 'demo-customer-1', false, null],
        'vendor' => ['vendor', 'demo-vendor-1', false, 'active'],
        'admin' => ['admin', 'demo-admin-1', true, null],
    ]);

    it('creates nothing new on a second run and restores a changed password', function () {
        $this->seed(DemoAccountsSeeder::class);
        User::query()->where('email', 'customer@commercehub.test')->sole()->update(['password' => 'changed-password']);

        $this->seed(DemoAccountsSeeder::class);

        // The three logins and the six buyers of the sample orders.
        expect(User::query()->count())->toBe(9)
            ->and(Store::query()->sole()->is_demo)->toBeTrue();
        $this->postJson('/api/auth/login', ['email' => 'customer@commercehub.test', 'password' => 'demo-customer-1'])->assertOk();
    });

    it('reactivates a suspended demo store', function () {
        $this->seed(DemoAccountsSeeder::class);
        $store = Store::query()->sole();
        suspendStore($store);

        $this->seed(DemoAccountsSeeder::class);

        expect($store->refresh()->status)->toBe(StoreStatus::Active);
    });

    it('gives the demo store sample subscribers and a Newsletter section', function () {
        $this->seed(DemoAccountsSeeder::class);

        actingAsDemo('vendor');
        $list = $this->getJson('/api/vendor/newsletter-subscribers?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.total_all', 12)
            ->assertJsonPath('meta.hides_people', false);
        expect($list->json('data.*.email'))->each->toEndWith('@example.com')
            ->and(array_unique($list->json('data.*.subscribed_at')))->toHaveCount(12);
        $this->getJson('/api/stores/demo-store')
            ->assertOk()
            ->assertJsonPath('data.page.sections.4.type', 'newsletter_cta');
    });

    it('brings the sample subscribers back and drops the others', function () {
        $this->seed(DemoAccountsSeeder::class);
        $store = Store::query()->sole();
        $store->newsletterSubscribers()->firstOrFail()->update(['unsubscribed_at' => now()]);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'visitor@example.com']);

        $this->seed(DemoAccountsSeeder::class);

        expect($store->newsletterSubscribers()->active()->count())->toBe(12)
            ->and($store->newsletterSubscribers()->count())->toBe(12)
            ->and($store->newsletterSubscribers()->where('email', 'visitor@example.com')->exists())->toBeFalse();
    });

    it('puts back a store page that someone changed', function (string $changed) {
        $this->seed(DemoAccountsSeeder::class);
        $store = Store::query()->sole();
        $store->page->update([$changed => [pageSection('banner', ['text' => 'Closed on Friday'])]]);

        $this->seed(DemoAccountsSeeder::class);

        expect(array_column($store->page->fresh()->{$changed}, 'type'))
            ->toBe(['hero', 'featured_products', 'text_image', 'product_grid', 'newsletter_cta']);
    })->with(['only the draft' => ['draft_sections'], 'only the published page' => ['published_sections']]);

    it('refuses to run outside local and testing, even with --force', function (string $environment) {
        app()->detectEnvironment(fn () => $environment);

        expect(fn () => $this->artisan('db:seed', ['--class' => DemoAccountsSeeder::class, '--force' => true])->run())
            ->toThrow(RuntimeException::class, 'local and testing');

        expect(User::query()->count())->toBe(0);
    })->with(['production', 'staging']);
});
