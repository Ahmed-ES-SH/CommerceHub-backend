<?php

namespace App\Domain\Checkout\Actions;

use App\Domain\Cart\Data\CartLine;
use App\Domain\Cart\Support\CartHash;
use App\Domain\Checkout\Data\CheckoutQuote;
use App\Domain\Checkout\Data\StartedCheckout;
use App\Domain\Checkout\Exceptions\CheckoutInProgress;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Exceptions\StoreUnavailable;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Turns one store's cart into a pending order with reserved stock and a Stripe payment page
 * (FR-022..FR-024, data-model.md §Flows "Start checkout").
 *
 * A shopper has at most one pending order per store. An unchanged cart gets the same order back; a
 * changed one replaces it. The lock makes a second tab wait for the first one's payment page;
 * `orders_one_pending_per_store` still holds if the lock is lost. Stripe is called only before or
 * after the transaction that creates the order.
 */
class StartCheckout
{
    /**
     * Longer than the slowest Stripe call (80 s timeout), so a live request never loses its lock.
     */
    private const int LockSeconds = 120;

    public function __construct(
        private QuoteCheckout $quoteCheckout,
        private AbandonPendingOrder $abandonPendingOrder,
        private ReserveStock $reserveStock,
        private ExpireOrder $expireOrder,
        private StripeGateway $stripe,
    ) {}

    /**
     * @param  array<string, string>  $shippingAddress  data-model.md `Order.shipping_address`
     *
     * @throws ApiException CART_EMPTY, INSUFFICIENT_STOCK, STORE_UNAVAILABLE, ORDER_ALREADY_PAID,
     *                      PAYMENT_PROVIDER_UNAVAILABLE or TOO_MANY_REQUESTS
     */
    public function handle(User $user, Store $store, array $shippingAddress): StartedCheckout
    {
        try {
            return Cache::lock("checkout:{$user->id}:{$store->id}", self::LockSeconds)->block(
                config('commerce.checkout_lock_wait_seconds'),
                fn (): StartedCheckout => $this->reuseOrStart($user, $store, $shippingAddress),
            );
        } catch (LockTimeoutException $exception) {
            throw new CheckoutInProgress($exception);
        }
    }

    /**
     * @param  array<string, string>  $shippingAddress
     */
    private function reuseOrStart(User $user, Store $store, array $shippingAddress): StartedCheckout
    {
        $quote = $this->quoteCheckout->handle($user, $store);
        $pendingOrder = $user->orders()
            ->where('store_id', $store->id)
            ->where('status', OrderStatus::PendingPayment)
            ->first();

        if ($pendingOrder !== null && $this->isReusable($pendingOrder, $quote)) {
            $pendingOrder->update(['shipping_address' => $shippingAddress]);

            return new StartedCheckout($pendingOrder, isReused: true);
        }

        if ($pendingOrder !== null) {
            $this->abandonPendingOrder->handle($pendingOrder);
        }

        $order = $this->createOrder($user, $store, $shippingAddress);

        return new StartedCheckout($this->openPaymentPage($order), isReused: false);
    }

    private function isReusable(Order $pendingOrder, CheckoutQuote $quote): bool
    {
        $mustLastUntil = now()->addMinutes(config('commerce.checkout_reuse_min_minutes_left'));

        return $pendingOrder->cart_hash === CartHash::of($quote->cart->quantities())
            && $pendingOrder->checkout_url !== null
            && $pendingOrder->reserved_until->greaterThanOrEqualTo($mustLastUntil);
    }

    /**
     * Creates the order, its snapshot lines, the reservation and the first history row together.
     * The shared lock on the store orders this against a suspension: either the store is already
     * seen as suspended here, or the suspension sees this order.
     *
     * @param  array<string, string>  $shippingAddress
     */
    private function createOrder(User $user, Store $store, array $shippingAddress): Order
    {
        try {
            return DB::transaction(function () use ($user, $store, $shippingAddress): Order {
                $lockedStore = Store::query()->sharedLock()->findOrFail($store->id);

                if (! $lockedStore->canSell()) {
                    throw new StoreUnavailable($lockedStore);
                }

                $quote = $this->quoteCheckout->handle($user, $lockedStore);
                $order = $user->orders()->create($this->orderAttributes($quote, $shippingAddress));
                $order->items()->createMany(array_map($this->itemAttributes(...), $quote->cart->lines));
                $this->reserveStock->handle($order, OrderActorType::Customer, $user->id);
                $order->statusChanges()->create([
                    'axis' => OrderStatusAxis::Status,
                    'from_value' => null,
                    'to_value' => OrderStatus::PendingPayment->value,
                    'actor_type' => OrderActorType::Customer,
                    'actor_id' => $user->id,
                ]);

                return $order->refresh();
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw new CheckoutInProgress($exception);
        }
    }

    /**
     * @param  array<string, string>  $shippingAddress
     * @return array<string, mixed>
     */
    private function orderAttributes(CheckoutQuote $quote, array $shippingAddress): array
    {
        $totals = $quote->totals;

        return [
            'store_id' => $quote->cart->store->id,
            'subtotal_cents' => $totals->subtotalCents,
            'shipping_cents' => $totals->shippingCents,
            'tax_cents' => $totals->taxCents,
            'grand_total_cents' => $totals->grandTotalCents,
            'platform_fee_cents' => $totals->platformFeeCents,
            'tax_rate_bps' => $totals->taxRateBps,
            'platform_fee_bps' => $totals->platformFeeBps,
            'shipping_address' => $shippingAddress,
            'cart_hash' => CartHash::of($quote->cart->quantities()),
            'reserved_until' => now()->addMinutes(config('commerce.checkout_session_minutes')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemAttributes(CartLine $line): array
    {
        $variant = $line->variant;

        return [
            'store_id' => $variant->store_id,
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label(),
            'sku' => $variant->sku,
            'unit_price_cents' => $variant->price_cents,
            'quantity' => $line->quantity,
            'line_total_cents' => $line->totalCents(),
        ];
    }

    /**
     * Opens the Stripe page for a committed order. If Stripe fails, the order ends and its stock
     * is released before the error reaches the shopper.
     *
     * @throws PaymentProviderUnavailable
     */
    private function openPaymentPage(Order $order): Order
    {
        $request = CheckoutSessionRequest::forOrder($order);

        try {
            $session = $this->stripe->createCheckoutSession($request);
        } catch (PaymentProviderUnavailable $exception) {
            $this->expireOrder->handle($order, reason: null);

            throw $exception;
        }

        $order->update([
            'stripe_checkout_session_id' => $session['id'],
            'checkout_url' => $session['url'],
            'reserved_until' => $request->expiresAt,
        ]);

        return $order;
    }
}
