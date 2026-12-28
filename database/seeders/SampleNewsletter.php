<?php

namespace Database\Seeders;

use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\StorePages\Actions\PublishPage;
use App\Domain\StorePages\Actions\SavePageDraft;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\StorePages\Support\DefaultPage;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Gives a sample store subscribers and a Newsletter section on its page. Every run writes the sample
 * people again, without doubles. The section is added only to a page that is still the default one,
 * so a page its owner changed stays.
 */
class SampleNewsletter
{
    /**
     * The part before `@example.com` => how many hours ago that person signed up.
     */
    private const array SUBSCRIBERS = [
        'mona.hassan' => 5,
        'omar.khaled' => 27,
        'sara.nabil' => 52,
        'youssef.adel' => 98,
        'nour.ibrahim' => 170,
        'karim.mostafa' => 266,
        'laila.samir' => 390,
        'hany.farouk' => 525,
        'dina.fathy' => 700,
        'tarek.zaki' => 905,
        'salma.gamal' => 1180,
        'rami.lotfy' => 1500,
    ];

    public function __construct(
        private readonly SavePageDraft $savePageDraft,
        private readonly PublishPage $publishPage,
    ) {}

    public function seed(Store $store): void
    {
        $this->seedSubscribers($store);
        $this->addSectionToDefaultPage($store);
    }

    private function seedSubscribers(Store $store): void
    {
        $rows = collect(self::SUBSCRIBERS)->map(fn (int $hoursAgo, string $name): array => [
            'store_id' => $store->id,
            'email' => "{$name}@example.com",
            'user_id' => null,
            'subscribed_at' => now()->subHours($hoursAgo),
            'unsubscribed_at' => null,
        ])->values()->all();

        NewsletterSubscriber::query()->upsert($rows, ['store_id', 'email'], ['user_id', 'subscribed_at', 'unsubscribed_at']);
    }

    private function addSectionToDefaultPage(Store $store): void
    {
        DB::transaction(function () use ($store): void {
            $page = StorePage::query()->lockForUpdate()->firstOrNew(['store_id' => $store->id]);
            $description = (string) $store->description;

            if ($page->exists && ! $this->isDefault($page, $store->name, $description)) {
                return;
            }

            $sections = [...DefaultPage::sections($store->name, $description), $this->newsletterSection($store->name)];
            $saved = $this->savePageDraft->handle($store, $sections, $page->draft_version);
            $this->publishPage->handle($store, $saved->draft_version);
        });
    }

    private function isDefault(StorePage $page, string $name, string $description): bool
    {
        return DefaultPage::matches($page->draft_sections, $name, $description)
            && DefaultPage::matches($page->published_sections, $name, $description);
    }

    /**
     * @return array{id: string, type: string, props: array<string, string>}
     */
    private function newsletterSection(string $storeName): array
    {
        return [
            'id' => (string) Str::uuid(),
            'type' => 'newsletter_cta',
            'props' => [
                'heading' => 'Stay in the loop',
                'body' => "News and offers from {$storeName}, now and then.",
                'button_label' => 'Subscribe',
            ],
        ];
    }
}
