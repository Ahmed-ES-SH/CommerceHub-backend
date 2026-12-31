<?php

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;

/*
 * What the email tests share. The queue runs at once and the mailer keeps what it sends, so the
 * emails here are the rendered ones.
 */

/**
 * @return list<Email>
 */
function sentEmails(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($sent) => $sent->getOriginalMessage())->values()->all();
}

function sentEmail(): Email
{
    expect(sentEmails())->toHaveCount(1);

    return sentEmails()[0];
}

function forgetSentEmails(): void
{
    Mail::mailer()->getSymfonyTransport()->flush();
}

/**
 * Runs what waits in the queue, one worker call for each job. A worker that keeps running also stops once
 * its process is above its memory limit, and late in a full run the test process is.
 */
function runQueuedJobs(): void
{
    for ($waiting = DB::table('jobs')->count(); $waiting > 0; $waiting--) {
        expect(Artisan::call('queue:work', ['--once' => true]))->toBe(0);
    }
}

/**
 * The words of the HTML part as a reader sees them.
 */
function visibleText(Email $email): string
{
    $html = preg_replace(['#<style.*?</style>#s', '#<!--.*?-->#s', '#<br\s*/?>#'], ['', '', ' '], $email->getHtmlBody());

    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
}

/**
 * The sellable store of the build notes.
 *
 * @param  array<string, mixed>  $attributes
 */
function copperKettle(array $attributes = []): Store
{
    return Store::factory()->sellable()->create([
        'name' => 'Copper Kettle',
        'theme' => ['primary_color' => '#c8461e', 'font' => 'big-shoulders'],
        ...$attributes,
    ]);
}

/**
 * reservedOrder() of Copper Kettle by a shopper with that language, its line named.
 *
 * @param  array<string, mixed>  $attributes
 */
function orderOf(User $shopper, array $attributes = []): Order
{
    $order = reservedOrder(['user_id' => $shopper->id, 'store_id' => $attributes['store_id'] ?? copperKettle()->id, ...$attributes]);
    $order->items()->update(['product_name' => 'Speckled stoneware mug', 'variant_label' => '350 ml', 'unit_price_cents' => 5000, 'line_total_cents' => 10000]);

    return $order;
}

/**
 * An order waiting for its refund, brought there the way each version of the refund email happens:
 * cancelled by the customer, the store or an admin, paid too late, or paid a wrong amount.
 *
 * @param  array<string, mixed>  $attributes  of the order
 * @param  array<string, mixed>  $payment  changes to the paid Checkout Session
 */
function refundingOrder(string $reason, User $shopper, array $attributes = [], array $payment = []): Order
{
    Queue::fake([RefundOrder::class]);
    $order = orderOf($shopper, $attributes);

    if ($reason === 'ORDER_NOT_PAYABLE') {
        deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired');
    }

    deliverPaidSession($order, sessionChanges: $reason === 'AMOUNT_MISMATCH' ? ['amount_total' => 11900, ...$payment] : $payment);

    $cancellation = match ($reason) {
        'CUSTOMER_CANCELLED' => [OrderActorType::Customer, $shopper->id],
        'VENDOR_CANCELLED' => [OrderActorType::Vendor, $order->store->owner_id],
        'ADMIN_CANCELLED' => [OrderActorType::Admin, User::factory()->platformAdmin()->create(['name' => 'Adel Adminson'])->id],
        default => null,
    };

    if ($cancellation !== null) {
        app(CancelPaidOrder::class)->handle($order->refresh(), ...$cancellation);
    }

    forgetSentEmails();

    return $order->refresh();
}

/**
 * Delivers Stripe's answer about the order's refund.
 *
 * @param  array<string, mixed>  $changes  of the refund in the payload
 */
function reportRefund(Order $order, string $status = 'succeeded', string $eventId = 'evt_refund_1', array $changes = []): PaymentEvent
{
    return deliverStripeEvent('refund.updated', $eventId, [
        'id' => 're_secret_1',
        'object' => 'refund',
        'amount' => 12900,
        'currency' => 'usd',
        'payment_intent' => 'pi_test_1',
        'status' => $status,
        'failure_reason' => null,
        'metadata' => ['order_id' => (string) $order->id],
        ...$changes,
    ]);
}

/**
 * The review of a waiting store by an admin, as the endpoints do it.
 */
function reviewStore(Store $store, StoreStatus $to, ?string $reason = null): void
{
    app(ChangeStoreStatus::class)->handle($store, $to, StoreActorType::Admin, User::factory()->platformAdmin()->create(['name' => 'Adel Adminson']), $reason);
}
