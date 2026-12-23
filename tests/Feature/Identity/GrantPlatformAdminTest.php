<?php

use App\Domain\Identity\Actions\GrantPlatformAdmin;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Exceptions\AdminGrantRefused;
use App\Domain\Identity\Models\User;

describe('admin:grant', function () {
    it('makes the account an admin after showing it and asking', function () {
        $user = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);

        $this->artisan('admin:grant', ['email' => ' Omar@Example.com '])
            ->expectsTable(['ID', 'Name', 'Email'], [[$user->id, 'Omar Khaled', 'omar@example.com']])
            ->expectsConfirmation('Make this account a platform admin?', 'yes')
            ->assertSuccessful();

        expect($user->fresh()->is_platform_admin)->toBeTrue();
    });

    it('saves nothing when the question is declined', function () {
        $user = User::factory()->create();

        $this->artisan('admin:grant', ['email' => $user->email])
            ->expectsConfirmation('Make this account a platform admin?', 'no')
            ->expectsOutputToContain('Nothing was changed.')
            ->assertFailed();

        expect($user->fresh()->is_platform_admin)->toBeFalse();
    });

    it('saves nothing without interaction', function () {
        $user = User::factory()->create();

        $exitCode = $this->withoutMockingConsoleOutput()
            ->artisan('admin:grant', ['email' => $user->email, '--no-interaction' => true]);

        expect($exitCode)->toBe(1)
            ->and($user->fresh()->is_platform_admin)->toBeFalse();
    });

    it('refuses an email no account uses', function () {
        $this->artisan('admin:grant', ['email' => 'nobody@example.com'])
            ->expectsOutputToContain('No account uses this email.')
            ->assertFailed();
    });

    it('refuses a demo account without asking', function (?DemoRole $role, bool $isAdmin) {
        $user = User::factory()->demo($role)->create(['is_platform_admin' => $isAdmin]);

        $this->artisan('admin:grant', ['email' => $user->email])
            ->expectsOutputToContain('A demo account or a seeded person cannot become an admin.')
            ->assertFailed();

        expect($user->fresh()->is_platform_admin)->toBe($isAdmin);
    })->with([
        'seeded person' => [null, false],
        'demo admin, which already is one' => [DemoRole::Admin, true],
    ]);

    it('refuses an unconfirmed email without asking', function () {
        $user = User::factory()->unverified()->create();

        $this->artisan('admin:grant', ['email' => $user->email])
            ->expectsOutputToContain('has not confirmed its email address')
            ->assertFailed();

        expect($user->fresh()->is_platform_admin)->toBeFalse();
    });

    it('says an account is already an admin, without asking', function () {
        $admin = User::factory()->platformAdmin()->create(['email' => 'admin@example.com']);

        $this->artisan('admin:grant', ['email' => $admin->email])
            ->expectsOutputToContain('admin@example.com is already a platform admin.')
            ->assertSuccessful();
    });

    it('checks the account again when saving, so a change made while the question waited counts', function () {
        $user = User::factory()->create();
        User::query()->whereKey($user->id)->update(['email_verified_at' => null]);

        expect(fn () => app(GrantPlatformAdmin::class)->handle($user))->toThrow(AdminGrantRefused::class);
        expect($user->fresh()->is_platform_admin)->toBeFalse();
    });
});
