<?php

namespace App\Domain\StorePages\Actions;

use App\Domain\StorePages\Exceptions\PageChanged;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\StorePages\Queries\FindRefusedPicks;
use App\Domain\StorePages\Support\SectionPicks;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replaces the draft of a store's landing page (contracts/vendor.md §Saving the draft). Everything
 * is decided on the locked row, so two saves at once can't overwrite each other.
 */
class SavePageDraft
{
    public function __construct(private readonly FindRefusedPicks $findRefusedPicks) {}

    /**
     * Sending the saved draft again changes nothing, whatever version was seen, so a request whose
     * answer got lost can be repeated.
     *
     * @param  list<array{id: string, type: string, props: array<string, mixed>}>  $sections  in the stored form
     *
     * @throws PageChanged the draft isn't the version that was seen
     * @throws ValidationException a pick isn't allowed
     */
    public function handle(Store $store, array $sections, int $versionSeen): StorePage
    {
        return DB::transaction(function () use ($store, $sections, $versionSeen): StorePage {
            $page = $this->lockOrCreatePage($store);

            if ($page->draftEquals($sections)) {
                return $page;
            }

            if ($page->draft_version !== $versionSeen) {
                throw new PageChanged;
            }

            $this->ensurePicksAllowed($store, $page, $sections);
            $page->update([
                'draft_sections' => $sections,
                'draft_version' => $page->draft_version + 1,
                'draft_saved_at' => now(),
            ]);

            return $page;
        });
    }

    /**
     * Locks the store's page row, creating it first if it is missing. Of two first saves at once, the
     * second insert waits for the first to commit and then does nothing, instead of failing.
     */
    private function lockOrCreatePage(Store $store): StorePage
    {
        StorePage::query()->fillAndInsertOrIgnore([['store_id' => $store->id]]);

        return StorePage::query()->where('store_id', $store->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  list<array{id: string, type: string, props: array<string, mixed>}>  $sections
     *
     * @throws ValidationException
     */
    private function ensurePicksAllowed(Store $store, StorePage $page, array $sections): void
    {
        // The published picks count too: discarding the draft brings them back.
        $alreadyOnPage = SectionPicks::fromSections([...$page->draft_sections, ...$page->published_sections]);
        $refused = $this->findRefusedPicks->handle($store, $sections, $alreadyOnPage);

        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }
    }
}
