<?php

namespace App\Domain\Checkout\Actions;

use App\Domain\Cart\Data\CartLine;
use App\Domain\Checkout\Data\CheckoutQuote;
use App\Domain\Checkout\Data\StartedCheckout;
use App\Domain\Checkout\Exceptions\CheckoutInProgress;
use App\Domain\Coupons\Actions\ConsumeCoupon;
use App\Domain\Coupons\Enums\CouponRefusal;
use App\Domain\Coupons\Exceptions\CouponRefused;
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
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Turns one store's cart into a pending order with reserved stock and a Stripe payment page
 * (FR-022..FR-024, data-model.md §Flows "Start checkout").
 *
 * A shopper has at most one pending order per store. An unchanged cart and coupon code at an
 * unchanged total get the same order back; anything else replaces it. A refused code stops checkout
 * before the pending order is touched, and a new order takes its coupon's use in the transaction
 * that reserves its stock. The lock makes a second tab wait for the first one's payment page;
 * `orders_one_pending_per_store` still holds if the lock is lost. Stripe is called only before or
 * after the transaction that creates the order. An order that ended while Stripe was opening its
 * page keeps the page's id, but the address is not given out.
 */
class StartCheckout
{
    /**
     * A live request must never lose its lock. The slowest one replaces an order with three Stripe
     * calls (close the old page, read why Stripe refused, open the new page) of 10 seconds each
     * (`services.stripe.timeout_seconds`, never retried). The rest is ample time for the database.
     */
    private const int LOCK_SECONDS = 120;

    private const string FOREIGN_KEY_VIOLATION = '23503';

    public function __construct(
        private QuoteCheckout $quoteCheckout,
        private CloseUnpaidOrder $closeUnpaidOrder,
        private ReserveStock $reserveStock,
        private ConsumeCoupon $consumeCoupon,
        private ExpireOrder $expireOrder,
        private StripeGateway $stripe,
    ) {}

    /**
     * @param  array<string, string>  $shippingAddress  data-model.md `Order.shipping_address`
     * @param  string  $locale  language of the page Stripe sends the shopper back to
     * @param  string|null  $couponCode  as CouponCode::read() gives it
     *
     * @throws ApiException CART_EMPTY, COUPON_INVALID, COUPON_ALREADY_USED, INSUFFICIENT_STOCK,
     *                      STORE_UNAVAILABLE, ORDER_ALREADY_PAID, PAYMENT_PROVIDER_UNAVAILABLE or
     *                      TOO_MANY_REQUESTS
     */
    public function handle(User $user, Store $store, array $shippingAddress, string $locale, ?string $couponCode = null): StartedCheckout
    {
        try {
            return Cache::lock("checkout:{$user->id}:{$store->id}", self::LOCK_SECONDS)->block(
                config('commerce.checkout_lock_wait_seconds'),
                fn (): StartedCheckout => $this->reuseOrStart($user, $store, $shippingAddress, $locale, $couponCode),
            );
        } catch (LockTimeoutException $exception) {
            throw new CheckoutInProgress($exception);
        }
    }

    /**
     * @param  array<string, string>  $shippingAddress
     */
    private function reuseOrStart(User $user, Store $store, array $shippingAddress, string $locale, ?string $couponCode): StartedCheckout
    {
        $quote = $this->orderableQuote($user, $store, $couponCode);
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

        $order = $this->createOrder($user, $store, $shippingAddress, $couponCode);

        return new StartedCheckout($this->openPaymentPage($order, $pages, $paymentMethodConfigurationId), isReused: false);
    }

    /**
     * The quote to order from. A refused code stops checkout here, before anything is closed or made.
     *
     * @throws ApiException CART_EMPTY
     * @throws CouponRefused
     */
    private function orderableQuote(User $user, Store $store, ?string $couponCode): CheckoutQuote
    {
        $quote = $this->quoteCheckout->handle($user, $store, $couponCode);
        $refusal = $quote->couponCheck?->refusal;

        if ($refusal !== null) {
            throw new CouponRefused($refusal, $quote->couponCheck->coupon?->min_subtotal_cents);
        }

        return $quote;
    }

    private function isReusable(Order $pendingOrder, CheckoutQuote $quote): bool
    {
        $mustLastUntil = now()->addMinutes(config('commerce.checkout_reuse_min_minutes_left'));

        return $pendingOrder->cart_hash === $quote->cartHash()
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
     * Creates the order, its snapshot lines, the reservation, the coupon's use and the first history
     * row together. The shared lock on the store orders this against a suspension: either the store
     * is already seen as suspended here, or the suspension sees this order.
     *
     * @param  array<string, string>  $shippingAddress
     */
    private function createOrder(User $user, Store $store, array $shippingAddress, ?string $couponCode): Order
    {
        try {
            return DB::transaction(function () use ($user, $store, $shippingAddress, $couponCode): Order {
                $lockedStore = Store::query()->sharedLock()->findOrFail($store->id);

                if (! $lockedStore->canSell()) {
                    throw new StoreUnavailable($lockedStore);
                }

                $quote = $this->orderableQuote($user, $lockedStore, $couponCode);
                $order = $user->orders()->create($this->orderAttributes($quote, $shippingAddress));
                $order->items()->createMany(array_map($this->itemAttributes(...), $quote->cart->lines));
                $this->reserveStock->handle($order, OrderActorType::Customer, $user->id);
                $this->consumeCouponOf($quote);
                $order->statusChanges()->create([
                    'axis' => OrderStatusAxis::Status,
                    'from_value' => null,
                    'to_value' => OrderStatus::PendingPayment->value,
                    'actor_type' => OrderActorType::Customer,
                    'actor_id' => $user->id,
                ]);

                return $order->refresh();
            });
        } catch (QueryException $exception) {
            throw $this->checkoutErrorFor($exception);
        }
    }

    private function consumeCouponOf(CheckoutQuote $quote): void
    {
        $coupon = $quote->appliedCoupon();

        if ($coupon !== null) {
            $this->consumeCoupon->handle($coupon);
        }
    }

    /**
     * The database refuses a new order when a request came in between; this says which one. Any other
     * failure stays as it is.
     */
    private function checkoutErrorFor(QueryException $exception): Throwable
    {
        $index = $exception instanceof UniqueConstraintViolationException ? $exception->index : null;
        $isCouponDeleted = $exception->getCode() === self::FOREIGN_KEY_VIOLATION
            && str_contains($exception->getMessage(), 'orders_coupon_foreign');

        return match (true) {
            $index === 'orders_one_pending_per_store' => new CheckoutInProgress($exception),
            $index === 'orders_coupon_once_per_customer' => new CouponRefused(CouponRefusal::Used, previous: $exception),
            $isCouponDeleted => new CouponRefused(CouponRefusal::NotValid, previous: $exception),
            default => $exception,
        };
    }

    /**
     * @param  array<string, string>  $shippingAddress
     * @return array<string, mixed>
     */
    private function orderAttributes(CheckoutQuote $quote, array $shippingAddress): array
    {
        $totals = $quote->totals;
        $coupon = $quote->appliedCoupon();

        return [
            'store_id' => $quote->cart->store->id,
            'subtotal_cents' => $totals->subtotalCents,
            'discount_cents' => $totals->discountCents,
            'coupon_id' => $coupon?->id,
            'coupon_code' => $coupon?->code,
            'shipping_cents' => $totals->shippingCents,
            'tax_cents' => $totals->taxCents,
            'grand_total_cents' => $totals->grandTotalCents,
            'platform_fee_cents' => $totals->platformFeeCents,
            'tax_rate_bps' => $totals->taxRateBps,
            'platform_fee_bps' => $totals->platformFeeBps,
            'shipping_address' => $shippingAddress,
            'cart_hash' => $quote->cartHash(),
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
