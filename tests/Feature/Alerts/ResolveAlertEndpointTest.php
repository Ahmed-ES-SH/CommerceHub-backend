<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Testing\TestResponse;

/*
 * `POST /api/admin/alerts/{id}/resolve` (US-ALERT-01 AC4). Resolving once is covered by
 * ResolveAdminAlertTest; these cover what the endpoint adds.
 */

/**
 * @param  array<string, mixed>  $payload
 */
function resolveAlert(AdminAlert $alert, array $payload = [], ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->postJson("/api/admin/alerts/{$alert->id}/resolve", $payload);
}

describe('US-ALERT-01 AC4 resolving an alert', function () {
    it('answers the resolved alert without its message', function () {
        $this->freezeSecond();
        $admin = User::factory()->platformAdmin()->create(['name' => 'Nadia Fawzy']);
        $order = Order::factory()->create();
        $alert = AdminAlert::factory()->create([
            'type' => AdminAlertType::RefundFailed,
            'order_id' => $order->id,
            'store_id' => $order->store_id,
            'message' => 'Refund re_test_secret failed.',
            'created_at' => now()->subHour(),
        ]);

        $response = resolveAlert($alert, ['note' => '  Repaid by bank transfer. '], $admin)->assertOk();

        expect($response->json('data'))->toEqual([
            'id' => $alert->id,
            'type' => 'refund_failed',
            'order' => ['number' => $order->number],
            'store' => ['id' => $order->store_id, 'name' => $order->store->name],
            'created_at' => now()->subHour()->toIso8601String(),
            'resolved_at' => now()->toIso8601String(),
            'resolved_by' => 'Nadia Fawzy',
            'resolution_note' => 'Repaid by bank transfer.',
        ])->and($response->getContent())->not->toContain('re_test_secret')
            ->and($alert->fresh()->resolved_by)->toBe($admin->id);
    });

    it('answers no order and no store for an alert about neither', function () {
        resolveAlert(AdminAlert::factory()->create())
            ->assertOk()
            ->assertJsonPath('data.order', null)
            ->assertJsonPath('data.store', null);
    });

    it('stores an empty note as null', function (array $payload) {
        $alert = AdminAlert::factory()->create();

        resolveAlert($alert, $payload)->assertOk()->assertJsonPath('data.resolution_note', null);

        expect($alert->fresh()->resolution_note)->toBeNull();
    })->with([
        'no note' => [[]],
        'empty' => [['note' => '']],
        'only spaces' => [['note' => '   ']],
    ]);

    it('takes a note of 1000 characters, not counting the spaces around it', function () {
        $alert = AdminAlert::factory()->create();

        resolveAlert($alert, ['note' => ' '.str_repeat('a', 1000).' '])->assertOk();

        expect($alert->fresh()->resolution_note)->toBe(str_repeat('a', 1000));
    });

    it('returns 422 on a note it cannot store and leaves the alert open', function (mixed $note) {
        $alert = AdminAlert::factory()->create();

        resolveAlert($alert, ['note' => $note])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('note');

        expect($alert->fresh()->resolved_at)->toBeNull();
    })->with([
        'over 1000 characters' => str_repeat('a', 1001),
        'not text' => [['a list']],
    ]);

    it('returns 409 the second time and keeps the first note', function () {
        $alert = AdminAlert::factory()->create();
        resolveAlert($alert, ['note' => 'First.'])->assertOk();

        resolveAlert($alert, ['note' => 'Second.'])->assertConflict()->assertJsonPath('code', 'ILLEGAL_TRANSITION');

        expect($alert->fresh()->resolution_note)->toBe('First.');
    });

    it('returns 404 for an id no alert has', function () {
        $this->actingAs(User::factory()->platformAdmin()->create())
            ->postJson('/api/admin/alerts/999999/resolve')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('resolving an alert is for real platform admins', function () {
    it('returns 401 to a guest and leaves the alert open', function () {
        $alert = AdminAlert::factory()->create();

        $this->postJson("/api/admin/alerts/{$alert->id}/resolve")
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        expect($alert->fresh()->resolved_at)->toBeNull();
    });

    it('returns 403 to anyone else and leaves the alert open', function (User $user, string $code) {
        $alert = AdminAlert::factory()->create();

        resolveAlert($alert, viewer: $user)->assertForbidden()->assertJsonPath('code', $code);

        expect($alert->fresh()->resolved_at)->toBeNull();
    })->with([
        'a customer' => [fn () => User::factory()->create(), 'FORBIDDEN'],
        'a seller' => [fn () => Store::factory()->active()->create()->owner, 'FORBIDDEN'],
        'the demo admin' => [fn () => User::factory()->platformAdmin()->demo(DemoRole::Admin)->create(), 'DEMO_READ_ONLY'],
    ]);

    it('returns 403 to the demo admin before looking up the alert', function () {
        $this->actingAs(User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->postJson('/api/admin/alerts/999999/resolve')
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');
    });
});
