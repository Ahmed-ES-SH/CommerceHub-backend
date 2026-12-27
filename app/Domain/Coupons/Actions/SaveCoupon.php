<?php

namespace App\Domain\Coupons\Actions;

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Adds and changes a store's coupon (US-CPN-01). The values arrive checked field by field, with the
 * dates in UTC and whole seconds. What depends on two fields, or on the uses, is checked here.
 */
class SaveCoupon
{
    private const string TAKEN_CODE_CONSTRAINT = 'coupons_store_code_unique';

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException when the coupon would end before it starts
     * @throws ApiException COUPON_CODE_TAKEN
     */
    public function create(Store $store, array $attributes): Coupon
    {
        $coupon = $store->coupons()->make($attributes);
        $this->assertEndsAfterStart($coupon);

        try {
            // Its own transaction, so a refused insert leaves an outer one usable.
            DB::transaction(fn () => $coupon->save());
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== self::TAKEN_CODE_CONSTRAINT) {
                throw $exception;
            }

            throw new ApiException(ErrorCode::CouponCodeTaken, 'You already have a coupon with this code.', previous: $exception);
        }

        return $coupon->refresh();
    }

    /**
     * Changes the fields that are given. They are checked against the locked row, so a use taken
     * meanwhile counts. `FOR NO KEY UPDATE` leaves new orders of the coupon free to point to it.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException when the coupon would end before it starts
     * @throws ApiException COUPON_LIMIT_TOO_LOW
     */
    public function update(Coupon $coupon, array $attributes): Coupon
    {
        return DB::transaction(function () use ($coupon, $attributes): Coupon {
            $locked = Coupon::query()->lock('for no key update')->findOrFail($coupon->id);
            $locked->fill($attributes);
            $this->assertEndsAfterStart($locked);
            $this->assertLimitCoversUses($locked);
            $locked->save();

            return $locked;
        });
    }

    /**
     * @throws ValidationException
     */
    private function assertEndsAfterStart(Coupon $coupon): void
    {
        if ($coupon->starts_at !== null && $coupon->expires_at?->lessThanOrEqualTo($coupon->starts_at)) {
            throw ValidationException::withMessages(['expires_at' => 'The end must be after the start.']);
        }
    }

    /**
     * @throws ApiException COUPON_LIMIT_TOO_LOW
     */
    private function assertLimitCoversUses(Coupon $coupon): void
    {
        $uses = $coupon->used_count;

        if ($coupon->usage_limit !== null && $coupon->usage_limit < $uses) {
            throw new ApiException(
                ErrorCode::CouponLimitTooLow,
                "This coupon was already used {$uses} ".Str::plural('time', $uses).'.',
                ['used_count' => $uses],
            );
        }
    }
}
