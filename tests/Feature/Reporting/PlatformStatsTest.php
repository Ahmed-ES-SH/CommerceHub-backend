<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Actions\RecordVendorPayout;
use App\Domain\Ledger\Data\NewPayout;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/admin/stats` (contracts/admin.md §Platform stats): all-time sales, commission, payouts,
 * balances and the top stores.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-29 12:00:00');
});

function readPlatformStats(?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())->getJson('/api/admin/stats');
}

describe('US-STAT-02 what was sold', function () {
    it('counts confirmed orders only, so no cancelled or refunded one, and every order in orders_total', function () {
        Queue::fake([RefundOrder::class]);
        [$first, $second] = Store::factory()->active()->count(2)->create()->all();
        Store::factory()->pending()->create();
        Store::factory()->rejected()->create();
        Store::factory()->suspended()->create();
        payStoreOrder($first, 10000);
        payStoreOrder($second, 20000);
        app(CancelPaidOrder::class)->handle(payStoreOrder($first, 40000), OrderActorType::Vendor, $first->owner_id);
        $paidTooLate = reservedOrder(['store_id' => $first->id, 'subtotal_cents' => 80000, 'grand_total_cents' => 82900]);
        deliverSessionEvent($paidTooLate, 'checkout.session.expired', 'evt_late_expired');
        deliverPaidSession($paidTooLate, 'evt_late_paid', ['amount_total' => 82900, 'payment_intent' => 'pi_late']);
        reservedOrder(['store_id' => $second->id]);

        $data = readPlatformStats()->assertOk()->json('data');

        expect(Arr::except($data, 'top_stores'))->toBe([
            'sales_volume_cents' => 35800,
            'commission_cents' => 1000,
            'paid_out_cents' => 0,
            'payout_count' => 0,
            'store_balance_cents' => 34800,
            'orders_total' => 5,
            'active_stores' => 2,
        ])->and($data['sales_volume_cents'])->toBe((int) Order::query()->where('status', OrderStatus::Confirmed)->sum('grand_total_cents'));
    });

    it('adds up to the sales after payouts and a refund that left a store in debt', function () {
        Queue::fake([RefundOrder::class]);
        $admin = User::factory()->platformAdmin()->create();
        [$indebted, $other] = Store::factory()->active()->count(2)->create()->all();
        Carbon::setTestNow('2026-12-21 12:00:00');
        payStoreOrder($indebted, 10000);
        $refunded = payStoreOrder($indebted, 20000);
        payStoreOrder($other, 30000);
        Carbon::setTestNow('2026-12-29 12:00:00');
        app(RecordVendorPayout::class)->handle($indebted, new NewPayout(10000, 0), $admin);
        app(RecordVendorPayout::class)->handle($indebted, new NewPayout(20000, 10000), $admin);
        app(RecordVendorPayout::class)->handle($other, new NewPayout(5000, 0), $admin);
        app(CancelPaidOrder::class)->handle($refunded, OrderActorType::Vendor, $indebted->owner_id);

        $data = readPlatformStats($admin)->assertOk()->json('data');

        // The indebted store's balance is -17600, the other's 27400.
        expect(Arr::only($data, ['sales_volume_cents', 'commission_cents', 'paid_out_cents', 'payout_count', 'store_balance_cents']))->toBe([
            'sales_volume_cents' => 45800,
            'commission_cents' => 1000,
            'paid_out_cents' => 35000,
            'payout_count' => 3,
            'store_balance_cents' => 9800,
        ])
            ->and($data['commission_cents'] + $data['paid_out_cents'] + $data['store_balance_cents'])->toBe($data['sales_volume_cents'])
            ->and(array_column($data['top_stores'], 'sales_volume_cents'))->toBe([32900, 12900]);
    });

    it('answers zeros and no top stores before the first order', function () {
        Store::factory()->active()->create();

        readPlatformStats()->assertOk()->assertExactJson(['data' => [
            'sales_volume_cents' => 0,
            'commission_cents' => 0,
            'paid_out_cents' => 0,
            'payout_count' => 0,
            'store_balance_cents' => 0,
            'orders_total' => 0,
            'active_stores' => 1,
            'top_stores' => [],
        ]]);
    });
});

describe('US-STAT-02 the top stores', function () {
    it('lists at most 5 stores by their counted sales, then by id, with the status of each', function () {
        Queue::fake([RefundOrder::class]);
        [$tiedFirst, $twoSales, $tiedSecond, $second, $sixth, $refundedOnly] = Store::factory()->active()->count(6)->create()->all();
        $top = Store::factory()->suspended()->create([
            'slug' => 'cedar', 'name' => 'Cedar Home', 'theme' => ['primary_color' => '#112233'],
        ]);
        payStoreOrder($tiedSecond, 10000);
        payStoreOrder($tiedFirst, 10000);
        payStoreOrder($twoSales, 4000);
        payStoreOrder($twoSales, 4000);
        payStoreOrder($second, 20000);
        payStoreOrder($sixth, 1000);
        payStoreOrder($top, 30000);
        app(CancelPaidOrder::class)->handle(payStoreOrder($refundedOnly, 90000), OrderActorType::Vendor, $refundedOnly->owner_id);

        $topStores = readPlatformStats()->assertOk()->json('data.top_stores');

        expect(array_column(array_column($topStores, 'store'), 'id'))->toBe([$top->id, $second->id, $twoSales->id, $tiedFirst->id, $tiedSecond->id])
            ->and(array_column($topStores, 'sales_volume_cents'))->toBe([32900, 22900, 13800, 12900, 12900])
            ->and(array_column($topStores, 'commission_cents'))->toBe([500, 500, 1000, 500, 500])
            ->and($topStores[0])->toBe([
                'store' => [
                    'id' => $top->id,
                    'slug' => 'cedar',
                    'name' => 'Cedar Home',
                    'theme' => ['primary_color' => '#112233'],
                    'logo' => null,
                    'initials' => 'CH',
                ],
                'status' => 'suspended',
                'sales_volume_cents' => 32900,
                'commission_cents' => 500,
            ]);
    });
});

describe('who reads the platform stats', function () {
    it('answers the demo admin', function () {
        readPlatformStats(User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())->assertOk();
    });

    it('answers 401 to a guest', function () {
        $this->getJson('/api/admin/stats')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('answers 403 to a seller', function () {
        readPlatformStats(Store::factory()->active()->create()->owner)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    });
});

it('runs as many queries for three stores with sales as for one', function () {
    $admin = User::factory()->platformAdmin()->create();
    $addStore = function () use ($admin): void {
        $store = Store::factory()->active()->create();
        Carbon::setTestNow('2026-12-21 12:00:00');
        payStoreOrder($store, 10000);
        payStoreOrder($store, 10000);
        Carbon::setTestNow('2026-12-29 12:00:00');
        app(RecordVendorPayout::class)->handle($store, new NewPayout(100, 0), $admin);
    };
    $queriesToRead = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        readPlatformStats($admin)->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $addStore();
    $forOne = $queriesToRead();

    $addStore();
    $addStore();

    expect($queriesToRead())->toBe($forOne);
});
