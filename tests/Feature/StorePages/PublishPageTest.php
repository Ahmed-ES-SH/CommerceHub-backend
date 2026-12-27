<?php

use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

function publishPage(Store $store, mixed $versionSeen): TestResponse
{
    return test()->actingAs($store->owner)->postJson('/api/vendor/page/publish', ['draft_version_seen' => $versionSeen]);
}

beforeEach(function () {
    Queue::fake();

    $this->store = Store::factory()->sellable()->create();
});

describe('US-PAGE-01 AC3 publishing', function () {
    it('makes the draft the page that shoppers see and refreshes this store only', function () {
        $draft = [pageSection('banner', ['text' => 'New'])];
        StorePage::factory()->for($this->store)->create([
            'draft_sections' => $draft,
            'published_sections' => [pageSection('banner', ['text' => 'Old'])],
            'published_at' => '2026-12-01 09:00:00',
            'draft_version' => 3,
            'draft_saved_at' => '2026-12-20 09:00:00',
        ]);
        $this->travelTo('2026-12-27 10:00:00');

        publishPage($this->store, 3)
            ->assertOk()
            ->assertJsonPath('data.published_sections.0.props.text', 'New')
            ->assertJsonPath('data.published_at', '2026-12-27T10:00:00+00:00')
            ->assertJsonPath('data.draft_version', 3)
            ->assertJsonPath('data.draft_saved_at', '2026-12-20T09:00:00+00:00')
            ->assertJsonMissingPath('data.goods');

        expect($this->getJson("/api/stores/{$this->store->slug}")->assertOk()->json('data.page.sections'))->toEqual($draft);
        Queue::assertPushed(RevalidateStorefront::class, 1);
        Queue::assertPushed(fn (RevalidateStorefront $job) => $job->tags === ["store:{$this->store->id}"]);
    });

    it('changes nothing when the draft is already public', function () {
        $sections = [pageSection('hero', ['heading' => 'Acme', 'subheading' => 'Cups', 'cta_label' => 'Shop', 'cta_href' => '/'])];
        StorePage::factory()->for($this->store)->published($sections)->create(['published_at' => '2026-12-01 09:00:00']);

        publishPage($this->store, 1)->assertOk()->assertJsonPath('data.published_at', '2026-12-01T09:00:00+00:00');

        Queue::assertNothingPushed();
    });

    it('refuses an empty page', function (bool $hasRow) {
        if ($hasRow) {
            StorePage::factory()->for($this->store)->published([pageSection('banner', ['text' => 'Old'])])
                ->create(['draft_sections' => []]);
        }

        publishPage($this->store, 1)->assertUnprocessable()->assertOnlyJsonValidationErrors('sections');

        expect(StorePage::query()->count())->toBe((int) $hasRow);
        Queue::assertNothingPushed();
    })->with(['an emptied draft' => true, 'a store without a row' => false]);

    it('refuses a version that is not the current one', function (bool $hasRow) {
        if ($hasRow) {
            StorePage::factory()->for($this->store)->create([
                'draft_sections' => [pageSection('banner', ['text' => 'Unseen'])],
                'draft_version' => 3,
            ]);
        }

        publishPage($this->store, 2)->assertConflict()->assertJsonPath('code', 'PAGE_CHANGED')->assertJsonMissingPath('details');

        $this->assertDatabaseCount('store_pages', (int) $hasRow);
        expect(StorePage::query()->first()?->published_sections ?? [])->toBe([]);
        Queue::assertNothingPushed();
    })->with(['a draft saved since' => true, 'a store without a row, which has version 1' => false]);

    it('reads the version under the lock, so an unseen draft is never published', function () {
        StorePage::factory()->for($this->store)->create(['draft_sections' => [pageSection('banner', ['text' => 'Seen'])]]);
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'for update')) {
                DB::table('store_pages')->update(['draft_version' => 2]);
            }
        });

        publishPage($this->store, 1)->assertConflict();

        expect(StorePage::query()->sole()->published_sections)->toBe([]);
    });

    it('needs the version the page saw, as a number', function () {
        publishPage($this->store, '1')->assertUnprocessable()->assertOnlyJsonValidationErrors('draft_version_seen');
    });
});
