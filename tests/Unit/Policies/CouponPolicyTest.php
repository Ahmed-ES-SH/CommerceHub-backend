<?php

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Coupons\Policies\CouponPolicy;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;

/*
 * Coupon-scoped lookups already hide other stores' coupons; this policy is the second line, so an
 * ownership failure answers 404 like ProductPolicy does. In-memory models only: no database, no
 * factories, no app boot.
 */

describe('US10 FR-041 spec §20.1 CouponPolicy', function () {
    beforeEach(function () {
        $this->policy = new CouponPolicy;

        $this->owner = (new User)->forceFill(['id' => 1]);
        $this->store = (new Store)->forceFill(['id' => 10, 'owner_id' => 1]);
        $this->coupon = (new Coupon)->forceFill(['id' => 20, 'store_id' => 10]);
    });

    it('allows only the vendor of the coupon\'s store', function (string $ability) {
        $otherVendor = (new User)->forceFill(['id' => 2]);
        $otherStore = (new Store)->forceFill(['id' => 11, 'owner_id' => 2]);
        $foreignCoupon = (new Coupon)->forceFill(['id' => 21, 'store_id' => 11]);

        expect($this->policy->{$ability}($this->owner, $this->coupon, $this->store)->allowed())->toBeTrue()
            ->and($this->policy->{$ability}($otherVendor, $this->coupon, $otherStore)->status())->toBe(404)
            ->and($this->policy->{$ability}($otherVendor, $this->coupon, $this->store)->status())->toBe(404)
            ->and($this->policy->{$ability}($this->owner, $foreignCoupon, $this->store)->status())->toBe(404);
    })->with(['view', 'update', 'delete']);
});
