<?php

use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\StorePages\Support\DefaultPage;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Database\Seeders\DemoAccountsSeeder;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/*
 * The three shared accounts shown on the frontend login page (US-DEMO-01 AC1). Their passwords are
 * public, so they may exist only on developer machines until the demo restrictions are built.
 */

function demoVendor(): User
{
    return User::query()->where('email', 'vendor@commercehub.test')->sole();
}

describe('US-DEMO-01 demo accounts', function () {
    it('lets each account log in with the credentials on the login page', function (string $role, string $password, bool $isAdmin, ?string $storeStatus) {
        Queue::fake([RevalidateStorefront::class]);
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
        Queue::fake([RevalidateStorefront::class]);
        $this->seed(DemoAccountsSeeder::class);
        User::query()->where('email', 'customer@commercehub.test')->sole()->update(['password' => 'changed-password']);

        $this->seed(DemoAccountsSeeder::class);

        expect(User::query()->count())->toBe(3)
            ->and(Store::query()->sole()->is_demo)->toBeTrue();
        $this->postJson('/api/auth/login', ['email' => 'customer@commercehub.test', 'password' => 'demo-customer-1'])->assertOk();
    });

    it('reactivates a suspended demo store', function () {
        Queue::fake([RevalidateStorefront::class]);
        $this->seed(DemoAccountsSeeder::class);
        $store = Store::query()->sole();
        app(ChangeStoreStatus::class)->handle($store, StoreStatus::Suspended, StoreActorType::System, reason: 'Policy review');

        $this->seed(DemoAccountsSeeder::class);

        expect($store->refresh()->status)->toBe(StoreStatus::Active);
    });

    it('gives the demo store sample subscribers and a Newsletter section', function () {
        Queue::fake([RevalidateStorefront::class]);

        $this->seed(DemoAccountsSeeder::class);

        Sanctum::actingAs(demoVendor());
        $list = $this->getJson('/api/vendor/newsletter-subscribers?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.total_all', 12)
            ->assertJsonPath('meta.hides_people', false);
        expect($list->json('data.*.email'))->each->toEndWith('@example.com')
            ->and(array_unique($list->json('data.*.subscribed_at')))->toHaveCount(12);
        $this->getJson('/api/stores/demo-store')
            ->assertOk()
            ->assertJsonPath('data.page.sections.*.type', ['hero', 'product_grid', 'newsletter_cta']);
    });

    it('brings the sample subscribers back without doubles and keeps the others', function () {
        Queue::fake([RevalidateStorefront::class]);
        $this->seed(DemoAccountsSeeder::class);
        $store = Store::query()->sole();
        $sample = $store->newsletterSubscribers()->firstOrFail();
        $sample->update(['unsubscribed_at' => now()]);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'visitor@example.com']);

        $this->seed(DemoAccountsSeeder::class);

        expect($store->newsletterSubscribers()->active()->count())->toBe(13)
            ->and($store->newsletterSubscribers()->count())->toBe(13)
            ->and($store->page->published_sections)->toHaveCount(3);
    });

    it('leaves a store page that someone changed', function (string $changed) {
        Queue::fake([RevalidateStorefront::class]);
        $this->seed(DemoAccountsSeeder::class);
        $store = Store::query()->sole();
        $default = DefaultPage::sections($store->name, $store->description);
        $store->page->update([
            'draft_sections' => $default,
            'published_sections' => $default,
            $changed => [pageSection('banner', ['text' => 'Closed on Friday'])],
        ]);
        $page = $store->page->fresh();

        $this->seed(DemoAccountsSeeder::class);

        expect($page->fresh()->only(['draft_sections', 'published_sections', 'draft_version']))
            ->toEqual($page->only(['draft_sections', 'published_sections', 'draft_version']));
    })->with(['only the draft' => ['draft_sections'], 'only the published page' => ['published_sections']]);

    it('refuses to run outside local and testing, even with --force', function (string $environment) {
        app()->detectEnvironment(fn () => $environment);

        expect(fn () => $this->artisan('db:seed', ['--class' => DemoAccountsSeeder::class, '--force' => true])->run())
            ->toThrow(RuntimeException::class, 'local and testing');

        expect(User::query()->count())->toBe(0);
    })->with(['production', 'staging']);
});
