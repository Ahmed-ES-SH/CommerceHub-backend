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
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\CloseUnpaidOrder;
use App\Domain\Payments\Data\CheckoutPages;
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
use RuntimeException;

/**
 * Turns one store's cart into a pending order with reserved stock and a Stripe payment page
 * (FR-022..FR-024, data-model.md §Flows "Start checkout").
 *
 * A shopper has at most one pending order per store. An unchanged cart at an unchanged total gets the
 * same order back; any other replaces it. The lock makes a second tab wait for the first one's
 * payment page; `orders_one_pending_per_store` still holds if the lock is lost. Stripe is called only
 * before or after the transaction that creates the order. An order that ended while Stripe was
 * opening its page keeps the page's id, but the address is not given out.
 */
class StartCheckout
{
    /**
     * A live request must never lose its lock. The slowest one replaces an order with three Stripe
     * calls (close the old page, read why Stripe refused, open the new page) of 10 seconds each
     * (`services.stripe.timeout_seconds`, never retried). The rest is ample time for the database.
     */
    private const int LockSeconds = 120;

    public function __construct(
        private QuoteCheckout $quoteCheckout,
        private CloseUnpaidOrder $closeUnpaidOrder,
        private ReserveStock $reserveStock,
        private ExpireOrder $expireOrder,
        private StripeGateway $stripe,
    ) {}

    /**
     * @param  array<string, string>  $shippingAddress  data-model.md `Order.shipping_address`
     * @param  string  $locale  language of the page Stripe sends the shopper back to
     *
     * @throws ApiException CART_EMPTY, INSUFFICIENT_STOCK, STORE_UNAVAILABLE, ORDER_ALREADY_PAID,
     *                      PAYMENT_PROVIDER_UNAVAILABLE or TOO_MANY_REQUESTS
     */
    public function handle(User $user, Store $store, array $shippingAddress, string $locale): StartedCheckout
    {
        try {
            return Cache::lock("checkout:{$user->id}:{$store->id}", self::LockSeconds)->block(
                config('commerce.checkout_lock_wait_seconds'),
                fn (): StartedCheckout => $this->reuseOrStart($user, $store, $shippingAddress, $locale),
            );
        } catch (LockTimeoutException $exception) {
            throw new CheckoutInProgress($exception);
        }
    }

    /**
     * @param  array<string, string>  $shippingAddress
     */
    private function reuseOrStart(User $user, Store $store, array $shippingAddress, string $locale): StartedCheckout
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

        // Missing settings fail here, before the old order ends or stock is reserved.
        $pages = CheckoutPages::of($store, $locale);
        $paymentMethodConfigurationId = $this->paymentMethodConfigurationId();

        if ($pendingOrder !== null) {
            $this->closeUnpaidOrder->handle($pendingOrder, OrderStatusReason::CustomerAbandoned, OrderActorType::Customer, $user->id);
        }

        $order = $this->createOrder($user, $store, $shippingAddress);

        return new StartedCheckout($this->openPaymentPage($order, $pages, $paymentMethodConfigurationId), isReused: false);
    }

    private function isReusable(Order $pendingOrder, CheckoutQuote $quote): bool
    {
        $mustLastUntil = now()->addMinutes(config('commerce.checkout_reuse_min_minutes_left'));

        return $pendingOrder->cart_hash === CartHash::of($quote->cart->quantities())
            && $pendingOrder->grand_total_cents === $quote->totals->grandTotalCents
            && $pendingOrder->checkout_url !== null
            && $pendingOrder->reserved_until->greaterThanOrEqualTo($mustLastUntil);
    }

    /**
     * @throws RuntimeException when STRIPE_PMC_ID is not set
     */
    private function paymentMethodConfigurationId(): string
    {
        $configurationId = (string) config('services.stripe.payment_method_configuration');

        if ($configurationId === '') {
            throw new RuntimeException('STRIPE_PMC_ID is not configured, so no payment page can be opened.');
        }

        return $configurationId;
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
     * @throws ApiException STORE_UNAVAILABLE or TOO_MANY_REQUESTS when the order ended meanwhile
     */
    private function openPaymentPage(Order $order, CheckoutPages $pages, string $paymentMethodConfigurationId): Order
    {
        $request = CheckoutSessionRequest::forOrder($order, $pages, $paymentMethodConfigurationId);

        try {
            $session = $this->stripe->createCheckoutSession($request);
        } catch (PaymentProviderUnavailable $exception) {
            $this->expireOrder->handle($order, reason: null);

            throw $exception;
        }

        $savedOrder = $this->savePaymentPage($order, [
            'stripe_checkout_session_id' => $session['id'],
            'checkout_url' => $session['url'],
            'reserved_until' => $request->expiresAt,
        ]);

        if ($savedOrder->status !== OrderStatus::PendingPayment) {
            throw $this->refusalForEndedOrder($savedOrder);
        }

        return $savedOrder;
    }

    /**
     * Saves the page under the order's lock, also when the order ended while Stripe was answering:
     * a late payment is only refunded when the session is known. Whoever ends the order under the
     * same lock therefore sees either no page yet or this one.
     *
     * @param  array<string, mixed>  $page
     * @return Order the order as it is now
     */
    private function savePaymentPage(Order $order, array $page): Order
    {
        return DB::transaction(function () use ($order, $page): Order {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $locked->update($page);

            return $locked;
        });
    }

    /**
     * The store is read again: it may have been suspended since this request found it sellable.
     * A store that still sells means that trying again works.
     */
    private function refusalForEndedOrder(Order $order): ApiException
    {
        $store = Store::query()->findOrFail($order->store_id);

        return $store->canSell() ? new CheckoutInProgress : new StoreUnavailable($store);
    }
}
