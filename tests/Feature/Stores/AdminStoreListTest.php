<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

function listAdminStores(string $query = '', ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson('/api/admin/stores'.$query);
}

/**
 * A store whose searchable texts are all set, so a generated one can't match a search by chance.
 *
 * @param  array<string, mixed>  $attributes
 */
function searchableStore(string $name, string $slug, string $ownerName = 'Nour Adel', array $attributes = []): Store
{
    return Store::factory()
        ->for(User::factory()->state(['name' => $ownerName]), 'owner')
        ->create(['name' => $name, 'slug' => $slug, ...$attributes]);
}

describe('US-STORE-02 AC1 the admin store list', function () {
    it('lists every store from A to Z when a parameter is empty or absent', function (string $query) {
        Store::factory()->active()->create(['name' => 'Cedar']);
        Store::factory()->rejected()->create(['name' => 'Apple']);
        Store::factory()->pending()->create(['name' => 'Birch']);

        listAdminStores($query)
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Apple', 'Birch', 'Cedar'])
            ->assertJsonPath('meta.per_page', 20);
    })->with([
        'no parameters' => '',
        'empty parameters' => '?status=&q=&sort=&page=&per_page=',
        'a blank search' => '?q=%20%20',
    ]);

    it('lists only the stores with the status sent', function (StoreStatus $status) {
        foreach (StoreStatus::cases() as $case) {
            Store::factory()->{$case->value}()->create(['name' => "A {$case->value} one"]);
        }

        listAdminStores("?status={$status->value}")
            ->assertOk()
            ->assertJsonPath('data.*.status', [$status->value])
            ->assertJsonPath('meta.total', 1);
    })->with(StoreStatus::cases());

    it('lists the waiting stores with the oldest submission first', function () {
        Store::factory()->pending()->create(['name' => 'Apple', 'submitted_at' => now()->subDay()]);
        Store::factory()->pending()->create(['name' => 'Cedar', 'submitted_at' => now()->subDays(3)]);
        Store::factory()->pending()->create(['name' => 'Birch', 'submitted_at' => now()->subDays(2)]);

        listAdminStores('?status=pending')->assertOk()->assertJsonPath('data.*.name', ['Cedar', 'Birch', 'Apple']);
    });

    it('orders by the sort sent, also for the waiting stores', function (string $sort, array $names) {
        $lastChangedDaysAgo = ['Apple' => 2, 'Birch' => 3, 'Cedar' => 1, 'Dune' => null];
        foreach ($lastChangedDaysAgo as $name => $days) {
            $store = Store::factory()->pending()->create(['name' => $name]);

            if ($days !== null) {
                StoreStatusChange::factory()->for($store)->create(['created_at' => now()->subDays($days)]);
                StoreStatusChange::factory()->for($store)->create(['created_at' => now()->subDays(10)]);
            }
        }

        listAdminStores("?status=pending&sort={$sort}")->assertOk()->assertJsonPath('data.*.name', $names);
    })->with([
        'name' => ['name', ['Apple', 'Birch', 'Cedar', 'Dune']],
        'name, reversed' => ['name-desc', ['Dune', 'Cedar', 'Birch', 'Apple']],
        'oldest change first, none last' => ['change', ['Birch', 'Apple', 'Cedar', 'Dune']],
        'newest change first, none last' => ['change-desc', ['Cedar', 'Apple', 'Birch', 'Dune']],
    ]);

    it('lists stores that tie by id across pages', function (string $query) {
        $this->freezeSecond();
        $ids = Store::factory()->pending()->count(3)->create(['name' => 'Twin'])->pluck('id')->all();
        // An updated row is stored after the others, so the database's own order isn't the id order.
        Store::query()->whereKey($ids[0])->update(['description' => 'Rewritten']);
        $admin = User::factory()->platformAdmin()->create();

        $listed = collect([1, 2, 3])->map(
            fn (int $page) => listAdminStores("?per_page=1&page={$page}{$query}", $admin)->json('data.0.id'),
        );

        expect($listed->all())->toBe($ids);
    })->with([
        'by name' => '',
        'by name, reversed' => '&sort=name-desc',
        'by submission' => '&status=pending',
        'by last change' => '&sort=change-desc',
    ]);

    it('answers 20 stores a page unless another size is sent', function () {
        Store::factory()->count(21)->create();
        $admin = User::factory()->platformAdmin()->create();

        listAdminStores('', $admin)
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.total', 21)
            ->assertJsonPath('meta.last_page', 2);
        listAdminStores('?page=2', $admin)->assertJsonCount(1, 'data');
        listAdminStores('?page=3', $admin)->assertOk()->assertJsonCount(0, 'data');
        listAdminStores('?per_page=50', $admin)->assertOk()->assertJsonCount(21, 'data');
    });

    it('returns 422 for a parameter it cannot use', function (string $query, string $field) {
        listAdminStores($query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'unknown status' => ['?status=closed', 'status'],
        'unknown sort' => ['?sort=price', 'sort'],
        'search over 100 characters' => ['?q='.str_repeat('a', 101), 'q'],
        'search as a list' => ['?q[]=a', 'q'],
        'page 0' => ['?page=0', 'page'],
        'page size 0' => ['?per_page=0', 'per_page'],
        'page size over 50' => ['?per_page=51', 'per_page'],
    ]);
});

describe('US-STORE-02 the admin store search', function () {
    it('finds a store by part of its name, web address or owner name, ignoring case', function (string $term) {
        searchableStore('Copper Kettle', 'brass-pots', 'Omar Khaled');
        searchableStore('Moss', 'moss');

        listAdminStores('?q='.urlencode($term))->assertOk()->assertJsonPath('data.*.name', ['Copper Kettle']);
    })->with([
        'name' => 'PER ket',
        'web address' => 'Rass-Po',
        'owner name' => 'khal',
    ]);

    it('takes the characters LIKE treats as wildcards as plain text', function (string $character) {
        searchableStore("Has {$character} mark", 'marked');
        searchableStore('Plain', 'plain');

        listAdminStores('?q='.urlencode($character))->assertOk()->assertJsonPath('data.*.slug', ['marked']);
    })->with(['percent' => '%', 'underscore' => '_', 'backslash' => '\\']);

    it('finds Arabic names', function (string $term) {
        searchableStore('متجر النخيل', 'palm', 'سارة الأحمد');
        searchableStore('Moss', 'moss');

        listAdminStores('?q='.urlencode($term))->assertOk()->assertJsonPath('data.*.slug', ['palm']);
    })->with(['store name' => 'النخيل', 'owner name' => 'الأحمد']);

    it('counts the stores of each status that match the search, whatever status is listed', function () {
        searchableStore('Tea One', 'one', attributes: ['status' => StoreStatus::Pending]);
        searchableStore('Tea Two', 'two', attributes: ['status' => StoreStatus::Pending]);
        searchableStore('Tea Three', 'three', attributes: ['status' => StoreStatus::Active, 'reviewed_at' => now()]);
        searchableStore('Moss', 'moss', attributes: ['status' => StoreStatus::Pending]);

        $response = listAdminStores('?q=tea&status=pending&per_page=1')->assertOk()->assertJsonPath('meta.total', 2);

        expect($response->json('meta.counts'))->toEqual(['all' => 3, 'pending' => 2, 'active' => 1, 'rejected' => 0, 'suspended' => 0]);
    });
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads the store list', function () {
    it('gets the names of real owners hidden and those of sample owners in full', function () {
        searchableStore('Alpha', 'alpha', 'Omar Khaled');
        Store::factory()
            ->for(User::factory()->demo()->state(['name' => 'Salma Nabil']), 'owner')
            ->create(['name' => 'Beta']);

        listAdminStores('', User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('data.*.owner_name', ['O••• K•••', 'Salma Nabil']);
    });

    it('cannot search for a real owner, so neither the list nor a count reveals one', function (string $term, array $slugs) {
        searchableStore('Alpha', 'alpha', 'Omar Khaled');
        Store::factory()
            ->for(User::factory()->demo()->state(['name' => 'Salma Nabil']), 'owner')
            ->create(['name' => 'Beta', 'slug' => 'beta']);

        listAdminStores('?q='.urlencode($term), User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('data.*.slug', $slugs)
            ->assertJsonPath('meta.counts.all', count($slugs));
    })->with([
        'real owner name' => ['Khaled', []],
        'sample owner name' => ['Nabil', ['beta']],
        'name of a real owner\'s store' => ['Alpha', ['alpha']],
    ]);
});

describe('US-STORE-02 a store in the admin list', function () {
    it('carries what the list shows and no email', function () {
        config(['commerce.image.disk' => 'images']);
        Storage::fake('images');
        $this->travelTo('2026-03-10 12:00:00');
        $owner = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);
        $store = Store::factory()->for($owner, 'owner')->active()->create([
            'name' => 'Copper Kettle',
            'slug' => 'copper-kettle',
            'description' => 'Pots and pans',
            'theme' => ['primary_color' => '#1f6feb', 'font' => 'fredoka'],
            'logo_object_key' => 'stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70',
        ]);
        // Written out of order: the newest is the latest moment, and then the highest id.
        foreach ([
            [null, StoreStatus::Pending, now()->subDays(3)],
            [StoreStatus::Pending, StoreStatus::Active, now()->subDay()],
            [StoreStatus::Active, StoreStatus::Suspended, now()->subDay()],
            [StoreStatus::Suspended, StoreStatus::Active, now()->subDays(2)],
        ] as [$from, $to, $at]) {
            StoreStatusChange::factory()->for($store)->create(['from_status' => $from, 'to_status' => $to, 'created_at' => $at]);
        }

        $response = listAdminStores()->assertOk();

        expect($response->json('data.0'))->toEqual([
            'id' => $store->id,
            'slug' => 'copper-kettle',
            'name' => 'Copper Kettle',
            'description' => 'Pots and pans',
            'logo' => ['urls' => [
                '128' => Storage::disk('images')->url('stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70_128.webp'),
                '512' => Storage::disk('images')->url('stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70_512.webp'),
            ]],
            'initials' => 'CK',
            'theme' => ['primary_color' => '#1f6feb', 'font' => 'fredoka'],
            'status' => 'active',
            'submitted_at' => '2026-03-10T12:00:00+00:00',
            'owner_name' => 'Omar Khaled',
            'sent_again' => false,
            'last_change' => ['from' => 'active', 'to' => 'suspended', 'at' => '2026-03-09T12:00:00+00:00'],
        ])->and($response->getContent())->not->toContain('omar@example.com');
    });

    it('sends null and an empty theme for what a new store does not have', function () {
        Store::factory()->create(['description' => null]);

        $response = listAdminStores()
            ->assertOk()
            ->assertJsonPath('data.0.description', null)
            ->assertJsonPath('data.0.logo', null)
            ->assertJsonPath('data.0.last_change', null)
            ->assertJsonPath('data.0.sent_again', false);

        expect($response->getContent())->toContain('"theme":{}');
    });

    it('marks a store as sent again only after it was rejected and resubmitted', function (array $transitions, bool $sentAgain) {
        $store = Store::factory()->create();
        foreach ($transitions as [$from, $to]) {
            StoreStatusChange::factory()->for($store)->create(['from_status' => $from, 'to_status' => $to]);
        }

        listAdminStores()->assertOk()->assertJsonPath('data.0.sent_again', $sentAgain);
    })->with([
        'rejected, not sent again' => [[[null, StoreStatus::Pending], [StoreStatus::Pending, StoreStatus::Rejected]], false],
        'resubmitted' => [[[StoreStatus::Pending, StoreStatus::Rejected], [StoreStatus::Rejected, StoreStatus::Pending]], true],
        'approved after a resubmission' => [[[StoreStatus::Rejected, StoreStatus::Pending], [StoreStatus::Pending, StoreStatus::Active]], true],
        'suspended, never rejected' => [[[StoreStatus::Pending, StoreStatus::Active], [StoreStatus::Active, StoreStatus::Suspended]], false],
    ]);

    it('runs as many queries for 12 stores as for 2', function () {
        $admin = User::factory()->platformAdmin()->create();
        $countQueries = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            listAdminStores('?sort=change', $admin)->assertOk();

            return count(DB::getQueryLog());
        };
        Store::factory()->count(2)->has(StoreStatusChange::factory(), 'statusChanges')->create();
        $forTwo = $countQueries();

        Store::factory()->count(10)->has(StoreStatusChange::factory(), 'statusChanges')->create();

        expect($countQueries())->toBe($forTwo);
    });
});

describe('the admin store list is for platform admins', function () {
    it('returns 401 to a guest', function () {
        $this->getJson('/api/admin/stores')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to a signed-in user who is not an admin', function (bool $ownsAStore) {
        $user = User::factory()->create();
        if ($ownsAStore) {
            Store::factory()->for($user, 'owner')->create();
        }

        listAdminStores('', $user)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with(['a customer' => false, 'a vendor' => true]);
});
