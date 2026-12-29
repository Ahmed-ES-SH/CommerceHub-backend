<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/admin/users`: every account, with its store and the number of its orders.
 */

function listAdminUsers(string $query = '', ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? listedUser('Zed Viewer', ['is_platform_admin' => true]))
        ->getJson('/api/admin/users'.$query);
}

/**
 * A user whose searchable texts are both set, so a generated one can't match a search by chance.
 *
 * @param  array<string, mixed>  $attributes
 */
function listedUser(string $name, array $attributes = []): User
{
    return User::factory()->create(['name' => $name, 'email' => Str::slug($name).'@x.test', ...$attributes]);
}

function demoAdminViewer(): User
{
    return listedUser('Demo Admin', ['is_platform_admin' => true, 'is_demo' => true, 'demo_role' => DemoRole::Admin]);
}

/**
 * An account of each kind the roles tell apart, and the admin who reads the list.
 *
 * @return array<string, User>
 */
function usersOfEveryRole(): array
{
    $users = [
        'viewer' => listedUser('Zed Viewer', ['is_platform_admin' => true]),
        'shopper' => listedUser('Amal'),
        'owner' => listedUser('Basma'),
        'admin' => listedUser('Camil', ['is_platform_admin' => true]),
        'admin with a store' => listedUser('Dalia', ['is_platform_admin' => true]),
    ];
    Store::factory()->for($users['owner'], 'owner')->pending()->create();
    Store::factory()->for($users['admin with a store'], 'owner')->suspended()->create();

    return $users;
}

describe('a user in the admin list', function () {
    it('carries what the list shows, with the number of orders of every status', function () {
        $this->freezeSecond();
        $viewer = listedUser('Zed Viewer', ['is_platform_admin' => true, 'created_at' => now()->subYear()]);
        $omar = listedUser('Omar Khaled', ['created_at' => now()->subDay()]);
        $store = Store::factory()->for($omar, 'owner')->suspended()
            ->create(['slug' => 'cedar', 'name' => 'Cedar Home', 'theme' => ['primary_color' => '#112233']]);
        $order = Order::factory()->for($omar)->for($store);
        $order->create();
        $order->paid()->create();
        $order->expired()->create();
        $order->create([
            'status' => OrderStatus::Cancelled, 'payment_status' => PaymentStatus::Refunded, 'paid_at' => now(), 'refunded_at' => now(),
        ]);

        $response = listAdminUsers('', $viewer)->assertOk()->assertJsonPath('meta.hides_people', false);

        expect($response->json('data'))->toEqual([
            [
                'id' => $omar->id,
                'name' => 'Omar Khaled',
                'email' => 'omar-khaled@x.test',
                'joined_at' => now()->subDay()->toIso8601String(),
                'is_platform_admin' => false,
                'is_demo' => false,
                'orders_count' => 4,
                'store' => [
                    'id' => $store->id,
                    'slug' => 'cedar',
                    'name' => 'Cedar Home',
                    'theme' => ['primary_color' => '#112233'],
                    'logo' => null,
                    'initials' => 'CH',
                ],
            ],
            [
                'id' => $viewer->id,
                'name' => 'Zed Viewer',
                'email' => 'zed-viewer@x.test',
                'joined_at' => now()->subYear()->toIso8601String(),
                'is_platform_admin' => true,
                'is_demo' => false,
                'orders_count' => 0,
                'store' => null,
            ],
        ]);
    });

    it('runs as many queries for four users as for one', function () {
        $viewer = listedUser('Zed Viewer', ['is_platform_admin' => true]);
        $addOwner = function (): void {
            $store = Store::factory()->create();
            Order::factory()->for($store->owner)->for($store)->create();
        };
        $countQueries = function () use ($viewer): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            listAdminUsers('', $viewer)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $addOwner();
        $forOne = $countQueries();

        $addOwner();
        $addOwner();
        $addOwner();

        expect($countQueries())->toBe($forOne);
    });
});

describe('the admin user search', function () {
    it('finds a user by part of the name or the email, ignoring case', function (string $term) {
        $wanted = listedUser('Omar Khaled', ['email' => 'brass.pots@x.test']);
        listedUser('Nour Adel');

        listAdminUsers('?q='.urlencode($term))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$wanted->id])
            ->assertJsonPath('meta.total', 1);
    })->with(['name' => 'kHAL', 'email' => 'Rass.Po']);

    it('takes the characters LIKE treats as wildcards as plain text', function (string $character) {
        $wanted = listedUser("Has {$character} mark", ['email' => 'marked@x.test']);
        listedUser('Plain');

        listAdminUsers('?q='.urlencode($character))->assertOk()->assertJsonPath('data.*.id', [$wanted->id]);
    })->with(['percent' => '%', 'underscore' => '_', 'backslash' => '\\']);
});

describe('admin user list roles and counts', function () {
    it('lists the users of the role sent and counts every role among those the search matches', function (
        string $query,
        array $expected,
        array $counts,
    ) {
        $users = usersOfEveryRole();

        $response = listAdminUsers("?sort=name{$query}", $users['viewer'])->assertOk()->assertJsonPath('meta.total', count($expected));

        expect($response->json('data.*.id'))->toBe(array_map(fn (string $key) => $users[$key]->id, $expected))
            ->and($response->json('meta.counts'))->toEqual($counts);
    })->with(function () {
        $everyone = ['all' => 5, 'shopper' => 1, 'owner' => 2, 'admin' => 3];

        return [
            'no role' => ['', ['shopper', 'owner', 'admin', 'admin with a store', 'viewer'], $everyone],
            'shoppers' => ['&role=shopper', ['shopper'], $everyone],
            'owners, whatever their store\'s status' => ['&role=owner', ['owner', 'admin with a store'], $everyone],
            'admins' => ['&role=admin', ['admin', 'admin with a store', 'viewer'], $everyone],
            'a search and a role' => ['&q=al&role=owner', ['admin with a store'], ['all' => 2, 'shopper' => 1, 'owner' => 1, 'admin' => 1]],
            'a search that no admin matches' => ['&q=amal&role=admin', [], ['all' => 1, 'shopper' => 1, 'owner' => 0, 'admin' => 0]],
        ];
    });
});

describe('admin user list order and pages', function () {
    it('orders by the sort sent, newest first without one, and ties by id', function (string $query, array $expected) {
        $users = [
            'viewer' => listedUser('Zed Viewer', ['is_platform_admin' => true, 'created_at' => '2026-03-04 10:00:00']),
            'cyrus' => listedUser('Cyrus', ['created_at' => '2026-03-01 10:00:00']),
            'first amir' => listedUser('Amir', ['email' => 'amir.one@x.test', 'created_at' => '2026-03-02 10:00:00']),
            'bella' => listedUser('Bella', ['created_at' => '2026-03-02 10:00:00']),
            'second amir' => listedUser('Amir', ['email' => 'amir.two@x.test', 'created_at' => '2026-03-03 10:00:00']),
        ];
        // An updated row is stored after the others, so the database's own order isn't the id order.
        User::query()->whereKey($users['first amir']->id)->update(['name' => 'Amir']);

        listAdminUsers($query, $users['viewer'])
            ->assertOk()
            ->assertJsonPath('data.*.id', array_map(fn (string $key) => $users[$key]->id, $expected));
    })->with([
        'no sort' => ['', ['viewer', 'second amir', 'bella', 'first amir', 'cyrus']],
        'newest first' => ['?sort=joined-desc', ['viewer', 'second amir', 'bella', 'first amir', 'cyrus']],
        'oldest first' => ['?sort=joined', ['cyrus', 'first amir', 'bella', 'second amir', 'viewer']],
        'name' => ['?sort=name', ['first amir', 'second amir', 'bella', 'cyrus', 'viewer']],
        'name, reversed' => ['?sort=name-desc', ['viewer', 'cyrus', 'bella', 'first amir', 'second amir']],
    ]);

    it('lists everyone, 20 a page, when the parameters are empty', function () {
        listedUser('Nour Adel');

        listAdminUsers('?q=%20&role=&sort=&page=&per_page=')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 20);
    });

    it('returns 422 for a parameter it cannot use', function (string $query, string $field) {
        listAdminUsers($query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'unknown role' => ['?role=vendor', 'role'],
        'unknown sort' => ['?sort=newest', 'sort'],
        'search over 100 characters' => ['?q='.str_repeat('a', 101), 'q'],
        'search as a list' => ['?q[]=a', 'q'],
        'page 0' => ['?page=0', 'page'],
        'page size 0' => ['?per_page=0', 'per_page'],
        'page size over 50' => ['?per_page=51', 'per_page'],
    ]);
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads the user list', function () {
    it('gets real people hidden and sample people in full, and is told so', function () {
        $viewer = demoAdminViewer();
        listedUser('Omar Khaled');
        listedUser('Salma Nabil', ['is_demo' => true]);

        $response = listAdminUsers('?sort=name', $viewer)
            ->assertOk()
            ->assertJsonPath('meta.hides_people', true)
            ->assertJsonPath('meta.counts.all', 3)
            ->assertJsonPath('data.*.name', ['Demo Admin', 'Salma Nabil', 'O••• K•••'])
            ->assertJsonPath('data.*.email', ['demo-admin@x.test', 'salma-nabil@x.test', 'o•••@•••']);

        expect($response->getContent())->not->toContain('Khaled')->not->toContain('omar');
    });

    it('cannot search for a real person, so neither the list nor a count reveals one', function (string $term, array $names, array $counts) {
        $viewer = demoAdminViewer();
        $omar = listedUser('Omar Khaled', ['is_platform_admin' => true]);
        Store::factory()->for($omar, 'owner')->create();
        listedUser('Salma Nabil', ['is_demo' => true]);

        $response = listAdminUsers('?q='.urlencode($term), $viewer)->assertOk()->assertJsonPath('meta.total', count($names));

        expect($response->json('data.*.name'))->toBe($names)
            ->and($response->json('meta.counts'))->toEqual($counts);
    })->with([
        'a real name' => ['Khaled', [], ['all' => 0, 'shopper' => 0, 'owner' => 0, 'admin' => 0]],
        'a real email' => ['omar-khaled@', [], ['all' => 0, 'shopper' => 0, 'owner' => 0, 'admin' => 0]],
        'a sample name' => ['Nabil', ['Salma Nabil'], ['all' => 1, 'shopper' => 1, 'owner' => 0, 'admin' => 0]],
    ]);

    it('finds the hidden people last and by id in both name orders', function (string $sort, array $expected) {
        // The hidden three are created in neither name order.
        $users = [
            'viewer' => demoAdminViewer(),
            'mina' => listedUser('Mina'),
            'zara' => listedUser('Zara'),
            'adam' => listedUser('Adam'),
            'karim' => listedUser('Karim', ['is_demo' => true]),
            'salma' => listedUser('Salma', ['is_demo' => true]),
        ];
        User::query()->whereKey($users['mina']->id)->update(['name' => 'Mina']);

        listAdminUsers("?sort={$sort}", $users['viewer'])
            ->assertOk()
            ->assertJsonPath('data.*.id', array_map(fn (string $key) => $users[$key]->id, $expected));
    })->with([
        'name' => ['name', ['viewer', 'karim', 'salma', 'mina', 'zara', 'adam']],
        'name, reversed' => ['name-desc', ['salma', 'karim', 'viewer', 'mina', 'zara', 'adam']],
    ]);
});

describe('the admin user list is for platform admins', function () {
    it('returns 401 to a guest', function () {
        $this->getJson('/api/admin/users')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to a signed-in user who is not an admin', function (User $user) {
        listAdminUsers('', $user)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with([
        'a customer' => fn () => User::factory()->create(),
        'a seller' => fn () => Store::factory()->active()->create()->owner,
    ]);
});
