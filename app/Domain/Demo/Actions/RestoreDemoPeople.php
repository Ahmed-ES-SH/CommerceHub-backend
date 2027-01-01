<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Cart\Models\CartItem;
use App\Domain\Cart\Models\CartMerge;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Gives the demo's people their sample accounts back: the three logins with their own name,
 * password, language and rights, and empty carts; and the buyers of the sample orders, who have no
 * password anyone knows. Existing accounts keep their ids.
 */
class RestoreDemoPeople
{
    /**
     * @param  array{logins: array<string, array{name: string, email: string, password: string}>, buyers: array<string, array{name: string, email: string}>}  $people
     * @param  CarbonImmutable  $joinedAt  when an account that is new now joined
     * @return Collection<string, User> by the person's key in the data
     */
    public function handle(array $people, CarbonImmutable $joinedAt): Collection
    {
        $logins = collect($people['logins'])->map(fn (array $person, string $role): User => $this->restore(
            $person,
            DemoRole::from($role),
            ['password' => $person['password']],
            $joinedAt,
        ));

        $buyers = collect($people['buyers'])->map(fn (array $person): User => $this->restore($person, null, [], $joinedAt));

        $this->emptyCarts($logins);

        return $logins->merge($buyers);
    }

    /**
     * @param  array{name: string, email: string}  $person
     * @param  array{password?: string}  $credentials  none for a buyer
     */
    private function restore(array $person, ?DemoRole $role, array $credentials, CarbonImmutable $joinedAt): User
    {
        $user = User::query()->firstOrNew(['email' => $person['email']]);

        if (! $user->exists) {
            $user->forceFill(['password' => Str::random(64), 'created_at' => $joinedAt]);
        }

        $user->forceFill([
            'name' => $person['name'],
            'email_verified_at' => $user->email_verified_at ?? $joinedAt,
            'is_platform_admin' => $role === DemoRole::Admin,
            'is_demo' => true,
            'demo_role' => $role,
            'is_sandbox' => false,
            'locale' => 'en',
            ...$credentials,
        ])->save();

        return $user;
    }

    /**
     * @param  Collection<string, User>  $logins
     */
    private function emptyCarts(Collection $logins): void
    {
        $ids = $logins->pluck('id');

        CartItem::query()->whereIn('user_id', $ids)->delete();
        CartMerge::query()->whereIn('user_id', $ids)->delete();
    }
}
