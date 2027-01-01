<?php

use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/DemoResetHelpers.php';

/*
 * A reset that shoppers get in the way of (research R17): it starts over, and after three tries it gives
 * up with the demo store as it was.
 */

/**
 * @return list<string> every file on the images disk
 */
function filesOnImagesDisk(): array
{
    return Storage::disk(config('commerce.image.disk'))->allFiles();
}

/**
 * @return list<int>
 */
function productIdsOf(Store $store): array
{
    return $store->products()->orderBy('id')->pluck('id')->all();
}

/**
 * Makes the database raise the error while the restore writes its payout, in the first tries only. The
 * sequence counts the tries, as a rollback does not take it back.
 */
function failPayoutWrites(int $tries, string $errorCode, string $message): void
{
    DB::unprepared(<<<SQL
        CREATE SEQUENCE payout_writes;
        CREATE FUNCTION fail_payout_write() RETURNS trigger LANGUAGE plpgsql AS \$\$
        BEGIN
            IF nextval('payout_writes') <= {$tries} THEN
                RAISE EXCEPTION '{$message}' USING ERRCODE = '{$errorCode}';
            END IF;
            RETURN NEW;
        END \$\$;
        CREATE TRIGGER fail_payout_write BEFORE INSERT ON vendor_payouts FOR EACH ROW EXECUTE FUNCTION fail_payout_write();
        SQL);
}

beforeEach(function () {
    prepareDemo();
    $this->store = restoreDemo();
});

it('closes the page of an order that appeared in the meantime on the next try', function () {
    $appeared = null;
    $stripe = fakeResetStripe(function () use (&$appeared): void {
        $appeared ??= orderAtOpenPage($this->store);
    });
    $first = orderAtOpenPage($this->store);

    $this->artisan('demo:reset')->assertSuccessful();

    expect($stripe->closedPages)->toBe([$first->stripe_checkout_session_id, $appeared->stripe_checkout_session_id])
        ->and(Order::query()->whereKey([$first->id, $appeared->id])->count())->toBe(0)
        ->and(filesOnImagesDisk())->toEqualCanonicalizing(demoPhotoFiles($this->store));
});

it('does not delete an order that arrived after the orders were locked', function () {
    fakeResetStripe();
    // Stands in for a checkout that commits between the lock of the orders and the lock of the store.
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'select * from "stores"') && str_ends_with($query->sql, 'for update')) {
            orderAtOpenPage($this->store);
        }
    });
    $before = productIdsOf($this->store);

    $this->artisan('demo:reset')->expectsOutputToContain('kept changing')->assertFailed();

    expect(productIdsOf($this->store))->toBe($before);
});

it('asks for a refund that became due in the meantime before it deletes the order', function () {
    $paid = Order::factory()->paid()->create(['store_id' => $this->store->id, 'stripe_payment_intent_id' => 'pi_late']);
    $stripe = fakeResetStripe(fn () => $paid->forceFill(['status' => 'cancelled', 'payment_status' => 'refund_pending'])->save());
    orderAtOpenPage($this->store);

    $this->artisan('demo:reset')->assertSuccessful();

    expect(array_column($stripe->refunds, 'paymentIntentId'))->toBe(['pi_late']);
});

it('gives up after three tries with the demo store as it was and no stray files', function () {
    $stripe = fakeResetStripe(fn () => orderAtOpenPage($this->store));
    orderAtOpenPage($this->store);
    $before = [productIdsOf($this->store), filesOnImagesDisk()];

    $this->artisan('demo:reset')->expectsOutputToContain('kept changing')->assertFailed();

    expect($stripe->closedPages)->toHaveCount(3)
        ->and([productIdsOf($this->store), filesOnImagesDisk()])->toBe($before);
});

it('starts over after a deadlock, and after no other database error', function (
    int $failingTries,
    string $errorCode,
    string $message,
    int $exitCode,
    int $tries,
) {
    fakeResetStripe();
    failPayoutWrites($failingTries, $errorCode, $message);

    $this->artisan('demo:reset')->assertExitCode($exitCode);

    expect((int) DB::scalar('SELECT last_value FROM payout_writes'))->toBe($tries)
        ->and(filesOnImagesDisk())->toEqualCanonicalizing(demoPhotoFiles($this->store));
})->with([
    'one deadlock' => [1, '40P01', 'deadlock detected', 0, 2],
    'a deadlock every time' => [3, '40P01', 'deadlock detected', 1, 3],
    'a check violation' => [3, '23514', 'the payout is refused', 1, 1],
]);
