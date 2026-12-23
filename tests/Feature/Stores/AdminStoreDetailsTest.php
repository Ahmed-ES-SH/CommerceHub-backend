<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

function showAdminStore(Store $store, ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson("/api/admin/stores/{$store->id}");
}

/**
 * Writes one history entry a minute after the previous one, so the newest is the last written.
 */
function recordStoreChange(
    Store $store,
    ?StoreStatus $from,
    StoreStatus $to,
    ?User $actor = null,
    StoreActorType $actorType = StoreActorType::System,
    ?string $reason = null,
): StoreStatusChange {
    test()->travel(1)->minutes();

    return StoreStatusChange::factory()->for($store)->create([
        'from_status' => $from,
        'to_status' => $to,
        'actor_type' => $actorType,
        'actor_id' => $actor?->id,
        'reason' => $reason,
    ]);
}

describe('PRD §4.4 the admin store details', function () {
    it('sends the list fields with the owner, the review state and nothing else', function () {
        $this->travelTo('2026-03-10 12:00:00');
        $owner = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);
        $store = Store::factory()->for($owner, 'owner')->rejected()->create(['rejection_reason' => 'Add a description']);
        recordStoreChange($store, StoreStatus::Pending, StoreStatus::Rejected);

        $response = showAdminStore($store)
            ->assertOk()
            ->assertJsonPath('data.owner', ['id' => $owner->id, 'name' => 'Omar Khaled', 'email' => 'omar@example.com', 'is_hidden' => false])
            ->assertJsonPath('data.owner_name', 'Omar Khaled')
            ->assertJsonPath('data.updated_at', '2026-03-10T12:00:00+00:00')
            ->assertJsonPath('data.rejection_reason', 'Add a description')
            ->assertJsonPath('data.last_change', ['from' => 'pending', 'to' => 'rejected', 'at' => '2026-03-10T12:01:00+00:00']);

        expect(array_keys($response->json('data')))->toEqualCanonicalizing([
            'id', 'slug', 'name', 'description', 'logo', 'initials', 'theme', 'status', 'submitted_at',
            'owner_name', 'sent_again', 'last_change', 'owner', 'updated_at', 'rejection_reason',
            'ever_approved', 'counts', 'history', 'balance', 'window_photos',
        ]);
    });

    it('lists the history newest first with who made each change', function () {
        $this->travelTo('2026-03-10 12:00:00');
        $owner = User::factory()->create(['name' => 'Omar Khaled']);
        $reviewer = User::factory()->platformAdmin()->create(['name' => 'Rana Samir']);
        $formerAdmin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->for($owner, 'owner')->active()->create();
        $opened = recordStoreChange($store, null, StoreStatus::Pending, $owner, StoreActorType::Vendor);
        $rejected = recordStoreChange($store, StoreStatus::Pending, StoreStatus::Rejected, $reviewer, StoreActorType::Admin, 'Add a description');
        $resent = recordStoreChange($store, StoreStatus::Rejected, StoreStatus::Pending);
        $approved = recordStoreChange($store, StoreStatus::Pending, StoreStatus::Active, $formerAdmin, StoreActorType::Admin);
        $formerAdmin->delete();

        $history = showAdminStore($store)->assertOk()->json('data.history');

        expect($history)->toEqual([
            ['id' => $approved->id, 'from' => 'pending', 'to' => 'active', 'reason' => null, 'at' => '2026-03-10T12:04:00+00:00', 'actor' => ['kind' => 'admin', 'name' => null]],
            ['id' => $resent->id, 'from' => 'rejected', 'to' => 'pending', 'reason' => null, 'at' => '2026-03-10T12:03:00+00:00', 'actor' => ['kind' => 'system', 'name' => null]],
            ['id' => $rejected->id, 'from' => 'pending', 'to' => 'rejected', 'reason' => 'Add a description', 'at' => '2026-03-10T12:02:00+00:00', 'actor' => ['kind' => 'admin', 'name' => 'Rana Samir']],
            ['id' => $opened->id, 'from' => null, 'to' => 'pending', 'reason' => null, 'at' => '2026-03-10T12:01:00+00:00', 'actor' => ['kind' => 'vendor', 'name' => 'Omar Khaled']],
        ]);
    });

    it('says whether the store was ever approved', function (array $transitions, bool $everApproved) {
        $store = Store::factory()->create();
        foreach ($transitions as [$from, $to]) {
            recordStoreChange($store, $from, $to);
        }

        showAdminStore($store)->assertOk()->assertJsonPath('data.ever_approved', $everApproved);
    })->with([
        'only sent and rejected' => [[[null, StoreStatus::Pending], [StoreStatus::Pending, StoreStatus::Rejected]], false],
        'suspended after an approval' => [[[StoreStatus::Pending, StoreStatus::Active], [StoreStatus::Active, StoreStatus::Suspended]], true],
    ]);

    it('counts every product and order of the store and only its active subscribers', function () {
        $store = Store::factory()->active()->create();
        Product::factory()->for($store)->active()->create();
        Product::factory()->for($store)->archived()->create();
        Order::factory()->for($store)->paid()->create();
        Order::factory()->for($store)->expired()->count(2)->create();
        NewsletterSubscriber::factory()->for($store)->count(4)->create();
        NewsletterSubscriber::factory()->for($store)->create(['unsubscribed_at' => now()]);
        // Another store's records, which must not be counted.
        Product::factory()->create();
        Order::factory()->create();
        NewsletterSubscriber::factory()->create();

        showAdminStore($store)->assertOk()->assertJsonPath('data.counts', ['products' => 2, 'orders' => 3, 'subscribers' => 4]);
    });

    it('sends the balance with the sum of the payouts', function () {
        $store = Store::factory()->active()->create();
        VendorLedgerEntry::factory()->saleCredit(Order::factory()->for($store)->paid()->create())->available()->create();
        VendorLedgerEntry::factory()->saleCredit(Order::factory()->for($store)->paid()->create())->pending()->create();
        foreach ([3000, 2000] as $amount) {
            $payout = VendorPayout::factory()->for($store)->create(['amount_cents' => $amount]);
            VendorLedgerEntry::factory()->payoutDebit($payout)->create();
        }
        VendorPayout::factory()->create();

        showAdminStore($store)->assertOk()
            ->assertJsonPath('data.balance', ['available_cents' => 5000, 'pending_cents' => 10000, 'paid_out_cents' => 5000]);
    });

    it('shows the first photo of up to three active products, newest product first', function () {
        $store = Store::factory()->pending()->create();
        $productWithPhotos = function (Product $product): string {
            ProductImage::factory()->for($product)->create(['sort_order' => 1]);

            return ProductImage::factory()->for($product)->create(['sort_order' => 0])->object_key;
        };
        $keys = collect(range(1, 4))->map(fn () => $productWithPhotos(Product::factory()->for($store)->active()->create()));
        Product::factory()->for($store)->active()->create();
        $productWithPhotos(Product::factory()->for($store)->create());
        $productWithPhotos(Product::factory()->active()->create());

        showAdminStore($store)->assertOk()
            ->assertJsonPath('data.window_photos.*.key', [$keys[3], $keys[2], $keys[1]])
            ->assertJsonStructure(['data' => ['window_photos' => [['key', 'urls' => ['400', '800', '1600'], 'width', 'height', 'alt_text', 'sort_order']]]]);
    });

    it('sends no window photos when no active product has one', function () {
        $store = Store::factory()->create();
        ProductImage::factory()->for(Product::factory()->for($store))->create();

        showAdminStore($store)->assertOk()->assertJsonPath('data.window_photos', []);
    });

    it('returns 404 for a store that does not exist', function () {
        $this->actingAs(User::factory()->platformAdmin()->create())
            ->getJson('/api/admin/stores/999999')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('runs as many queries for a busy store as for a new one', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->active()->create();
        $addActivity = function () use ($store): void {
            $reviewer = User::factory()->platformAdmin()->create();
            recordStoreChange($store, StoreStatus::Pending, StoreStatus::Active, $reviewer, StoreActorType::Admin);
            ProductImage::factory()->for(Product::factory()->for($store)->active())->create();
            VendorPayout::factory()->for($store)->create();
        };
        $countQueries = function () use ($store, $admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            showAdminStore($store, $admin)->assertOk();

            return count(DB::getQueryLog());
        };
        $addActivity();
        $forOne = $countQueries();

        foreach (range(1, 4) as $time) {
            $addActivity();
        }

        expect($countQueries())->toBe($forOne);
    });
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads a store', function () {
    it('gets the owner and the people in the history hidden when they are real', function () {
        $owner = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);
        $realAdmin = User::factory()->platformAdmin()->create(['name' => 'Rana Samir']);
        $sampleAdmin = User::factory()->platformAdmin()->demo()->create(['name' => 'Salma Nabil']);
        $store = Store::factory()->for($owner, 'owner')->active()->create(['name' => 'Alpha', 'description' => 'Pots']);
        recordStoreChange($store, null, StoreStatus::Pending, $owner, StoreActorType::Vendor);
        recordStoreChange($store, StoreStatus::Pending, StoreStatus::Rejected, $realAdmin, StoreActorType::Admin);
        recordStoreChange($store, StoreStatus::Pending, StoreStatus::Active, $sampleAdmin, StoreActorType::Admin);

        $response = showAdminStore($store, User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('data.owner', ['id' => $owner->id, 'name' => 'O••• K•••', 'email' => 'o•••@•••', 'is_hidden' => true])
            ->assertJsonPath('data.owner_name', 'O••• K•••')
            ->assertJsonPath('data.history.*.actor.name', ['Salma Nabil', 'R••• S•••', 'O••• K•••']);

        expect($response->getContent())->not->toContain('omar@example.com', 'Khaled', 'Samir');
    });

    it('gets a sample owner in full', function () {
        $owner = User::factory()->demo()->create(['name' => 'Salma Nabil', 'email' => 'salma@example.com']);
        $store = Store::factory()->for($owner, 'owner')->create();

        showAdminStore($store, User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('data.owner', ['id' => $owner->id, 'name' => 'Salma Nabil', 'email' => 'salma@example.com', 'is_hidden' => false]);
    });
});

describe('the admin store details are for platform admins', function () {
    it('returns 401 to a guest', function () {
        $store = Store::factory()->create();

        $this->getJson("/api/admin/stores/{$store->id}")->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to a signed-in user who is not an admin', function (bool $ownsTheStore) {
        $user = User::factory()->create();
        $store = $ownsTheStore ? Store::factory()->for($user, 'owner')->create() : Store::factory()->create();

        showAdminStore($store, $user)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with(['a customer' => false, 'the store\'s own vendor' => true]);
});
