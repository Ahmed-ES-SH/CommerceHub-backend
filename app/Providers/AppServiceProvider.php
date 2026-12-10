<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->hideApiDocsInProduction();

        $this->app->singleton(StripeClient::class, fn () => new StripeClient([
            'api_key' => config('services.stripe.secret'),
        ]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        $this->defineRateLimiters();
    }

    /**
     * Keeps Scramble's /docs/api and /docs/api.json unregistered in production, so they answer
     * 404 there (research R14). It must run during register(): Scramble reads the flag while it
     * boots, before this provider's boot().
     */
    private function hideApiDocsInProduction(): void
    {
        if ($this->app->isProduction()) {
            Scramble::ignoreDefaultRoutes();
        }
    }

    /**
     * Named limiters from contracts/README.md §Rate limits. Public limiters key on the client IP,
     * which TrustBffClient has already replaced with the shopper's IP; authenticated ones key on
     * the user. Store resubmission is a domain rule, not a limiter.
     */
    private function defineRateLimiters(): void
    {
        $limits = config('commerce.rate_limits');

        foreach (['auth', 'cart-preview', 'availability', 'search'] as $perIpLimiter) {
            RateLimiter::for($perIpLimiter, fn (Request $request) => Limit::perMinute($limits[$perIpLimiter]['per_minute'])->by($request->ip()));
        }

        RateLimiter::for('checkout', fn (Request $request) => Limit::perMinute($limits['checkout']['per_minute'])->by($request->user()?->id));

        RateLimiter::for('store-registration', fn (Request $request) => Limit::perHour($limits['store-registration']['per_hour'])->by($request->user()?->id));

        RateLimiter::for('newsletter', fn (Request $request) => [
            Limit::perMinute($limits['newsletter']['per_minute'])->by('minute:'.$request->ip()),
            Limit::perHour($limits['newsletter']['per_hour'])->by('hour:'.$request->ip()),
        ]);

        RateLimiter::for('authenticated', fn (Request $request) => Limit::perMinute($limits['authenticated']['per_minute'])->by($request->user()?->id ?: $request->ip()));
    }
}
