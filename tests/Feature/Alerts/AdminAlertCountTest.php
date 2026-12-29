<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;

/*
 * `GET /api/admin/alerts/count` (US-ALERT-01 AC4): the number in the admin's menu.
 */

it('counts the open alerts, the most urgent one too', function (User $viewer) {
    AdminAlert::factory()->count(2)->create();
    AdminAlert::factory()->create(['resolved_at' => now()]);
    AdminAlert::factory()->create(['type' => AdminAlertType::RefundFailed, 'order_id' => Order::factory()]);

    $this->actingAs($viewer)
        ->getJson('/api/admin/alerts/count')
        ->assertOk()
        ->assertExactJson(['data' => ['open' => 3]]);
})->with([
    'for a real admin' => fn () => User::factory()->platformAdmin()->create(),
    'for the demo admin' => fn () => User::factory()->platformAdmin()->demo(DemoRole::Admin)->create(),
]);

it('returns 401 to a guest', function () {
    $this->getJson('/api/admin/alerts/count')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('returns 403 to a signed-in user who is not an admin', function (User $user) {
    $this->actingAs($user)->getJson('/api/admin/alerts/count')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
})->with([
    'a customer' => fn () => User::factory()->create(),
    'a seller' => fn () => Store::factory()->active()->create()->owner,
]);
