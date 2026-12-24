<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderSort;
use App\Domain\Orders\Models\Order;

/*
 * The sorts and the search that the seller's and the admin's order lists share (contracts/vendor.md
 * §Order list). They are queries, so they run against the database.
 */

it('sorts by the sort asked, newest first between equals', function (?OrderSort $sort, array $expected) {
    $numbers = collect([
        'old cheap' => ['2026-03-01 10:00:00', 5000],
        'old dear' => ['2026-03-01 10:00:00', 9000],
        'new cheap' => ['2026-03-02 10:00:00', 5000],
    ])->map(fn (array $row) => Order::factory()->create([
        'created_at' => $row[0], 'subtotal_cents' => $row[1], 'shipping_cents' => 0, 'tax_cents' => 0, 'grand_total_cents' => $row[1],
    ])->number);

    expect(Order::query()->sorted($sort)->pluck('number')->all())
        ->toBe(array_map(fn (string $name) => $numbers[$name], $expected));
})->with([
    'newest' => [null, ['new cheap', 'old dear', 'old cheap']],
    'oldest' => [OrderSort::Oldest, ['old cheap', 'old dear', 'new cheap']],
    'highest' => [OrderSort::Highest, ['old dear', 'new cheap', 'old cheap']],
    'lowest' => [OrderSort::Lowest, ['new cheap', 'old cheap', 'old dear']],
]);

it('matches a customer\'s name only for a viewer who may see it', function (?DemoRole $viewerRole, array $expected) {
    $numbers = [
        'real' => Order::factory()->for(User::factory()->state(['name' => 'Omar Khaled']))->create()->number,
        'seeded' => Order::factory()->for(User::factory()->demo()->state(['name' => 'Omar Adel']))->create()->number,
    ];
    Order::factory()->for(User::factory()->state(['name' => 'Sara Ali']))->create();
    $viewer = $viewerRole === null ? User::factory()->create() : User::factory()->demo($viewerRole)->create();

    expect(Order::query()->matchingNumberOrCustomer('omar', $viewer)->pluck('number')->all())
        ->toEqualCanonicalizing(array_map(fn (string $name) => $numbers[$name], $expected));
})->with([
    'a real viewer' => [null, ['real', 'seeded']],
    'the demo vendor' => [DemoRole::Vendor, ['seeded']],
    'the demo admin' => [DemoRole::Admin, ['seeded']],
]);

it('matches the order number, within the orders already selected', function () {
    $order = Order::factory()->create();
    $other = Order::factory()->create();
    $viewer = User::factory()->demo(DemoRole::Vendor)->create();

    expect(Order::query()->whereKey($order->id)->matchingNumberOrCustomer($order->number, $viewer)->count())->toBe(1)
        ->and(Order::query()->whereKey($other->id)->matchingNumberOrCustomer($order->number, $viewer)->count())->toBe(0);
});
