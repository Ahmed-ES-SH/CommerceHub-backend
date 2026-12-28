<?php

namespace App\Domain\Coupons\Policies;

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Illuminate\Auth\Access\Response;

/**
 * Coupon tenant isolation, second line: store-scoped lookups already hide another store's coupon.
 * The owning Store is passed as a policy argument, as for ProductPolicy. Ownership failures answer
 * 404 (FR-041, spec §20.1).
 */
class CouponPolicy
{
    public function view(User $user, Coupon $coupon, Store $store): Response
    {
        return $this->ownerOnly($user, $coupon, $store);
    }

    public function update(User $user, Coupon $coupon, Store $store): Response
    {
        return $this->ownerOnly($user, $coupon, $store);
    }

    public function delete(User $user, Coupon $coupon, Store $store): Response
    {
        return $this->ownerOnly($user, $coupon, $store);
    }

    private function ownerOnly(User $user, Coupon $coupon, Store $store): Response
    {
        $isOwner = (int) $store->owner_id === (int) $user->id
            && (int) $coupon->store_id === (int) $store->id;

        return $isOwner ? Response::allow() : Response::denyAsNotFound();
    }
}
