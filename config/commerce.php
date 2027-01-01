<?php

use App\Domain\Payments\Handlers\AsyncPaymentFailed;
use App\Domain\Payments\Handlers\CheckoutSessionCompleted;
use App\Domain\Payments\Handlers\CheckoutSessionExpired;
use App\Domain\Payments\Handlers\RefundUpdated;

return [

    /*
    |--------------------------------------------------------------------------
    | Order totals
    |--------------------------------------------------------------------------
    |
    | Rates and amounts used by the totals calculation (spec §8.1). Money is in integer cents and
    | rates in basis points; each order snapshots the rates it was priced with.
    |
    */

    'tax_bps' => 1400,
    'shipping_cents' => 1500,
    'free_shipping_threshold_cents' => 30000,
    'platform_fee_bps' => 500,
    'vendor_funds_hold_days' => 7, // Ledger sale credits become available after this hold.

    /*
    |--------------------------------------------------------------------------
    | Cart and checkout
    |--------------------------------------------------------------------------
    */

    'cart_max_quantity' => 10,
    'checkout_session_minutes' => 31, // Stripe's minimum is 30, measured when it receives the request.
    'checkout_reuse_min_minutes_left' => 5,
    'checkout_lock_wait_seconds' => 10, // How long a second tab waits for the first one's payment page.
    'stale_order_grace_minutes' => 5, // Stripe's own webhook gets this long before orders:expire-stale steps in.
    'stale_order_batch_size' => 100, // Orders one run of orders:expire-stale ends at most.
    'reconcile_min_age_minutes' => 10, // A queued job and its retries get this long before payments:reconcile steps in.
    'reconcile_max_age_days' => 3, // payments:reconcile gives up on older events and refunds.

    /*
    |--------------------------------------------------------------------------
    | Stores
    |--------------------------------------------------------------------------
    |
    | A rejected store may be resubmitted this many times per window (OQ-9 default). Font keys
    | mirror the frontend's font registry, which owns the list (owner decision 2026-12-09).
    | COMMERCE_FONTS replaces the list below; when it is missing or blank, the list stands.
    |
    */

    'store_resubmit_limit' => [
        'attempts' => 3,
        'window_hours' => 24,
    ],

    'fonts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('COMMERCE_FONTS')),
    ))) ?: ['zilla-slab', 'young-serif', 'big-shoulders', 'courier-prime', 'silkscreen', 'fredoka'],

    /*
    |--------------------------------------------------------------------------
    | Demo
    |--------------------------------------------------------------------------
    |
    | Whether the three public demo logins work. DEMO_ENABLED is "true" or "false"; missing or blank
    | means on when APP_ENV is local and off elsewhere. The frontend reads its own DEMO_ENABLED the
    | same way, and the two must agree.
    |
    */

    'demo' => [
        'enabled' => filled(env('DEMO_ENABLED')) ? env('DEMO_ENABLED') === true : env('APP_ENV') === 'local',
    ],

    /*
    |--------------------------------------------------------------------------
    | Catalog
    |--------------------------------------------------------------------------
    */

    'low_stock_max' => 5, // A variant with 1 to this many units available is low on stock.

    /*
    |--------------------------------------------------------------------------
    | Images
    |--------------------------------------------------------------------------
    |
    | Product images and store logos are written to this disk: "r2" (Cloudflare
    | R2) in production and "public" in local development (research R11).
    | Sizes are output widths (products) or bounding boxes (logos), in pixels.
    | max_pixels caps width × height before decoding. GD needs about 14 MB per
    | megapixel here, so 12 MP needs the 256M memory_limit set in
    | docker/php/commercehub.ini; raise both together.
    |
    */

    'image' => [
        'disk' => env('IMAGES_DISK', 'r2'),
        'product_sizes' => [400, 800, 1600],
        'logo_sizes' => [128, 512],
        'max_kb' => [
            'product' => 4096,
            'logo' => 2048,
        ],
        'max_pixels' => 12_000_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limits
    |--------------------------------------------------------------------------
    |
    | Requests allowed per window for each named limiter (contracts/README.md §Rate limits).
    |
    */

    'rate_limits' => [
        'auth' => ['per_minute' => 10],
        'cart-preview' => ['per_minute' => 60],
        'availability' => ['per_minute' => 60],
        'search' => ['per_minute' => 60],
        'checkout-quote' => ['per_minute' => 60],
        'checkout' => ['per_minute' => 10],
        'store-registration' => ['per_hour' => 5],
        'store-slug-check' => ['per_minute' => 60],
        'newsletter' => ['per_minute' => 5, 'per_hour' => 20],
        'unsubscribe-page' => ['per_minute' => 60],
        'unsubscribe' => ['per_hour' => 20],
        'email-code' => ['cooldown_seconds' => 30, 'per_hour' => 5, 'per_hour_per_address' => 10],
        'account-credentials' => ['per_minute' => 5, 'per_hour' => 20],
        'authenticated' => ['per_minute' => 120],
    ],

    /*
    |--------------------------------------------------------------------------
    | Email confirmation code
    |--------------------------------------------------------------------------
    */

    'email_code' => [
        'minutes' => 15,
        'max_tries' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook handlers
    |--------------------------------------------------------------------------
    |
    | Stripe event type => PaymentEventHandler class. ProcessPaymentEvent marks an event of an
    | unlisted type as "ignored". Story phases register their handlers here (research R7).
    |
    */

    'webhook_handlers' => [
        'checkout.session.completed' => CheckoutSessionCompleted::class,
        'checkout.session.async_payment_succeeded' => CheckoutSessionCompleted::class,
        'checkout.session.async_payment_failed' => AsyncPaymentFailed::class,
        'checkout.session.expired' => CheckoutSessionExpired::class,
        'refund.created' => RefundUpdated::class,
        'refund.updated' => RefundUpdated::class,
        'refund.failed' => RefundUpdated::class,
    ],

];
