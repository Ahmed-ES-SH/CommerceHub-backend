<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/admin/payouts` (FR-010): the money recorded as paid to the stores.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

function readAdminPayouts(string $query = '', ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson('/api/admin/payouts'.$query);
}

describe('FR-010 the admin payout list', function () {
    it('lists the payouts newest first, then by id, with every field', function () {
        $store = Store::factory()->active()->create(['slug' => 'cedar', 'name' => 'Cedar Home', 'theme' => ['primary_color' => '#112233']]);
        $admin = User::factory()->platformAdmin()->create(['name' => 'Karim Samir']);
        $older = VendorPayout::factory()->create(['paid_at' => now()->subDay()]);
        $first = VendorPayout::factory()->create(['paid_at' => now()]);
        $second = VendorPayout::factory()->for($store)->for($admin, 'paidBy')->create([
            'amount_cents' => 4200, 'reference' => 'TRX-9', 'note' => 'December sales', 'paid_at' => now(),
        ]);

        $response = readAdminPayouts()->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('meta.filter_store', null);

        expect($response->json('data.*.id'))->toBe([$second->id, $first->id, $older->id]);
        expect($response->json('data.0'))->toBe([
            'id' => $second->id,
            'amount_cents' => 4200,
            'reference' => 'TRX-9',
            'note' => 'December sales',
            'is_hidden' => false,
            'paid_at' => now()->toIso8601String(),
            'store' => [
                'id' => $store->id,
                'slug' => 'cedar',
                'name' => 'Cedar Home',
                'theme' => ['primary_color' => '#112233'],
                'logo' => null,
                'initials' => 'CH',
            ],
            'paid_by' => 'Karim Samir',
        ]);
    });

    it('pages the list and keeps the query in the links', function () {
        $older = VendorPayout::factory()->create(['paid_at' => now()->subDay()]);
        VendorPayout::factory()->create();

        $response = readAdminPayouts('?per_page=1&page=2')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.*.id', [$older->id]);

        expect($response->json('links.prev'))->toContain('per_page=1');
    });

    it('rejects a parameter out of bounds with 422', function (string $query, string $field) {
        readAdminPayouts($query)->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'a page below 1' => ['?page=0', 'page'],
        'no rows a page' => ['?per_page=0', 'per_page'],
        'more than 50 rows a page' => ['?per_page=51', 'per_page'],
        'a web address over 100 characters' => ['?store='.str_repeat('a', 101), 'store'],
    ]);

    it('runs the same number of queries for one payout as for three', function () {
        $admin = User::factory()->platformAdmin()->create();
        $queriesToRead = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            readAdminPayouts('', $admin)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        VendorPayout::factory()->create();
        $forOne = $queriesToRead();

        VendorPayout::factory()->count(2)->create();

        expect($queriesToRead())->toBe($forOne);
    });

    it('names nobody when the account that recorded the payout is gone', function () {
        VendorPayout::factory()->create(['paid_by' => null]);

        readAdminPayouts()->assertOk()->assertJsonPath('data.0.paid_by', null);
    });
});

describe('admin payout list store filter', function () {
    it('lists only the payouts of the store that has the web address', function () {
        $cedar = Store::factory()->active()->create(['slug' => 'cedar']);
        $payout = VendorPayout::factory()->for($cedar)->create();
        VendorPayout::factory()->create();

        readAdminPayouts('?store=cedar')->assertOk()
            ->assertJsonPath('data.*.id', [$payout->id])
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.filter_store.id', $cedar->id);
    });

    it('names the filtered store when it has no payouts', function () {
        $cedar = Store::factory()->active()->create(['slug' => 'cedar']);
        VendorPayout::factory()->create();

        readAdminPayouts('?store=cedar')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.filter_store.id', $cedar->id);
    });

    it('matches nothing and names no store for an unknown web address', function () {
        VendorPayout::factory()->create();

        readAdminPayouts('?store=nobody')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.filter_store', null);
    });

    it('treats an empty parameter as not sent', function () {
        VendorPayout::factory()->create();

        readAdminPayouts('?store=&page=&per_page=')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.filter_store', null);
    });
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads the payouts', function () {
    it('hides the reference and the note, whether or not they were written', function (?string $text) {
        VendorPayout::factory()->create(['reference' => $text, 'note' => $text]);

        readAdminPayouts('', User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())->assertOk()
            ->assertJsonPath('data.0.reference', null)
            ->assertJsonPath('data.0.note', null)
            ->assertJsonPath('data.0.is_hidden', true);
    })->with(['written' => 'Bank of Omar 4411', 'nothing written' => null]);

    it('hides the name of a real admin and shows a seeded one', function () {
        VendorPayout::factory()->for(User::factory()->platformAdmin()->demo()->create(['name' => 'Salma Nabil']), 'paidBy')
            ->create(['paid_at' => now()->subDay()]);
        VendorPayout::factory()->for(User::factory()->platformAdmin()->create(['name' => 'Omar Khaled']), 'paidBy')->create();

        $response = readAdminPayouts('', User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())->assertOk();

        expect($response->json('data.*.paid_by'))->toBe(['O••• K•••', 'Salma Nabil']);
    });
});

describe('admin payout list access', function () {
    it('returns 401 to a guest', function () {
        $this->getJson('/api/admin/payouts')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to a seller', function () {
        $seller = Store::factory()->active()->create()->owner;

        readAdminPayouts('', $seller)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    });
});
