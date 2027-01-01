<?php

use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Jobs\ExpireSuspendedStoreOrder;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

/*
 * A queued job that holds an order which the demo reset has deleted since (research R17). The jobs go
 * through the database queue, so a worker restores them as it would in production. The order emails are
 * covered in Notifications/TransactionalEmailsTest.
 */

dataset('jobs that hold an order', [
    'the refund request' => [
        fn () => Order::factory()->expired()->create(['payment_status' => PaymentStatus::RefundPending, 'paid_at' => now(), 'stripe_payment_intent_id' => 'pi_test_1']),
        RefundOrder::class,
        'createRefund',
    ],
    'the ending of a suspended store\'s order' => [
        fn () => reservedOrder(),
        ExpireSuspendedStoreOrder::class,
        'expireCheckoutSession',
    ],
]);

function expectQueueDoneWithoutFailureOrAlert(): void
{
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(AdminAlert::query()->count())->toBe(0);
}

it('drops the job of an order that is gone, without calling Stripe', function (Closure $makeOrder, string $job, string $stripeCall) {
    config(['queue.default' => 'database']);
    $order = $makeOrder();
    $job::dispatch($order);
    $order->delete();
    $this->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldNotReceive($stripeCall));

    $this->artisan('queue:work', ['--once' => true]);

    expectQueueDoneWithoutFailureOrAlert();
})->with('jobs that hold an order');

it('drops the job when its order is deleted between two tries', function (Closure $makeOrder, string $job, string $stripeCall) {
    config(['queue.default' => 'database']);
    $order = $makeOrder();
    $this->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive($stripeCall)->once()->andThrow(new PaymentProviderUnavailable));
    $job::dispatch($order);
    $this->artisan('queue:work', ['--once' => true]);
    expect(DB::table('jobs')->value('attempts'))->toBe(1);
    $order->delete();
    $this->travel(1)->minutes();

    $this->artisan('queue:work', ['--once' => true]);

    expectQueueDoneWithoutFailureOrAlert();
})->with('jobs that hold an order');
