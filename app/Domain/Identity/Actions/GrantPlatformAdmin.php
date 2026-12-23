<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Exceptions\AdminGrantRefused;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Makes an existing account a platform admin (contracts/admin.md).
 */
class GrantPlatformAdmin
{
    /**
     * Checks the locked row again, so a change of address at the same moment cannot end up as an
     * admin with an unconfirmed one.
     *
     * @throws AdminGrantRefused
     */
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            $this->ensureEligible($locked);
            $locked->forceFill(['is_platform_admin' => true])->save();
        });
    }

    /**
     * @throws AdminGrantRefused
     */
    public function ensureEligible(User $user): void
    {
        if ($user->is_demo) {
            throw new AdminGrantRefused('A demo account or a seeded person cannot become an admin.');
        }

        if ($user->email_verified_at === null) {
            throw new AdminGrantRefused('This account has not confirmed its email address, and anyone can register any address.');
        }
    }
}
