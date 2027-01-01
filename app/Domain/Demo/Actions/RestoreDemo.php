<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Demo\Data\DemoRestoration;
use App\Domain\Demo\Queries\CheckDemoCanBeRestored;
use App\Domain\Demo\Support\SampleData;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\DeleteStoredObjects;
use App\Support\Jobs\RevalidateStorefront;
use App\Support\StoredImage;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Puts the demo back to its sample state (US-DEMO-02): the three logins, the sample buyers and the
 * demo store with its products, coupons, page, subscribers, orders and payout. The first run creates
 * all of it and every later run gives the same state, so the seeder and the reset can't differ.
 *
 * Only the accounts and the store keep their ids; everything the store owns is deleted and written
 * again, in one transaction. No other store is touched. The photos are written before it, and the
 * old files are deleted only after it, so a restore that fails leaves the demo as it was.
 *
 * It talks to no payment provider. On a site in use, ResetDemo does that first and adds its own
 * condition to the transaction.
 */
class RestoreDemo
{
    public function __construct(
        private readonly CheckDemoCanBeRestored $check,
        private readonly StoreDemoPhotos $storeDemoPhotos,
        private readonly LockOrdersForDeletion $lockOrdersForDeletion,
        private readonly ClearDemoStore $clearDemoStore,
        private readonly RestoreDemoPeople $restoreDemoPeople,
        private readonly RestoreDemoStore $restoreDemoStore,
        private readonly SeedDemoProducts $seedDemoProducts,
        private readonly SeedDemoCoupons $seedDemoCoupons,
        private readonly SeedDemoStorefront $seedDemoStorefront,
        private readonly SeedDemoOrders $seedDemoOrders,
        private readonly SeedDemoPayout $seedDemoPayout,
    ) {}

    /**
     * @param  (Closure(int, Collection<int, Order>): void)|null  $beforeClearing  gets the demo store's id and
     *                                                                             its locked orders, once the store is locked too;
     *                                                                             it refuses by throwing, with nothing changed
     *
     * @throws Throwable with nothing changed, when the demo can't be restored
     */
    public function handle(?Closure $beforeClearing = null): void
    {
        [$sample, $categoryIds, $store] = $this->checked();

        // The photos' names hold the store's id, so a new store's id is reserved before it exists.
        $storeId = $store?->id ?? $this->reserveStoreId();
        $photos = $this->storeDemoPhotos->handle($storeId, $sample['products']);

        $this->transactionKeepingPhotos($photos, function () use ($storeId, $sample, $photos, $categoryIds, $beforeClearing): void {
            $unusedFiles = $this->clear($storeId, $beforeClearing);
            $store = $this->write($storeId, $sample, $photos, $categoryIds);
            $this->cleanUpAfterCommit($store, $unusedFiles);
        });
    }

    /**
     * Fails for everything that is known to stop a restore, and changes nothing.
     *
     * @throws RuntimeException
     */
    public function ensureRestorable(): void
    {
        $this->checked();
    }

    /**
     * @return array{array<string, array<mixed>>, Collection<string, int>, Store|null} the data files, the ids of
     *                                                                                 their categories and the demo store
     *
     * @throws RuntimeException
     */
    private function checked(): array
    {
        $sample = $this->sample();
        $categoryIds = $this->check->categoryIds(array_column($sample['products'], 'category'));
        $store = $this->check->demoStore($sample['people']['logins']['vendor']['email'], $sample['store']['slug']);
        $this->check->ensureNoRealAccountHas(array_column([...$sample['people']['logins'], ...$sample['people']['buyers']], 'email'));

        return [$sample, $categoryIds, $store];
    }

    /**
     * @return array<string, array<mixed>> the data files
     */
    private function sample(): array
    {
        $names = ['people', 'store', 'products', 'coupons', 'orders'];

        return array_combine($names, array_map(SampleData::load(...), $names));
    }

    private function reserveStoreId(): int
    {
        return (int) DB::scalar("SELECT nextval(pg_get_serial_sequence('stores', 'id'))");
    }

    /**
     * Runs the changes in one transaction and removes the new photo files when nothing was saved.
     *
     * @param  array<string, list<StoredImage>>  $photos
     */
    private function transactionKeepingPhotos(array $photos, Closure $changes): void
    {
        $isSaved = false;

        try {
            DB::transaction(function () use ($changes, &$isSaved): void {
                DB::afterCommit(function () use (&$isSaved): void {
                    $isSaved = true;
                });

                $changes();
            });
        } catch (Throwable $exception) {
            // Work that waits for the commit can fail too, and then the saved rows name these files.
            if (! $isSaved) {
                $this->storeDemoPhotos->discard($photos);
            }

            throw $exception;
        }
    }

    /**
     * Locks what payments lock, in their order: the orders' Stripe events, the orders, then the store.
     *
     * @return list<string> the image files that nothing points to any more
     */
    private function clear(int $storeId, ?Closure $beforeClearing): array
    {
        $orders = $this->lockOrdersForDeletion->handle(Order::query()->where('store_id', $storeId));
        // Nothing is found before the first restore, and then there is nothing to clear.
        $existing = Store::query()->lockForUpdate()->find($storeId);
        $beforeClearing?->__invoke($storeId, $orders);

        return $existing === null ? [] : $this->clearDemoStore->handle($existing);
    }

    /**
     * @param  array<string, array<mixed>>  $sample
     * @param  array<string, list<StoredImage>>  $photos
     * @param  Collection<string, int>  $categoryIds
     */
    private function write(int $storeId, array $sample, array $photos, Collection $categoryIds): Store
    {
        $now = now()->startOfSecond()->toImmutable();
        $openedAt = $now->subDays($sample['store']['opened_days_ago']);

        $people = $this->restoreDemoPeople->handle($sample['people'], $openedAt);
        $store = $this->restoreDemoStore->handle($storeId, $people['vendor'], $sample['store'], $openedAt);
        $this->writeSample(new DemoRestoration($store, $people, $categoryIds, $now), $sample, $photos);

        return $store;
    }

    /**
     * Both kinds of job wait for the commit.
     *
     * @param  list<string>  $unusedFiles
     */
    private function cleanUpAfterCommit(Store $store, array $unusedFiles): void
    {
        if ($unusedFiles !== []) {
            DeleteStoredObjects::dispatch($unusedFiles);
        }

        dispatch(RevalidateStorefront::forStore($store));
        dispatch(RevalidateStorefront::forPlatformHome());
    }

    /**
     * In this order: the page and the orders pick products, and the payout pays out what the orders
     * earned.
     *
     * @param  array<string, array<mixed>>  $sample
     * @param  array<string, list<StoredImage>>  $photos
     */
    private function writeSample(DemoRestoration $demo, array $sample, array $photos): void
    {
        $orders = $this->withAddresses($sample['orders'], [...$sample['people']['logins'], ...$sample['people']['buyers']]);
        $variants = $this->seedDemoProducts->handle($demo, $sample['products'], $photos, $this->seedDemoOrders->unitsSold($orders));
        $coupons = $this->seedDemoCoupons->handle($demo, $sample['coupons']);
        $this->seedDemoStorefront->publishPage($demo, $sample['store']['page']);
        $this->seedDemoStorefront->addSubscribers($demo, $sample['store']['subscribers']);
        $this->seedDemoOrders->handle($demo, $orders, $variants, $coupons);
        $this->seedDemoPayout->handle($demo, $sample['store']['payout']);
    }

    /**
     * @param  list<array<string, mixed>>  $orders
     * @param  array<string, array{address?: array<string, string>}>  $people  by key
     * @return list<array<string, mixed>> each order with its buyer's address
     */
    private function withAddresses(array $orders, array $people): array
    {
        return array_map(fn (array $order): array => [...$order, 'address' => $people[$order['buyer']]['address']], $orders);
    }
}
