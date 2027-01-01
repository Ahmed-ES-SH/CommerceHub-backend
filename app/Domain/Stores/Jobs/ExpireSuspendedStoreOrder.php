<?php

namespace App\Domain\Stores\Jobs;

use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\CloseUnpaidOrder;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;

/**
 * Ends one unpaid order of a suspended store (US-STORE-04, data-model.md §Flows "Store suspended"):
 * closes its payment page, then expires it and frees its stock. It finishes even if the store was
 * reactivated meanwhile, so no order keeps a closed page. An order that was paid, cancelled or ended
 * is left as it is. If the tries run out, the page closes by itself and the order ends like any
 * other unpaid one.
 */
#[Tries(5)]
#[Backoff(10, 30, 60, 120)]
#[DeleteWhenMissingModels]
class ExpireSuspendedStoreOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order) {}

    /**
     * Only a Stripe failure is worth another try: any other refusal would be refused again.
     *
     * @throws PaymentProviderUnavailable so the queue tries again
     */
    public function handle(CloseUnpaidOrder $closeUnpaidOrder): void
    {
        try {
            $closeUnpaidOrder->handle($this->order, OrderStatusReason::StoreSuspended);
        } catch (CheckoutSessionCompleted) {
            // The payment came first and wins: the webhook confirms the order, or already has.
        } catch (PaymentProviderUnavailable $outage) {
            throw $outage;
        } catch (ApiException $refusal) {
            // A cancelled order has nothing left to end.
            if ($refusal->errorCode !== ErrorCode::IllegalTransition) {
                $this->fail($refusal);
            }
        }
    }
}
