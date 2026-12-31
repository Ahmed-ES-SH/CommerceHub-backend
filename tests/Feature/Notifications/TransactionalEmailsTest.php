<?php

use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Payments\Handlers\CheckoutSessionCompleted;
use App\Domain\Payments\Handlers\RefundUpdated;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/helpers.php';

/*
 * The order and store emails (FR-EM-1): which change sends which, to whom, and when nothing is sent.
 */

beforeEach(fn () => config(['app.frontend_url' => 'https://shop.test']));

/**
 * A waiting store whose owner reads that language.
 */
function waitingStore(string $language = 'en', array $owner = []): Store
{
    return Store::factory()->pending()->for(User::factory()->create(['locale' => $language, ...$owner]), 'owner')
        ->create(['name' => 'Loom & Ladder', 'slug' => 'loom-and-ladder']);
}

describe('each change emails its person in their language, with both parts', function () {
    it('confirms an order to its customer', function (string $language, string $subject, string $direction) {
        $shopper = User::factory()->create(['locale' => $language]);
        $order = orderOf($shopper);

        deliverPaidSession($order);

        $email = sentEmail();
        $orderUrl = "https://shop.test/{$language}/orders/{$order->number}";
        expect($email->getTo()[0]->getAddress())->toBe($shopper->email)
            ->and($email->getSubject())->toBe(sprintf($subject, $order->number))
            ->and($email->getTextBody())->toContain($orderUrl, "https://shop.test/{$language}/orders")
            ->and($email->getHtmlBody())->toContain($orderUrl, "https://shop.test/{$language}/s/{$order->store->slug}", "<html lang=\"{$language}\" dir=\"{$direction}\">");
    })->with([
        'English' => ['en', 'Order %s is confirmed', 'ltr'],
        'Arabic' => ['ar', 'تم تأكيد طلبك %s', 'rtl'],
    ]);

    it('tells the customer how the refund ended', function (string $status, string $language, string $subject) {
        $shopper = User::factory()->create(['locale' => $language]);
        $order = refundingOrder('CUSTOMER_CANCELLED', $shopper);

        reportRefund($order, $status);

        $email = sentEmail();
        expect($email->getTo()[0]->getAddress())->toBe($shopper->email)
            ->and($email->getSubject())->toBe(sprintf($subject, $order->number))
            ->and($email->getTextBody())->toContain("https://shop.test/{$language}/orders/{$order->number}")
            ->and($email->getHtmlBody())->toContain("https://shop.test/{$language}/orders/{$order->number}");
    })->with([
        'refunded, English' => ['succeeded', 'en', 'Order %s is cancelled and refunded'],
        'refunded, Arabic' => ['succeeded', 'ar', 'تم إلغاء طلبك %s وإعادة المبلغ'],
        'failed, English' => ['failed', 'en', 'Your refund for %s is delayed'],
        'failed, Arabic' => ['failed', 'ar', 'تأخّر استرداد مبلغ طلبك %s'],
        'canceled by Stripe' => ['canceled', 'en', 'Your refund for %s is delayed'],
    ]);

    it('answers a waiting store\'s owner', function (string $language, StoreStatus $answer, string $subject, string $path) {
        $store = waitingStore($language);

        reviewStore($store, $answer, 'Please say what you sell.');

        $email = sentEmail();
        expect($email->getTo()[0]->getAddress())->toBe($store->owner->email)
            ->and($email->getSubject())->toBe($subject)
            ->and($email->getTextBody())->toContain("https://shop.test/{$language}{$path}")
            ->and($email->getHtmlBody())->toContain("https://shop.test/{$language}{$path}");
    })->with([
        'approved, English' => ['en', StoreStatus::Active, 'Loom & Ladder is open on CommerceHub', '/vendor'],
        'approved, Arabic' => ['ar', StoreStatus::Active, 'متجرك Loom & Ladder مفتوح الآن على CommerceHub', '/vendor'],
        'rejected, English' => ['en', StoreStatus::Rejected, 'Loom & Ladder needs a change before it can open', '/vendor/create-store'],
        'rejected, Arabic' => ['ar', StoreStatus::Rejected, 'يحتاج متجرك Loom & Ladder إلى تعديل قبل أن يُفتح', '/vendor/create-store'],
    ]);

    it('sends one email for an event that Stripe repeats', function () {
        $order = orderOf(User::factory()->create());

        deliverPaidSession($order);
        deliverPaidSession($order);
        deliverPaidSession($order, 'evt_paid_2');

        expect(sentEmails())->toHaveCount(1);
    });

    it('sends one refund email for a refund that Stripe reports again', function () {
        $order = refundingOrder('CUSTOMER_CANCELLED', User::factory()->create());

        reportRefund($order);
        reportRefund($order);
        reportRefund($order, eventId: 'evt_refund_2');

        expect(sentEmails())->toHaveCount(1);
    });

    it('sends both emails when a refund fails after it succeeded, and each once', function () {
        $order = refundingOrder('CUSTOMER_CANCELLED', User::factory()->create());

        reportRefund($order);
        reportRefund($order, 'failed', 'evt_refund_2');
        reportRefund($order, 'failed', 'evt_refund_3');

        expect(array_map(fn ($email) => $email->getSubject(), sentEmails()))->toBe([
            "Order {$order->number} is cancelled and refunded",
            "Your refund for {$order->number} is delayed",
        ]);
    });
});

describe('nothing is sent', function () {
    it('for a change that is no news', function (Closure $change) {
        $change();

        expect(sentEmails())->toBe([]);
    })->with([
        'a refund still on its way' => [fn () => reportRefund(refundingOrder('CUSTOMER_CANCELLED', User::factory()->create()), 'pending')],
        'a refund that needs an action' => [fn () => reportRefund(refundingOrder('CUSTOMER_CANCELLED', User::factory()->create()), 'requires_action')],
        'a cancellation before Stripe answers' => [function () {
            Queue::fake([RefundOrder::class]);
            $order = paidOrder();
            forgetSentEmails();
            app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $order->user_id);
        }],
        'a suspension' => [fn () => reviewStore(Store::factory()->active()->create(), StoreStatus::Suspended, 'Counterfeit goods')],
        'a reactivation' => [fn () => reviewStore(Store::factory()->suspended()->create(), StoreStatus::Active)],
        'an approval by the system' => [fn () => app(ChangeStoreStatus::class)->handle(waitingStore(), StoreStatus::Active, StoreActorType::System)],
        'a rejection by the system' => [fn () => app(ChangeStoreStatus::class)->handle(waitingStore(), StoreStatus::Rejected, StoreActorType::System, reason: 'Sample data')],
    ]);

    it('when the transaction that caused it rolls back', function (Closure $prepare) {
        $change = $prepare();
        forgetSentEmails();

        expect(fn () => DB::transaction(function () use ($change): void {
            $change();

            throw new RuntimeException('Crashed before the commit.');
        }))->toThrow(RuntimeException::class, 'Crashed before the commit.');

        expect(sentEmails())->toBe([]);
    })->with([
        'a payment' => [function () {
            $event = PaymentEvent::factory()->checkoutCompleted(orderOf(User::factory()->create()))->create();

            return fn () => app(CheckoutSessionCompleted::class)->handle($event);
        }],
        'a refund' => [function () {
            $order = refundingOrder('CUSTOMER_CANCELLED', User::factory()->create());
            $event = PaymentEvent::factory()->create(['order_id' => $order->id, 'type' => 'refund.updated', 'payload' => ['data' => ['object' => [
                'id' => 're_secret_1', 'amount' => 12900, 'currency' => 'usd', 'payment_intent' => 'pi_test_1', 'status' => 'succeeded', 'metadata' => ['order_id' => (string) $order->id],
            ]]]]);

            return fn () => app(RefundUpdated::class)->handle($event);
        }],
        'an approval' => [function () {
            $store = waitingStore();

            return fn () => reviewStore($store, StoreStatus::Active);
        }],
    ]);
});

describe('production writes to real people only, asked when the email leaves', function () {
    it('skips demo accounts and seeded people there, and only there', function (string $environment, bool $isDemo, int $emails) {
        $store = waitingStore(owner: ['is_demo' => $isDemo]);
        $order = orderOf(User::factory()->create(['is_demo' => $isDemo]));
        app()->instance('env', $environment);

        deliverPaidSession($order);
        reviewStore($store, StoreStatus::Active);

        expect(sentEmails())->toHaveCount($emails);
    })->with([
        'a demo person in production' => ['production', true, 0],
        'a real person in production' => ['production', false, 2],
        'a demo person elsewhere, where Mailpit catches it' => ['local', true, 2],
    ]);

    it('looks at the account as it is when the email leaves the queue', function () {
        config(['queue.default' => 'database']);
        $store = waitingStore();
        reviewStore($store, StoreStatus::Active);
        $store->owner->forceFill(['is_demo' => true])->save();
        app()->instance('env', 'production');
        expect(DB::table('jobs')->count())->toBeGreaterThan(0);

        runQueuedJobs();

        expect(sentEmails())->toBe([])
            ->and(DB::table('jobs')->count())->toBe(0)
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    });

    it('drops the email of an order or store that is gone, without a failed job', function (Closure $queueAndDelete) {
        $queueAndDelete();
        expect(DB::table('jobs')->count())->toBeGreaterThan(0);

        runQueuedJobs();

        expect(sentEmails())->toBe([])
            ->and(DB::table('jobs')->count())->toBe(0)
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    })->with([
        'a confirmed order' => [function () {
            $order = orderOf(User::factory()->create());
            config(['queue.default' => 'database']);
            // The webhook's own job would wait in the queue too.
            $event = PaymentEvent::factory()->checkoutCompleted($order)->create();
            DB::transaction(fn () => app(CheckoutSessionCompleted::class)->handle($event));
            VendorLedgerEntry::query()->delete();
            $order->delete();
        }],
        'an approved store' => [function () {
            config(['queue.default' => 'database']);
            $store = waitingStore();
            reviewStore($store, StoreStatus::Active);
            $store->delete();
        }],
        'a rejected store' => [function () {
            config(['queue.default' => 'database']);
            $store = waitingStore();
            reviewStore($store, StoreStatus::Rejected, 'Please say what you sell.');
            $store->delete();
        }],
    ]);
});
