<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Demo\Data\DemoRestoration;
use App\Domain\Demo\Support\SamplePageSections;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\StorePages\Models\StorePage;
use Carbon\CarbonImmutable;

/**
 * Publishes the demo store's landing page and gives the store its newsletter subscribers. Runs
 * after the products, which the page picks by slug.
 */
class SeedDemoStorefront
{
    /**
     * @param  list<array{type: string, props: array<string, mixed>}>  $sections  as in the data file
     */
    public function publishPage(DemoRestoration $demo, array $sections): void
    {
        $stored = SamplePageSections::storedForm($demo->store, $sections, $demo->categoryIds);
        $page = StorePage::query()->lockForUpdate()->firstOrNew(['store_id' => $demo->store->id]);

        $page->forceFill([
            'draft_sections' => $stored,
            'published_sections' => $stored,
            'schema_version' => 1,
            'published_at' => $demo->stockedAt(),
            'draft_saved_at' => $demo->stockedAt(),
            // Goes up, never back: an editor left open before the restore can't save over it.
            'draft_version' => $page->draft_version + 1,
            'created_at' => $demo->store->created_at,
        ])->save();
    }

    /**
     * @param  array<string, int>  $subscribers  the part before `@example.com` => hours since the sign-up
     */
    public function addSubscribers(DemoRestoration $demo, array $subscribers): void
    {
        $rows = collect($subscribers)
            ->map(fn (int $hoursAgo, string $name): array => $this->subscriber($demo, $name, $demo->now->subHours($hoursAgo)))
            ->values()
            ->all();

        NewsletterSubscriber::query()->insert($rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriber(DemoRestoration $demo, string $name, CarbonImmutable $signedUpAt): array
    {
        return [
            'store_id' => $demo->store->id,
            'email' => "{$name}@example.com",
            'subscribed_at' => $signedUpAt,
            'created_at' => $signedUpAt,
            'updated_at' => $signedUpAt,
        ];
    }
}
