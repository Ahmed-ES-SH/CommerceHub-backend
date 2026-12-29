<?php

namespace Database\Seeders;

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Actions\CreateStore;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The three demo accounts shown with their passwords on the frontend login page (US-DEMO-01 AC1);
 * the values match the frontend's demoAccounts.ts. The demo store also gets sample subscribers and a
 * Newsletter section (SampleNewsletter). Running it again restores the accounts' own fields, brings
 * back the sample subscribers and reactivates a suspended demo store. It undoes nothing else: it fails
 * on a rejected demo store or when another store took the `demo-store` slug, and keeps a store the
 * demo customer opened, a store page someone changed and the other subscribers.
 *
 * It refuses to run outside local and testing: the passwords are public, and not every demo limit is
 * built. The demo admin can only read, but RestrictDemoAccount (T162) and the nightly reset are still
 * to come.
 */
class DemoAccountsSeeder extends Seeder
{
    public function run(CreateStore $createStore, ChangeStoreStatus $changeStoreStatus, SampleNewsletter $sampleNewsletter): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoAccountsSeeder runs only in local and testing: its passwords are public.');
        }

        $this->seedAccount(DemoRole::Customer, 'Demo Customer', 'customer@commercehub.test', 'demo-customer-1');
        $this->seedAccount(DemoRole::Admin, 'Demo Admin', 'admin@commercehub.test', 'demo-admin-1');
        $vendor = $this->seedAccount(DemoRole::Vendor, 'Demo Vendor', 'vendor@commercehub.test', 'demo-vendor-1');

        $sampleNewsletter->seed($this->seedActiveStore($vendor, $createStore, $changeStoreStatus));
    }

    private function seedAccount(DemoRole $role, string $name, string $email, string $password): User
    {
        $user = User::query()->firstOrNew(['email' => $email]);

        $user->forceFill([
            'name' => $name,
            'password' => $password,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'is_platform_admin' => $role === DemoRole::Admin,
            'is_demo' => true,
            'demo_role' => $role,
        ])->save();

        return $user;
    }

    private function seedActiveStore(User $vendor, CreateStore $createStore, ChangeStoreStatus $changeStoreStatus): Store
    {
        $store = $vendor->store ?? $createStore->handle($vendor, 'Demo Store', 'demo-store', 'A store for trying out CommerceHub.');
        $store->update(['is_demo' => true]);

        if ($store->status !== StoreStatus::Active) {
            $changeStoreStatus->handle($store, StoreStatus::Active, StoreActorType::System);
        }

        return $store;
    }
}
