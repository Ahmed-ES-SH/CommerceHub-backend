<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/admin/alerts` (US-ALERT-01): the alerts of every store, and those about no store.
 */

function listAdminAlerts(string $query = '', ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson('/api/admin/alerts'.$query);
}

/**
 * A paid order whose money stands at this payment status; only a cancelled one is refunded.
 *
 * @param  array<string, mixed>  $attributes
 */
function alertedOrder(PaymentStatus $paymentStatus, array $attributes = []): Order
{
    return Order::factory()->create([
        'status' => $paymentStatus === PaymentStatus::Paid ? OrderStatus::Confirmed : OrderStatus::Cancelled,
        'payment_status' => $paymentStatus,
        'paid_at' => now(),
        'refunded_at' => $paymentStatus === PaymentStatus::Refunded ? now() : null,
        ...$attributes,
    ]);
}

/**
 * An alert about the order and its store, open unless the attributes resolve it.
 *
 * @param  array<string, mixed>  $attributes
 */
function adminAlertAbout(Order $order, AdminAlertType $type, array $attributes = []): AdminAlert
{
    return AdminAlert::factory()->create(['type' => $type, 'order_id' => $order->id, 'store_id' => $order->store_id, ...$attributes]);
}

/**
 * Alerts of two stores and one about none, in the states and types the filters tell apart. The open
 * failed refund of Cedar is the most urgent one.
 *
 * @return array<string, int> ids by name
 */
function filterableAdminAlerts(): array
{
    $cedar = Store::factory()->sellable()->create(['slug' => 'cedar', 'name' => 'Cedar']);
    $birch = Store::factory()->sellable()->create(['slug' => 'birch', 'name' => 'Birch']);
    $of = fn (Store $store, AdminAlertType $type, array $attributes = []): int => adminAlertAbout(
        alertedOrder(PaymentStatus::RefundFailed, ['store_id' => $store->id]),
        $type,
        $attributes,
    )->id;

    return [
        'cedar failed refund' => $of($cedar, AdminAlertType::RefundFailed),
        'cedar wrong amount' => $of($cedar, AdminAlertType::AutoRefundAmountMismatch),
        'birch wrong amount' => $of($birch, AdminAlertType::AutoRefundAmountMismatch),
        'webhook' => AdminAlert::factory()->create()->id,
        'cedar resolved' => $of($cedar, AdminAlertType::RefundFailed, ['resolved_at' => now()]),
        'birch resolved' => $of($birch, AdminAlertType::AutoRefundOrderNotPayable, ['resolved_at' => now()]),
    ];
}

describe('US-ALERT-01 a row of the admin alert list', function () {
    it('carries what the page shows, and no email, message, context or Stripe id', function () {
        Queue::fake([RefundOrder::class]);
        $this->freezeSecond();
        $customer = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);
        $store = Store::factory()->active()->create(['slug' => 'cedar', 'name' => 'Cedar Home', 'theme' => ['primary_color' => '#112233']]);
        $order = reservedOrder(['user_id' => $customer->id, 'store_id' => $store->id, 'stripe_checkout_session_id' => 'cs_test_secret']);
        deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired_secret');
        $this->travel(10)->minutes();
        deliverPaidSession($order, 'evt_paid_secret', ['payment_intent' => 'pi_test_secret']);
        $latePayment = AdminAlert::query()->sole();
        $secrets = [
            'message' => 'Refund re_test_secret of pi_test_secret keeps failing.',
            'context' => ['session' => 'cs_test_secret', 'event' => 'evt_paid_secret'],
        ];
        $latePayment->update($secrets);
        // The most urgent one is sent apart from the rows, so it has to keep these to itself too.
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed), AdminAlertType::RefundFailed, $secrets);

        $response = listAdminAlerts()->assertOk();

        expect($response->json('data'))->toEqual([[
            'id' => $latePayment->id,
            'type' => 'auto_refund_order_not_payable',
            'order' => ['number' => $order->number],
            'store' => [
                'id' => $store->id,
                'slug' => 'cedar',
                'name' => 'Cedar Home',
                'theme' => ['primary_color' => '#112233'],
                'logo' => null,
                'initials' => 'CH',
            ],
            'created_at' => now()->toIso8601String(),
            'resolved_at' => null,
            'resolved_by' => null,
            'resolution_note' => null,
            'customer_name' => 'Omar Khaled',
            'amount_cents' => 12900,
            'order_total_cents' => 12900,
            'late_by_minutes' => 10,
            'payment_status' => 'refund_pending',
            'is_refund_stopped' => false,
            'is_note_hidden' => false,
        ]])->and($response->getContent())
            ->not->toContain('omar@example.com')
            ->not->toContain('_test_secret')
            ->not->toContain('evt_')
            ->not->toContain('keeps failing');
    });

    it('sends what was paid, not the total, and no lateness for a wrong amount', function () {
        Queue::fake([RefundOrder::class]);

        deliverPaidSession(reservedOrder(), sessionChanges: ['amount_total' => 100]);

        listAdminAlerts()
            ->assertOk()
            ->assertJsonPath('data.0.type', 'auto_refund_amount_mismatch')
            ->assertJsonPath('data.0.amount_cents', 100)
            ->assertJsonPath('data.0.order_total_cents', 12900)
            ->assertJsonPath('data.0.late_by_minutes', null);
    });

    it('sends null for the order, the store and all that comes from them when an alert has neither', function () {
        AdminAlert::factory()->create();

        $response = listAdminAlerts()->assertOk();

        expect($response->json('data.0'))->toMatchArray([
            'type' => 'webhook_processing_failed',
            'order' => null,
            'store' => null,
            'customer_name' => null,
            'amount_cents' => null,
            'order_total_cents' => null,
            'late_by_minutes' => null,
            'payment_status' => null,
            'is_refund_stopped' => false,
        ]);
    });

    it('counts how late a payment was in whole minutes, at least 1', function (int $seconds, int $minutes) {
        $this->freezeSecond();
        $order = alertedOrder(PaymentStatus::RefundPending, ['status' => OrderStatus::Expired, 'expired_at' => now()->subSeconds($seconds)]);
        adminAlertAbout($order, AdminAlertType::AutoRefundOrderNotPayable);

        listAdminAlerts()->assertOk()->assertJsonPath('data.0.late_by_minutes', $minutes);
    })->with([
        'in the same second' => [0, 1],
        'just under a minute and a half' => [89, 1],
        'a minute and a half, rounded up' => [90, 2],
    ]);

    it('sends no amount and no lateness for an expired order that was never paid', function () {
        adminAlertAbout(Order::factory()->expired()->create(), AdminAlertType::WebhookProcessingFailed);

        $response = listAdminAlerts()->assertOk();

        expect($response->json('data.0'))->toMatchArray(['payment_status' => 'unpaid', 'amount_cents' => null, 'late_by_minutes' => null]);
    });
});

describe('the order of the admin alert list', function () {
    it('lists the alerts that need action first and then the others, each newest first', function () {
        $this->freezeSecond();
        $hoursAgo = fn (int $hours): array => ['created_at' => now()->subHours($hours)];
        $stoppedOrder = alertedOrder(PaymentStatus::RefundPending);
        adminAlertAbout($stoppedOrder, AdminAlertType::RefundFailed, ['resolved_at' => now()]);
        $settled = adminAlertAbout(alertedOrder(PaymentStatus::Refunded), AdminAlertType::AutoRefundAmountMismatch);
        $onItsWay = adminAlertAbout(alertedOrder(PaymentStatus::RefundPending), AdminAlertType::AutoRefundOrderNotPayable, $hoursAgo(1));
        $webhook = AdminAlert::factory()->create($hoursAgo(2));
        $failedAutoRefund = adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed), AdminAlertType::AutoRefundAmountMismatch, $hoursAgo(3));
        $stopped = adminAlertAbout($stoppedOrder, AdminAlertType::AutoRefundOrderNotPayable, $hoursAgo(4));
        $failedRefund = adminAlertAbout(alertedOrder(PaymentStatus::Refunded), AdminAlertType::RefundFailed, $hoursAgo(5));
        // The most urgent one, which is not among the rows.
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed), AdminAlertType::RefundFailed, $hoursAgo(6));

        listAdminAlerts()->assertOk()->assertJsonPath('data.*.id', [
            $webhook->id, $failedAutoRefund->id, $stopped->id, $failedRefund->id, $settled->id, $onItsWay->id,
        ]);
    });

    it('keeps a failed refund among those that need action, whatever its payment says since', function (PaymentStatus $status) {
        $this->freezeSecond();
        // Waits longer, so it is the most urgent one and the tested one stays in the list.
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed), AdminAlertType::RefundFailed, ['created_at' => now()->subDays(2)]);
        $failed = adminAlertAbout(alertedOrder($status), AdminAlertType::RefundFailed, ['created_at' => now()->subDay()]);
        $settled = adminAlertAbout(alertedOrder(PaymentStatus::Refunded), AdminAlertType::AutoRefundAmountMismatch);

        listAdminAlerts()
            ->assertOk()
            ->assertJsonPath('data.*.id', [$failed->id, $settled->id])
            ->assertJsonPath('data.0.payment_status', $status->value)
            ->assertJsonPath('data.0.is_refund_stopped', false);
    })->with([PaymentStatus::RefundFailed, PaymentStatus::RefundPending, PaymentStatus::Refunded]);

    it('puts an automatic refund before a newer settled one only while its money is not on its way', function (
        PaymentStatus $status,
        array $otherAlerts,
        bool $isStopped,
        int $position,
    ) {
        $this->freezeSecond();
        $order = alertedOrder($status);
        foreach ($otherAlerts as [$type, $attributes]) {
            adminAlertAbout($order, $type, $attributes);
        }
        $alert = adminAlertAbout($order, AdminAlertType::AutoRefundOrderNotPayable, ['created_at' => now()->subDay()]);
        adminAlertAbout(alertedOrder(PaymentStatus::Refunded), AdminAlertType::AutoRefundAmountMismatch);

        listAdminAlerts()
            ->assertOk()
            ->assertJsonPath("data.{$position}.id", $alert->id)
            ->assertJsonPath("data.{$position}.is_refund_stopped", $isStopped);
    })->with([
        'stopped: pending after its failed refund was resolved' => [
            PaymentStatus::RefundPending, [[AdminAlertType::RefundFailed, ['resolved_at' => '2026-03-01 10:00:00']]], true, 0,
        ],
        'pending with no other alert' => [PaymentStatus::RefundPending, [], false, 1],
        'pending while its failed refund is open' => [PaymentStatus::RefundPending, [[AdminAlertType::RefundFailed, []]], false, 1],
        'pending with another type resolved' => [
            PaymentStatus::RefundPending, [[AdminAlertType::AutoRefundAmountMismatch, ['resolved_at' => '2026-03-01 10:00:00']]], false, 1,
        ],
        'refunded after its failed refund was resolved' => [
            PaymentStatus::Refunded, [[AdminAlertType::RefundFailed, ['resolved_at' => '2026-03-01 10:00:00']]], false, 1,
        ],
        'failed after its failed refund was resolved' => [
            PaymentStatus::RefundFailed, [[AdminAlertType::RefundFailed, ['resolved_at' => '2026-03-01 10:00:00']]], false, 0,
        ],
    ]);

    it('lists the resolved alerts with the one resolved last first, whatever needs action', function () {
        $this->freezeSecond();
        $resolvedFirst = AdminAlert::factory()->create(['resolved_at' => now()->subDays(2)]);
        $resolvedLast = adminAlertAbout(alertedOrder(PaymentStatus::Refunded), AdminAlertType::AutoRefundAmountMismatch, [
            'created_at' => now()->subDays(9),
            'resolved_at' => now()->subDay(),
        ]);
        AdminAlert::factory()->create();

        listAdminAlerts('?state=resolved')->assertOk()->assertJsonPath('data.*.id', [$resolvedLast->id, $resolvedFirst->id]);
    });

    it('lists alerts that tie by id, highest first, across pages', function (string $query, array $attributes) {
        $this->freezeSecond();
        $ids = AdminAlert::factory()->count(3)->create($attributes)->pluck('id')->all();
        // An updated row is stored after the others, so the database's own order isn't the id order.
        AdminAlert::query()->whereKey($ids[1])->update(['message' => 'Rewritten']);
        $admin = User::factory()->platformAdmin()->create();

        $listed = collect([1, 2, 3])->map(
            fn (int $page) => listAdminAlerts("?per_page=1&page={$page}{$query}", $admin)->json('data.0.id'),
        );

        expect($listed->all())->toBe(array_reverse($ids));
    })->with([
        'open' => ['', []],
        'resolved' => ['&state=resolved', ['resolved_at' => '2026-03-01 10:00:00']],
    ]);
});

describe('admin alert list filters', function () {
    it('lists only the alerts that meet every filter', function (string $query, array $expected) {
        $ids = filterableAdminAlerts();

        $response = listAdminAlerts($query)->assertOk()->assertJsonPath('meta.total', count($expected));

        expect($response->json('data.*.id'))->toEqualCanonicalizing(array_map(fn (string $name) => $ids[$name], $expected));
    })->with([
        'type' => ['?type=auto_refund_amount_mismatch', ['cedar wrong amount', 'birch wrong amount']],
        'store' => ['?store=cedar', ['cedar failed refund', 'cedar wrong amount']],
        'type and store' => ['?type=auto_refund_amount_mismatch&store=birch', ['birch wrong amount']],
        'a web address no store has' => ['?store=0', []],
        'resolved' => ['?state=resolved', ['cedar resolved', 'birch resolved']],
        'resolved of one type and store' => ['?state=resolved&type=refund_failed&store=cedar', ['cedar resolved']],
    ]);

    it('lists the open alerts, 20 a page, when the parameters are empty', function () {
        filterableAdminAlerts();

        listAdminAlerts('?state=&type=&store=&page=&per_page=')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 20);
    });

    it('returns 422 for a parameter it cannot use', function (string $query, string $field) {
        listAdminAlerts($query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'unknown state' => ['?state=closed', 'state'],
        'unknown type' => ['?type=refund', 'type'],
        'web address over 100 characters' => ['?store='.str_repeat('a', 101), 'store'],
        'web address as a list' => ['?store[]=cedar', 'store'],
        'page 0' => ['?page=0', 'page'],
        'page size 0' => ['?per_page=0', 'per_page'],
        'page size over 50' => ['?per_page=51', 'per_page'],
    ]);
});

describe('the most urgent admin alert', function () {
    it('is left out of the rows and the total, on every page, until a filter is sent', function () {
        $this->freezeSecond();
        $store = Store::factory()->sellable()->create(['slug' => 'cedar']);
        $failure = fn (int $daysAgo): AdminAlert => adminAlertAbout(
            alertedOrder(PaymentStatus::RefundFailed, ['store_id' => $store->id]),
            AdminAlertType::RefundFailed,
            ['created_at' => now()->subDays($daysAgo)],
        );
        $urgent = $failure(2);
        $newer = $failure(1);
        $webhook = AdminAlert::factory()->create();
        $admin = User::factory()->platformAdmin()->create();

        listAdminAlerts('?per_page=1', $admin)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$webhook->id])
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.most_urgent.id', $urgent->id);
        listAdminAlerts('?per_page=1&page=2', $admin)->assertJsonPath('data.*.id', [$newer->id])->assertJsonPath('meta.total', 2);
        listAdminAlerts('?type=refund_failed', $admin)->assertJsonPath('data.*.id', [$newer->id, $urgent->id]);
        listAdminAlerts('?store=cedar', $admin)->assertJsonPath('data.*.id', [$newer->id, $urgent->id]);
    });

    it('is the oldest open failed refund, as on the order list, whatever is listed', function () {
        $this->freezeSecond();
        AdminAlert::factory()->create(['created_at' => now()->subDays(9)]);
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed), AdminAlertType::RefundFailed, [
            'created_at' => now()->subDays(5),
            'resolved_at' => now(),
        ]);
        $order = Order::factory()->paid()->create();
        OrderItem::factory()->for($order)->create();
        $waiting = ['created_at' => now()->subDays(2)];
        $urgent = adminAlertAbout($order, AdminAlertType::RefundFailed, $waiting);
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed), AdminAlertType::RefundFailed, $waiting);
        // The two waited equally long, and an updated row is stored after the other one.
        AdminAlert::query()->whereKey($urgent->id)->update(['message' => 'Rewritten']);
        $admin = User::factory()->platformAdmin()->create();

        listAdminAlerts('?state=resolved&type=webhook_processing_failed&store=nowhere', $admin)
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.most_urgent.id', $urgent->id)
            ->assertJsonPath('meta.most_urgent.order.number', $order->number);
        // No rows, so only the order it points to needs a line.
        $this->actingAs($admin)
            ->getJson('/api/admin/orders?store=nowhere')
            ->assertOk()
            ->assertJsonPath('meta.oldest_failed_refund.order_number', $order->number);
    });

    it('is null without an open failed refund, and every open alert is listed', function () {
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed), AdminAlertType::RefundFailed, ['resolved_at' => now()]);
        $webhook = AdminAlert::factory()->create();

        listAdminAlerts()
            ->assertOk()
            ->assertJsonPath('meta.most_urgent', null)
            ->assertJsonPath('data.*.id', [$webhook->id]);
    });
});

describe('what the admin alert list says about all alerts', function () {
    it('counts all alerts by state, and those of the listed state by type, whatever the filters', function (string $query, array $typeCounts) {
        filterableAdminAlerts();

        $response = listAdminAlerts($query)->assertOk();

        expect($response->json('meta.counts'))->toEqual(['open' => 4, 'resolved' => 2])
            ->and($response->json('meta.type_counts'))->toEqual($typeCounts);
    })->with([
        'open' => ['?type=refund_failed&store=birch', [
            'refund_failed' => 1, 'auto_refund_amount_mismatch' => 2, 'auto_refund_order_not_payable' => 0, 'webhook_processing_failed' => 1,
        ]],
        'resolved' => ['?state=resolved&type=webhook_processing_failed&store=birch', [
            'refund_failed' => 1, 'auto_refund_amount_mismatch' => 0, 'auto_refund_order_not_payable' => 1, 'webhook_processing_failed' => 0,
        ]],
    ]);

    it('offers the stores with an alert in the listed state, from A to Z, for the store filter', function (string $query, array $stores) {
        $alertOf = function (string $name, array ...$alerts): void {
            $store = Store::factory()->sellable()->create(['slug' => strtolower($name), 'name' => $name]);
            foreach ($alerts as $attributes) {
                AdminAlert::factory()->create(['store_id' => $store->id, ...$attributes]);
            }
        };
        $alertOf('Cedar', [], []);
        $alertOf('Apple', []);
        $alertOf('Birch', ['resolved_at' => now()]);
        $alertOf('Dune');
        AdminAlert::factory()->create();

        listAdminAlerts($query)->assertOk()->assertJsonPath('meta.filter_stores', $stores);
    })->with([
        'open, with a filter' => ['?store=cedar', [['slug' => 'apple', 'name' => 'Apple'], ['slug' => 'cedar', 'name' => 'Cedar']]],
        'resolved' => ['?state=resolved', [['slug' => 'birch', 'name' => 'Birch']]],
    ]);
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads the alert list', function () {
    it('sees real people hidden, also on the most urgent alert, and sample people in full', function () {
        $real = User::factory()->create(['name' => 'Omar Khaled']);
        $sample = User::factory()->demo()->create(['name' => 'Salma Nabil']);
        $resolver = User::factory()->platformAdmin()->create(['name' => 'Nadia Fawzy']);
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed, ['user_id' => $real->id]), AdminAlertType::RefundFailed);
        adminAlertAbout(alertedOrder(PaymentStatus::RefundFailed, ['user_id' => $sample->id]), AdminAlertType::AutoRefundAmountMismatch);
        adminAlertAbout(alertedOrder(PaymentStatus::Refunded, ['user_id' => $real->id]), AdminAlertType::RefundFailed, [
            'resolved_at' => now(),
            'resolved_by' => $resolver->id,
        ]);
        $viewer = User::factory()->platformAdmin()->demo(DemoRole::Admin)->create();

        $open = listAdminAlerts('', $viewer)
            ->assertOk()
            ->assertJsonPath('meta.most_urgent.customer_name', 'O••• K•••')
            ->assertJsonPath('data.*.customer_name', ['Salma Nabil']);
        $resolved = listAdminAlerts('?state=resolved', $viewer)
            ->assertOk()
            ->assertJsonPath('data.0.customer_name', 'O••• K•••')
            ->assertJsonPath('data.0.resolved_by', 'N••• F•••');

        expect($open->getContent().$resolved->getContent())->not->toContain('Khaled')->not->toContain('Fawzy');
    });

    it('reads a note only as a real admin, and is told when one is hidden', function (User $viewer, ?string $note, ?string $sent, bool $isHidden) {
        AdminAlert::factory()->create(['resolved_at' => now(), 'resolution_note' => $note]);

        $response = listAdminAlerts('?state=resolved', $viewer)->assertOk();

        expect($response->json('data.0'))->toMatchArray(['resolution_note' => $sent, 'is_note_hidden' => $isHidden]);
    })->with([
        'the demo admin, with a note' => [fn () => User::factory()->platformAdmin()->demo(DemoRole::Admin)->create(), 'Called Omar.', null, true],
        'the demo admin, without one' => [fn () => User::factory()->platformAdmin()->demo(DemoRole::Admin)->create(), null, null, false],
        'a real admin, with a note' => [fn () => User::factory()->platformAdmin()->create(), 'Called Omar.', 'Called Omar.', false],
    ]);
});

describe('admin alert list queries', function () {
    it('runs as many queries for five alerts of each state as for two', function () {
        $admin = User::factory()->platformAdmin()->create();
        $addAlerts = function (): void {
            $order = alertedOrder(PaymentStatus::RefundFailed);
            OrderStatusChange::factory()->for($order)->create([
                'axis' => OrderStatusAxis::PaymentStatus,
                'to_value' => PaymentStatus::Paid->value,
                'payment_event_id' => PaymentEvent::factory(),
            ]);
            adminAlertAbout($order, AdminAlertType::RefundFailed);
            adminAlertAbout($order, AdminAlertType::RefundFailed, ['resolved_at' => now(), 'resolved_by' => User::factory()]);
        };
        $countQueries = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            listAdminAlerts('', $admin)->assertOk();
            listAdminAlerts('?state=resolved', $admin)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $addAlerts();
        $addAlerts();
        $forTwo = $countQueries();

        $addAlerts();
        $addAlerts();
        $addAlerts();

        expect($countQueries())->toBe($forTwo);
    });
});

describe('the admin alert list is for platform admins', function () {
    it('returns 401 to a guest', function () {
        $this->getJson('/api/admin/alerts')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to a signed-in user who is not an admin', function (User $user) {
        listAdminAlerts('', $user)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with([
        'a customer' => fn () => User::factory()->create(),
        'a seller' => fn () => Store::factory()->active()->create()->owner,
    ]);
});
