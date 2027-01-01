<?php

use App\Http\Controllers\Api\Admin\AlertController;
use App\Http\Controllers\Api\Admin\CategoryController;
use App\Http\Controllers\Api\Admin\FeaturedController;
use App\Http\Controllers\Api\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\Admin\PayoutController as AdminPayoutController;
use App\Http\Controllers\Api\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\Admin\StatsController as AdminStatsController;
use App\Http\Controllers\Api\Admin\StoreController as AdminStoreController;
use App\Http\Controllers\Api\Admin\StoreReviewController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\Customer\AuthController;
use App\Http\Controllers\Api\Customer\CartController;
use App\Http\Controllers\Api\Customer\CheckoutController;
use App\Http\Controllers\Api\Customer\EmailCodeController;
use App\Http\Controllers\Api\Customer\MeController;
use App\Http\Controllers\Api\Customer\OrderController;
use App\Http\Controllers\Api\Customer\OrderStatusController;
use App\Http\Controllers\Api\Customer\PasswordResetController;
use App\Http\Controllers\Api\Customer\StoreController as CustomerStoreController;
use App\Http\Controllers\Api\Customer\StoreSlugController;
use App\Http\Controllers\Api\Public\CartPreviewController;
use App\Http\Controllers\Api\Public\CategoryTreeController;
use App\Http\Controllers\Api\Public\HomeController;
use App\Http\Controllers\Api\Public\NewsletterController;
use App\Http\Controllers\Api\Public\ProductPageController;
use App\Http\Controllers\Api\Public\SearchController;
use App\Http\Controllers\Api\Public\StoreDirectoryController;
use App\Http\Controllers\Api\Public\StorefrontController;
use App\Http\Controllers\Api\Public\VariantAvailabilityController;
use App\Http\Controllers\Api\Vendor\BalanceController;
use App\Http\Controllers\Api\Vendor\CouponController;
use App\Http\Controllers\Api\Vendor\InventoryMovementController;
use App\Http\Controllers\Api\Vendor\NewsletterSubscriberController;
use App\Http\Controllers\Api\Vendor\OrderController as VendorOrderController;
use App\Http\Controllers\Api\Vendor\PageController;
use App\Http\Controllers\Api\Vendor\ProductController;
use App\Http\Controllers\Api\Vendor\ProductImageController;
use App\Http\Controllers\Api\Vendor\ProductOptionRenameController;
use App\Http\Controllers\Api\Vendor\ProductStockAdjustmentController;
use App\Http\Controllers\Api\Vendor\StatsController as VendorStatsController;
use App\Http\Controllers\Api\Vendor\StockAdjustmentController;
use App\Http\Controllers\Api\Vendor\StoreController as VendorStoreController;
use App\Http\Controllers\Api\Vendor\StoreLogoController;
use App\Http\Controllers\Api\Vendor\VariantController;
use App\Http\Controllers\Api\Webhooks\StripeWebhookController;
use App\Http\Middleware\EnsureStoreWritable;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes (contracts/README.md §Base and groups)
|--------------------------------------------------------------------------
|
| Public, customer, vendor and admin routes are called only by the Next.js BFF: TrustBffClient
| runs first and answers 403 BFF_REQUIRED without the shared secret. Vendor routes never take a
| store id: EnsureVendor binds the user's store.
| Stripe webhooks are verified by signature and never go through the BFF middleware.
|
*/

// Public
Route::middleware('bff')->group(function () {
    Route::middleware('throttle:auth')->prefix('auth')->name('auth.')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('forgot-password', [PasswordResetController::class, 'forgot'])->name('forgot-password');
        Route::post('reset-password', [PasswordResetController::class, 'reset'])->name('reset-password');
    });
});

Route::middleware('bff')->name('public.')->group(function () {
    Route::get('home', HomeController::class)->name('home');
    Route::get('stores', StoreDirectoryController::class)->name('stores.index');
    Route::get('stores/{slug}', [StorefrontController::class, 'show'])->name('stores.show');
    Route::get('stores/{slug}/page-data', [StorefrontController::class, 'pageData'])->name('stores.page-data');
    Route::get('stores/{slug}/products', [StorefrontController::class, 'products'])->name('stores.products.index');
    Route::get('stores/{slug}/products/{productSlug}', ProductPageController::class)->name('stores.products.show');
    Route::get('categories', CategoryTreeController::class)->name('categories.index');
    Route::get('search', SearchController::class)->middleware('throttle:search')->name('search');
    Route::get('variants/availability', VariantAvailabilityController::class)->middleware('throttle:availability')->name('variants.availability');
    Route::post('cart/preview', CartPreviewController::class)->middleware('throttle:cart-preview')->name('cart.preview');
    Route::post('stores/{slug}/newsletter', [NewsletterController::class, 'subscribe'])->middleware('throttle:newsletter')->name('stores.newsletter.store');
    Route::get('newsletter/unsubscribe', [NewsletterController::class, 'showUnsubscribe'])->middleware('throttle:unsubscribe-page')->name('newsletter.unsubscribe.show');
    Route::post('newsletter/unsubscribe', [NewsletterController::class, 'unsubscribe'])->middleware('throttle:unsubscribe')->name('newsletter.unsubscribe');
});

// Customer: any logged-in user; demo logins are limited (RestrictDemoAccount)
Route::middleware(['bff', 'auth:sanctum', 'demo.restrict', 'throttle:authenticated'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('auth/email/code', [EmailCodeController::class, 'send'])->middleware('throttle:email-code')->name('auth.email.code');
    Route::post('auth/email/confirm', [EmailCodeController::class, 'confirm'])->name('auth.email.confirm');
    Route::get('me', [MeController::class, 'show'])->name('me');
    Route::patch('me', [MeController::class, 'update'])->middleware('throttle:account-credentials')->name('me.update');
    Route::post('stores', [CustomerStoreController::class, 'store'])->middleware('throttle:store-registration')->name('stores.store');
    // Not under stores/, where the public stores/{slug} would answer it. A typed slash is let through
    // so it gets the 422 of a badly written address, not a 404.
    Route::get('store-slugs/{slug}', StoreSlugController::class)->where('slug', '.*')->middleware('throttle:store-slug-check')->name('store-slugs.show');

    Route::get('cart', [CartController::class, 'show'])->name('cart.show');
    Route::post('cart/merge', [CartController::class, 'merge'])->name('cart.merge');
    Route::put('cart/items/{variantId}', [CartController::class, 'update'])->whereNumber('variantId')->name('cart.items.update');
    Route::delete('cart/items/{variantId}', [CartController::class, 'destroy'])->whereNumber('variantId')->name('cart.items.destroy');

    Route::prefix('checkout/{storeSlug}')->name('checkout.')->group(function () {
        Route::get('quote', [CheckoutController::class, 'quote'])->middleware('throttle:checkout-quote')->name('quote');
        Route::post('/', [CheckoutController::class, 'store'])->middleware('throttle:checkout')->name('store');
    });

    Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('orders/{number}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('orders/{number}/abandon', [OrderController::class, 'abandon'])->middleware('throttle:checkout')->name('orders.abandon');
    Route::get('orders/{number}/status', OrderStatusController::class)->name('orders.status');
    Route::post('orders/{number}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');

    // Vendor: the user's own store; mutations blocked while suspended
    Route::middleware(['vendor', 'store.writable'])->prefix('vendor')->name('vendor.')->group(function () {
        Route::get('store', [VendorStoreController::class, 'show'])->name('store.show');
        Route::middleware('store.same')->group(function () {
            Route::patch('store', [VendorStoreController::class, 'update'])->name('store.update');
            Route::post('store/logo', [StoreLogoController::class, 'update'])->name('store.logo.update');
            Route::delete('store/logo', [StoreLogoController::class, 'destroy'])->name('store.logo.destroy');
            Route::post('store/resubmit', [VendorStoreController::class, 'resubmit'])->name('store.resubmit');

            Route::put('page/draft', [PageController::class, 'updateDraft'])->name('page.draft.update');
            Route::post('page/publish', [PageController::class, 'publish'])->name('page.publish');

            Route::post('products', [ProductController::class, 'store'])->name('products.store');
            Route::patch('products/{product}', [ProductController::class, 'update'])->whereNumber('product')->name('products.update');
            Route::delete('products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->name('products.destroy');
            Route::post('products/{product}/featured-nomination', [ProductController::class, 'nominate'])
                ->whereNumber('product')->name('products.featured-nomination');
            Route::post('products/{product}/images', [ProductImageController::class, 'store'])->whereNumber('product')->name('products.images.store');
            Route::patch('products/{product}/images/{imageId}', [ProductImageController::class, 'update'])
                ->whereNumber('product')->whereNumber('imageId')->name('products.images.update');
            Route::delete('products/{product}/images/{imageId}', [ProductImageController::class, 'destroy'])
                ->whereNumber('product')->whereNumber('imageId')->name('products.images.destroy');
            Route::post('products/{product}/variants', [VariantController::class, 'store'])->whereNumber('product')->name('products.variants.store');
            Route::patch('products/{product}/variants/{variantId}', [VariantController::class, 'update'])
                ->whereNumber('product')->whereNumber('variantId')->name('products.variants.update');
            Route::post('products/{product}/stock-adjustments', [ProductStockAdjustmentController::class, 'store'])
                ->whereNumber('product')->name('products.stock-adjustments.store');
            Route::post('products/{product}/option-renames', [ProductOptionRenameController::class, 'store'])
                ->whereNumber('product')->name('products.option-renames.store');
            Route::post('variants/{variantId}/stock-adjustments', [StockAdjustmentController::class, 'store'])
                ->whereNumber('variantId')->name('variants.stock-adjustments.store');

            Route::post('coupons', [CouponController::class, 'store'])->name('coupons.store');
            Route::patch('coupons/{coupon}', [CouponController::class, 'update'])->whereNumber('coupon')->name('coupons.update');
            Route::delete('coupons/{coupon}', [CouponController::class, 'destroy'])->whereNumber('coupon')->name('coupons.destroy');
        });
        Route::delete('store', [VendorStoreController::class, 'destroy'])->name('store.destroy');
        Route::get('store/history', [VendorStoreController::class, 'history'])->name('store.history');
        Route::get('page', [PageController::class, 'show'])->name('page.show');
        Route::get('balance', [BalanceController::class, 'balance'])->name('balance');
        Route::get('ledger', [BalanceController::class, 'ledger'])->name('ledger');
        Route::get('payouts', [BalanceController::class, 'payouts'])->name('payouts');
        Route::get('stats', [VendorStatsController::class, 'show'])->name('stats.show');
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::get('products/{product}', [ProductController::class, 'show'])->whereNumber('product')->name('products.show');
        Route::get('inventory/movements', [InventoryMovementController::class, 'index'])->name('inventory.movements.index');
        Route::get('coupons', [CouponController::class, 'index'])->name('coupons.index');
        Route::get('coupons/example', [CouponController::class, 'example'])->name('coupons.example');
        Route::get('coupons/{coupon}', [CouponController::class, 'show'])->whereNumber('coupon')->name('coupons.show');
        Route::get('newsletter-subscribers', [NewsletterSubscriberController::class, 'index'])->name('newsletter-subscribers.index');
        Route::get('newsletter-subscribers/export', [NewsletterSubscriberController::class, 'export'])->name('newsletter-subscribers.export');
        Route::get('orders', [VendorOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{number}', [VendorOrderController::class, 'show'])->name('orders.show');
        // A suspended store still has to deliver what it already sold.
        Route::post('orders/{number}/fulfillment', [VendorOrderController::class, 'advance'])
            ->withoutMiddleware(EnsureStoreWritable::class)->name('orders.fulfillment');
        Route::post('orders/{number}/cancel', [VendorOrderController::class, 'cancel'])->name('orders.cancel');
    });

    // Admin: platform admins only
    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::patch('categories/{category}', [CategoryController::class, 'update'])->whereNumber('category')->name('categories.update');
        Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->whereNumber('category')->name('categories.destroy');
        Route::get('stores', [AdminStoreController::class, 'index'])->name('stores.index');
        Route::get('stores/{store}', [AdminStoreController::class, 'show'])->whereNumber('store')->name('stores.show');
        Route::post('stores/{store}/approve', [StoreReviewController::class, 'approve'])->whereNumber('store')->name('stores.approve');
        Route::post('stores/{store}/reject', [StoreReviewController::class, 'reject'])->whereNumber('store')->name('stores.reject');
        Route::post('stores/{store}/suspend', [StoreReviewController::class, 'suspend'])->whereNumber('store')->name('stores.suspend');
        Route::post('stores/{store}/reactivate', [StoreReviewController::class, 'reactivate'])->whereNumber('store')->name('stores.reactivate');
        Route::post('stores/{store}/payouts', [AdminPayoutController::class, 'store'])->whereNumber('store')->name('stores.payouts.store');
        Route::get('orders', [AdminOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show');
        Route::post('orders/{order}/cancel', [AdminOrderController::class, 'cancel'])->name('orders.cancel');
        Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index');
        Route::get('alerts/count', [AlertController::class, 'count'])->name('alerts.count');
        Route::post('alerts/{alert}/resolve', [AlertController::class, 'resolve'])->whereNumber('alert')->name('alerts.resolve');
        Route::get('store-balances', [AdminPayoutController::class, 'balances'])->name('store-balances.index');
        Route::get('payouts', [AdminPayoutController::class, 'index'])->name('payouts.index');
        Route::get('featured', [FeaturedController::class, 'index'])->name('featured.index');
        Route::get('products', [AdminProductController::class, 'index'])->name('products.index');
        Route::post('products/{product}/featured', [FeaturedController::class, 'decision'])->whereNumber('product')->name('products.featured');
        Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('stats', [AdminStatsController::class, 'show'])->name('stats.show');
    });
});

// Integrations: Stripe webhooks (signature verification only)
Route::prefix('webhooks/stripe')->name('webhooks.stripe.')->group(function () {
    Route::post('/', StripeWebhookController::class)->name('platform');
});
