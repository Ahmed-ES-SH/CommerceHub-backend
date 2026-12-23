<?php

namespace App\Console\Commands;

use App\Domain\Identity\Actions\GrantPlatformAdmin;
use App\Domain\Identity\Exceptions\AdminGrantRefused;
use App\Domain\Identity\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The way to make a real admin, also in production (contracts/admin.md).
 */
class GrantAdmin extends Command
{
    protected $signature = 'admin:grant {email : The email of an existing account}';

    protected $description = 'Make an existing account a platform admin';

    public function handle(GrantPlatformAdmin $grantPlatformAdmin): int
    {
        $email = Str::lower(trim($this->argument('email')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error('No account uses this email.');

            return self::FAILURE;
        }

        try {
            return $this->grant($user, $grantPlatformAdmin);
        } catch (AdminGrantRefused $refusal) {
            $this->error($refusal->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * @throws AdminGrantRefused
     */
    private function grant(User $user, GrantPlatformAdmin $grantPlatformAdmin): int
    {
        $grantPlatformAdmin->ensureEligible($user);

        if ($user->isPlatformAdmin()) {
            $this->info("{$user->email} is already a platform admin.");

            return self::SUCCESS;
        }

        $this->table(['ID', 'Name', 'Email'], [[$user->id, $user->name, $user->email]]);

        if (! $this->confirm('Make this account a platform admin?')) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        $grantPlatformAdmin->handle($user);
        $this->info("{$user->email} is now a platform admin.");

        return self::SUCCESS;
    }
}
