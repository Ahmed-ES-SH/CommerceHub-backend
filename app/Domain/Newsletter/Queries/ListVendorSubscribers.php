<?php

namespace App\Domain\Newsletter\Queries;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;

/**
 * The people on a store's list now, and what the list says about all of them
 * (contracts/vendor.md §Subscriber list). Every query starts from the store.
 */
class ListVendorSubscribers
{
    /**
     * Newest first. A search never matches an address that is hidden from the viewer; `%`, `_` and
     * `\` in it are matched as written.
     *
     * @return Builder<NewsletterSubscriber>
     */
    public function subscribers(Store $store, ?string $search, User $viewer): Builder
    {
        return NewsletterSubscriber::query()
            ->whereBelongsTo($store)
            ->active()
            ->when($search !== null, fn (Builder $query) => $query
                ->where('email', 'ilike', Order::searchPattern($search))
                ->when(PersonalDataMask::hidesRealPeople($viewer), fn (Builder $visible) => $visible
                    ->where('email', 'like', PersonalDataMask::SampleAddressPattern)))
            ->newestFirst();
    }

    /**
     * About all of the store's subscribers, whatever is searched.
     *
     * @return array{total_all: int, latest_at: ?string, hides_people: bool}
     */
    public function summary(Store $store, User $viewer): array
    {
        $summary = NewsletterSubscriber::query()
            ->whereBelongsTo($store)
            ->active()
            ->selectRaw(
                'count(*) as total_all, max(subscribed_at) as latest_at, count(*) filter (where email not like ?) as other_addresses',
                [PersonalDataMask::SampleAddressPattern],
            )
            ->withCasts(['latest_at' => 'datetime'])
            ->sole();

        return [
            'total_all' => (int) $summary->getAttribute('total_all'),
            'latest_at' => $summary->getAttribute('latest_at')?->toIso8601String(),
            'hides_people' => PersonalDataMask::hidesRealPeople($viewer) && $summary->getAttribute('other_addresses') > 0,
        ];
    }
}
