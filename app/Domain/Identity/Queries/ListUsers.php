<?php

namespace App\Domain\Identity\Queries;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Enums\AdminUserRole;
use App\Domain\Identity\Enums\AdminUserSort;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * The platform admin's user list and its role counts (contracts/admin.md §User list). Both use the same
 * search, so a count never reveals a person the viewer may not see.
 */
class ListUsers
{
    /**
     * The matching accounts of one role, or of everyone without one, in the order to list them, with
     * their store and the number of their orders.
     *
     * @return Builder<User>
     */
    public function users(User $viewer, ?string $search, ?AdminUserRole $role, ?AdminUserSort $sort): Builder
    {
        $users = $this->matching($viewer, $search)
            ->when($role, fn (Builder $query, AdminUserRole $wanted) => $this->withRole($query, $wanted))
            ->with('store')
            ->withCount('orders');

        $this->order($users, $viewer, $sort);

        return $users;
    }

    /**
     * How many matching accounts there are in `all` and in each role. The roles overlap, so they don't
     * add up to `all`.
     *
     * @return array<string, int>
     */
    public function counts(User $viewer, ?string $search): array
    {
        $counts = ['all' => $this->matching($viewer, $search)->count()];

        foreach (AdminUserRole::cases() as $role) {
            $counts[$role->value] = $this->withRole($this->matching($viewer, $search), $role)->count();
        }

        return $counts;
    }

    /**
     * Accounts whose name or email contains the search, or every account without one. A person hidden
     * from the viewer never matches.
     *
     * @return Builder<User>
     */
    private function matching(User $viewer, ?string $search): Builder
    {
        $users = User::query();

        if ($search === null) {
            return $users;
        }

        $pattern = Order::searchPattern($search);

        return $users
            ->where(fn (Builder $match) => $match->where('name', 'ilike', $pattern)->orWhere('email', 'ilike', $pattern))
            ->when(PersonalDataMask::hidesRealPeople($viewer), fn (Builder $visible) => $visible->where('is_demo', true));
    }

    /**
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    private function withRole(Builder $users, AdminUserRole $role): Builder
    {
        return match ($role) {
            AdminUserRole::Shopper => $users->where('is_platform_admin', false)->whereDoesntHave('store'),
            AdminUserRole::Owner => $users->whereHas('store'),
            AdminUserRole::Admin => $users->where('is_platform_admin', true),
        };
    }

    /**
     * Newest first unless a sort is sent. The id breaks ties, so nobody shows on two pages.
     *
     * @param  Builder<User>  $users
     */
    private function order(Builder $users, User $viewer, ?AdminUserSort $sort): void
    {
        match ($sort) {
            AdminUserSort::Name => $this->orderByName($users, $viewer, 'asc'),
            AdminUserSort::NameDesc => $this->orderByName($users, $viewer, 'desc'),
            AdminUserSort::Joined => $users->oldest()->orderBy('id'),
            AdminUserSort::JoinedDesc, null => $users->latest()->orderByDesc('id'),
        };
    }

    /**
     * Hidden people come last and by id alone, in both directions: their place among the names would
     * give theirs away.
     *
     * @param  Builder<User>  $users
     * @param  'asc'|'desc'  $direction
     */
    private function orderByName(Builder $users, User $viewer, string $direction): void
    {
        if (PersonalDataMask::hidesRealPeople($viewer)) {
            $users->orderByDesc('is_demo')->orderByRaw("CASE WHEN is_demo THEN name END {$direction}");
        } else {
            $users->orderBy('name', $direction);
        }

        $users->orderBy('id');
    }
}
