<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Database\Seeders\DemoAccountsSeeder;
use Illuminate\Support\Facades\Queue;

/*
 * The three shared accounts shown on the frontend login page (US-DEMO-01 AC1). Their passwords are
 * public, so they may exist only on developer machines until the demo restrictions are built.
 */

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

    it('refuses to run outside local and testing, even with --force', function (string $environment) {
        app()->detectEnvironment(fn () => $environment);

        expect(fn () => $this->artisan('db:seed', ['--class' => DemoAccountsSeeder::class, '--force' => true])->run())
            ->toThrow(RuntimeException::class, 'local and testing');

        expect(User::query()->count())->toBe(0);
    })->with(['production', 'staging']);
});
