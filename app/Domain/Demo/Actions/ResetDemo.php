<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Demo\Data\SettledDemoOrders;
use App\Domain\Demo\Exceptions\DemoOrdersChanged;
use App\Domain\Demo\Support\LastDemoReset;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Puts the demo back while the site is in use (US-DEMO-02, US-DEMO-03, research R17). RestoreDemo
 * writes the sample state; this makes that safe: it settles the demo's orders with Stripe, deletes what
 * the demo logins ordered in the sample stores, and starts over when shoppers got in the way. The queue
 * keeps running.
 */
class ResetDemo
{
    use DetectsConcurrencyErrors;

    private const int Tries = 3;

    /**
     * Longer than any run, and over before the next scheduled try, so a run that died blocks none.
     */
    private const int LockSeconds = 30 * 60;

    public function __construct(
        private readonly RestoreDemo $restoreDemo,
        private readonly SettleDemoOrders $settleDemoOrders,
        private readonly DeleteDemoLoginOrders $deleteDemoLoginOrders,
    ) {}

    /**
     * @throws RuntimeException when the demo is switched off or another run is under way
     * @throws Throwable when the demo can't be reset; the demo store then keeps its data
     */
    public function handle(): void
    {
        if (! config('commerce.demo.enabled')) {
            throw new RuntimeException('The demo is switched off (DEMO_ENABLED), so it is not reset.');
        }

        $lock = Cache::lock('demo:reset', self::LockSeconds);

        if (! $lock->get()) {
            throw new RuntimeException('Another reset of the demo is running.');
        }

        try {
            retry(self::Tries, $this->attempt(...), when: $this->isWorthAnotherTry(...));
            LastDemoReset::record();
        } finally {
            $lock->release();
        }
    }

    private function attempt(): void
    {
        // Before anything is closed or deleted: a restore that is bound to fail must change nothing.
        $this->restoreDemo->ensureRestorable();

        $settled = $this->settleDemoOrders->handle();
        $this->deleteDemoLoginOrders->handle($settled);
        $this->restoreDemo->handle(
            fn (int $storeId, Collection $lockedOrders) => $this->ensureNothingChanged($storeId, $lockedOrders, $settled),
        );
    }

    /**
     * The store is locked, so no order can be added any more. One that arrived after the orders were
     * locked, or that needs Stripe again, means starting over.
     *
     * @param  Collection<int, Order>  $lockedOrders
     *
     * @throws DemoOrdersChanged
     */
    private function ensureNothingChanged(int $storeId, Collection $lockedOrders, SettledDemoOrders $settled): void
    {
        $hasNewOrder = Order::query()->where('store_id', $storeId)->whereKeyNot($lockedOrders->modelKeys())->exists();

        if ($hasNewOrder || ! $lockedOrders->every($settled->covers(...))) {
            throw new DemoOrdersChanged;
        }
    }

    private function isWorthAnotherTry(Throwable $exception): bool
    {
        return $exception instanceof DemoOrdersChanged || $this->causedByConcurrencyError($exception);
    }
}
