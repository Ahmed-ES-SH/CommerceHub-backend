<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Actions\UpdateStoreDetails;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('US-STORE-03 FR-006 vendor store', function () {
    it('returns exactly the vendor store contract keys', function () {
        $store = Store::factory()->pending()->create();
        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/store')->assertOk();

        expect(array_keys($response->json('data')))->toBe([
            'id', 'slug', 'name', 'description', 'status', 'rejection_reason', 'submitted_at', 'reviewed_at',
            'logo', 'initials', 'theme', 'can_sell', 'is_writable',
            'status_reason', 'has_history', 'product_count', 'resubmit_available_at',
        ]);
    });

    it('updates details in the database and queues both revalidations', function () {
        Queue::fake([RevalidateStorefront::class]);
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Changed', 'description' => 'New description'])->assertOk()
            ->assertJsonPath('data.name', 'Changed');

        $this->assertDatabaseHas('stores', ['id' => $store->id, 'name' => 'Changed', 'description' => 'New description']);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home');
    });

    it('does not queue revalidations when details are unchanged', function () {
        Queue::fake([RevalidateStorefront::class]);
        $store = Store::factory()->pending()->create(['name' => 'Same', 'description' => 'Same description']);

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Same', 'description' => 'Same description'])->assertOk();

        Queue::assertNothingPushed();
    });

    it('updates a store that is pending and one that is rejected', function (string $state) {
        $store = Store::factory()->{$state}()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Changed'])->assertOk()
            ->assertJsonPath('data.name', 'Changed');

        expect($store->fresh()->name)->toBe('Changed');
    })->with(['pending', 'rejected']);

    it('leaves the description alone when only the name is sent', function () {
        $store = Store::factory()->pending()->create(['description' => 'Original description']);

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Changed'])->assertOk()
            ->assertJsonPath('data.name', 'Changed')
            ->assertJsonPath('data.description', 'Original description');

        expect($store->fresh()->description)->toBe('Original description');
    });

    it('ignores a slug sent with the update', function () {
        $store = Store::factory()->pending()->create();
        $originalSlug = $store->slug;

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', [
            'name' => 'Changed',
            'slug' => 'another-slug',
        ])->assertOk();

        expect($store->fresh()->slug)->toBe($originalSlug);
    });

    it('validates update fields', function () {
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => str_repeat('x', 21)])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
    });

    it('rejects a description that is empty or null', function (mixed $description) {
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['description' => $description])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('description');
    })->with([
        'null' => [null],
        'blank' => ['   '],
    ]);

    it('rejects a name that is empty or null', function (mixed $name) {
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => $name])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
    })->with([
        'null' => [null],
        'blank' => ['   '],
    ]);

    it('rejects a description longer than the store limit', function () {
        $store = Store::factory()->pending()->create();
        $description = str_repeat('متجِر', 400).'أ';

        expect(mb_strlen($description))->toBe(2001);

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['description' => $description])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('description');
    });

    it('returns status history newest first', function () {
        $store = Store::factory()->rejected()->create();
        StoreStatusChange::factory()->create([
            'store_id' => $store->id,
            'from_status' => 'pending',
            'to_status' => 'rejected',
            'actor_type' => 'admin',
            'created_at' => now()->subMinute(),
        ]);
        StoreStatusChange::factory()->create([
            'store_id' => $store->id,
            'from_status' => 'rejected',
            'to_status' => 'pending',
            'actor_type' => 'vendor',
            'created_at' => now(),
        ]);

        $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/store/history')->assertOk()
            ->assertJsonPath('data.0.from', 'rejected')
            ->assertJsonPath('data.0.to', 'pending')
            ->assertJsonStructure(['data' => [['from', 'to', 'actor_type', 'reason', 'at']]]);
    });

    it('forbids a user without a store from the vendor endpoint', function () {
        $this->actingAs(User::factory()->create())->getJson('/api/vendor/store')->assertForbidden();
    });

    it('blocks mutations to suspended stores', function () {
        $store = Store::factory()->suspended()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Nope'])->assertForbidden()
            ->assertJsonPath('code', 'STORE_NOT_WRITABLE');
    });
});

describe('US-PAGE-02 color and typeface', function () {
    it('replaces the saved colors and typeface, keeps the bag and queues both revalidations', function () {
        Queue::fake([RevalidateStorefront::class]);
        $bag = ['handle' => 'tote', 'width' => 160, 'height' => 190];
        $store = Store::factory()->pending()->create(['theme' => [
            'primary_color' => '#7c2a0d', 'on_color' => '#ffffff', 'text_color' => '#7c2a0d',
            'tint_color' => '#f7e3da', 'face' => 'courier-prime', 'bag' => $bag,
        ]]);

        $this->actingAs($store->owner)->patchJson('/api/vendor/store', [
            'theme' => ['primary_color' => '#AABBCC', 'font' => 'silkscreen', 'tint_color' => '#000000'],
        ])->assertOk()
            ->assertJsonPath('data.theme.primary_color', '#aabbcc');

        expect($store->fresh()->theme)->toEqual(['primary_color' => '#aabbcc', 'font' => 'silkscreen', 'bag' => $bag]);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home');
    });

    it('writes and queues nothing when the theme and texts are unchanged', function () {
        Queue::fake([RevalidateStorefront::class]);
        $store = Store::factory()->pending()->create([
            'name' => 'Same',
            'description' => 'Same description',
            'theme' => ['primary_color' => '#aabbcc', 'font' => 'fredoka', 'bag' => ['handle' => 'rope']],
        ]);
        $savedAt = $store->fresh()->updated_at;
        $this->travel(1)->hours();

        $this->actingAs($store->owner)->patchJson('/api/vendor/store', [
            'name' => 'Same',
            'description' => 'Same description',
            'theme' => ['font' => 'fredoka', 'primary_color' => '#AABBCC'],
        ])->assertOk();

        expect($store->fresh()->updated_at)->toEqual($savedAt);
        Queue::assertNothingPushed();
    });

    it('works out the new theme from the row as it is now, not as the request first read it', function () {
        $store = Store::factory()->pending()->create(['theme' => []]);
        Store::query()->findOrFail($store->id)->update(['theme' => ['bag' => ['handle' => 'box']]]);

        app(UpdateStoreDetails::class)->handle($store, ['theme' => ['primary_color' => '#aabbcc', 'font' => 'fredoka']]);

        expect($store->fresh()->theme)->toEqual(['primary_color' => '#aabbcc', 'font' => 'fredoka', 'bag' => ['handle' => 'box']]);
    });

    it('accepts each built-in typeface when COMMERCE_FONTS is blank', function (string $font) {
        $store = Store::factory()->pending()->create();

        $this->actingAs($store->owner)->patchJson('/api/vendor/store', [
            'theme' => ['primary_color' => '#aabbcc', 'font' => $font],
        ])->assertOk()
            ->assertJsonPath('data.theme.font', $font);
    })->with(['zilla-slab', 'young-serif', 'big-shoulders', 'courier-prime', 'silkscreen', 'fredoka']);

    it('answers 422 and keeps the saved theme for an incomplete or badly written one', function (mixed $theme, string $errorKey) {
        $store = Store::factory()->pending()->create(['theme' => ['primary_color' => '#111111', 'font' => 'fredoka']]);

        $this->actingAs($store->owner)->patchJson('/api/vendor/store', ['theme' => $theme])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($errorKey);

        expect($store->fresh()->theme)->toEqual(['primary_color' => '#111111', 'font' => 'fredoka']);
    })->with([
        'null' => [null, 'theme'],
        'empty' => [[], 'theme'],
        'not an object' => ['fredoka', 'theme'],
        'no color' => [['font' => 'fredoka'], 'theme.primary_color'],
        'no typeface' => [['primary_color' => '#aabbcc'], 'theme.font'],
        'a short color' => [['primary_color' => '#abc', 'font' => 'fredoka'], 'theme.primary_color'],
        'a color name' => [['primary_color' => 'red', 'font' => 'fredoka'], 'theme.primary_color'],
        'a color with a wrong digit' => [['primary_color' => '#aabbcg', 'font' => 'fredoka'], 'theme.primary_color'],
        'a color with alpha' => [['primary_color' => '#aabbccdd', 'font' => 'fredoka'], 'theme.primary_color'],
        'an unknown typeface' => [['primary_color' => '#aabbcc', 'font' => 'comic-sans'], 'theme.font'],
    ]);
});

describe('US-STORE-03 what the store settings need', function () {
    it('gives no status reason unless the store is rejected or suspended', function (string $state) {
        $store = Store::factory()->{$state}()->create();
        StoreStatusChange::factory()->for($store)->create([
            'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'An old suspension.',
        ]);

        $this->actingAs($store->owner)->getJson('/api/vendor/store')
            ->assertOk()
            ->assertJsonPath('data.status_reason', null);
    })->with(['pending', 'active']);

    it('gives the rejection reason of a rejected store', function () {
        $store = Store::factory()->rejected()->create(['rejection_reason' => 'Add a description.']);

        $this->actingAs($store->owner)->getJson('/api/vendor/store')
            ->assertOk()
            ->assertJsonPath('data.status_reason', 'Add a description.');
    });

    it('gives the reason of the latest suspension of a suspended store', function () {
        $store = Store::factory()->suspended()->create();
        StoreStatusChange::factory()->for($store)->create([
            'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'The latest suspension.', 'created_at' => now()->subDay(),
        ]);
        StoreStatusChange::factory()->for($store)->create([
            'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'An earlier one.', 'created_at' => now()->subWeek(),
        ]);

        $this->actingAs($store->owner)->getJson('/api/vendor/store')
            ->assertOk()
            ->assertJsonPath('data.status_reason', 'The latest suspension.');
    });

    it('reports history for a store with an order, expired ones too, or a payout', function (Closure $record) {
        $store = Store::factory()->active()->create();
        $record($store);

        $this->actingAs($store->owner)->getJson('/api/vendor/store')
            ->assertOk()
            ->assertJsonPath('data.has_history', true);
    })->with([
        'a paid order' => [fn (Store $store) => Order::factory()->paid()->for($store)->create()],
        'an expired order' => [fn (Store $store) => Order::factory()->expired()->for($store)->create()],
        'a payout' => [fn (Store $store) => VendorPayout::factory()->for($store)->create()],
    ]);

    it('reports no history when only another store has some', function () {
        Order::factory()->paid()->create();
        $store = Store::factory()->active()->create();

        $this->actingAs($store->owner)->getJson('/api/vendor/store')
            ->assertOk()
            ->assertJsonPath('data.has_history', false);
    });

    it('counts all of the store products whatever their status', function () {
        $store = Store::factory()->active()->create();
        Product::factory()->for($store)->create();
        Product::factory()->for($store)->active()->create();
        Product::factory()->for($store)->archived()->create();
        Product::factory()->create();

        $this->actingAs($store->owner)->getJson('/api/vendor/store')
            ->assertOk()
            ->assertJsonPath('data.product_count', 3);
    });
});
