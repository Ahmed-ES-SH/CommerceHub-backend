<?php

namespace App\Providers;

use Dedoc\Scramble\Scramble;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->hideApiDocsInProduction();

        $this->app->singleton(StripeClient::class, function (): StripeClient {
            // stripe-php has no timeout option on the client: every client shares this HTTP client.
            CurlClient::instance()
                ->setTimeout(config('services.stripe.timeout_seconds'))
                ->setConnectTimeout(config('services.stripe.connect_timeout_seconds'));

            return new StripeClient([
                'api_key' => config('services.stripe.secret'),
                'max_network_retries' => 0, // A retry would start the time limit again.
            ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        // Bcrypt refuses to hash a NUL character.
        Password::defaults(fn () => Password::min(8)->rules('not_regex:/\x00/'));

        $this->refuseTokensOfSwitchedOffDemoLogins();
        $this->defineRateLimiters();
    }

    /**
     * A demo login that signed in before the demo was switched off answers 401 from then on.
     */
    private function refuseTokensOfSwitchedOffDemoLogins(): void
    {
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && ! $token->tokenable?->isSwitchedOffDemoLogin(),
        );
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
     * the user (userLimitKey). Store resubmission is a domain rule, not a limiter.
     */
    private function defineRateLimiters(): void
    {
        $limits = config('commerce.rate_limits');

        foreach (['auth', 'cart-preview', 'availability', 'search', 'unsubscribe-page'] as $perIpLimiter) {
            RateLimiter::for($perIpLimiter, fn (Request $request) => Limit::perMinute($limits[$perIpLimiter]['per_minute'])->by($request->ip()));
        }

        foreach (['checkout-quote', 'checkout', 'store-slug-check'] as $perUserLimiter) {
            RateLimiter::for($perUserLimiter, fn (Request $request) => Limit::perMinute($limits[$perUserLimiter]['per_minute'])->by($this->userLimitKey($request)));
        }

        RateLimiter::for('store-registration', fn (Request $request) => Limit::perHour($limits['store-registration']['per_hour'])->by($this->userLimitKey($request)));

        RateLimiter::for('newsletter', fn (Request $request) => [
            Limit::perMinute($limits['newsletter']['per_minute'])->by('minute:'.$request->ip()),
            Limit::perHour($limits['newsletter']['per_hour'])->by('hour:'.$request->ip()),
        ]);

        RateLimiter::for('unsubscribe', fn (Request $request) => Limit::perHour($limits['unsubscribe']['per_hour'])->by($request->ip()));

        // Only the wait between two resends: SendEmailCode counts the hourly limits, because
        // registration and email changes send codes too.
        RateLimiter::for('email-code', fn (Request $request) => Limit::perSecond(1, $limits['email-code']['cooldown_seconds'])->by($this->userLimitKey($request)));

        // Stops someone with a stolen session from guessing the current password.
        RateLimiter::for('account-credentials', fn (Request $request) => $request->hasAny(['email', 'password']) ? [
            Limit::perMinute($limits['account-credentials']['per_minute'])->by('minute:'.$this->userLimitKey($request)),
            Limit::perHour($limits['account-credentials']['per_hour'])->by('hour:'.$this->userLimitKey($request)),
        ] : Limit::none());

        RateLimiter::for('authenticated', fn (Request $request) => Limit::perMinute($limits['authenticated']['per_minute'])->by($this->userLimitKey($request) ?: $request->ip()));
    }

    /**
     * Whom a limit of signed-in users counts. Everyone shares a demo login, so each of its visitors
     * is counted apart, by IP address.
     */
    private function userLimitKey(Request $request): int|string|null
    {
        $user = $request->user();

        return $user?->demo_role === null ? $user?->id : "{$user->id}|{$request->ip()}";
    }
}
