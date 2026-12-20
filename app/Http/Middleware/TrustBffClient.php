<?php

namespace App\Http\Middleware;

use App\Support\ApiErrorResponse;
use App\Support\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admits only requests that prove they come from the Next.js BFF, then replaces the request IP with
 * the shopper's IP the BFF forwards (NFR-SEC-3, research R5). Rate limiters and logs then key on the
 * real client, not on the BFF host. It runs before authentication and throttling (bootstrap/app.php).
 */
class TrustBffClient
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $sharedSecret = (string) config('services.bff.shared_secret');

        if ($sharedSecret === '') {
            return $this->handleWithoutConfiguredSecret($request, $next);
        }

        if (! hash_equals($sharedSecret, (string) $request->header('X-BFF-Secret'))) {
            return $this->reject();
        }

        $clientIp = $request->header('X-Client-IP');

        if (filter_var($clientIp, FILTER_VALIDATE_IP) !== false) {
            $request->server->set('REMOTE_ADDR', $clientIp);
        }

        return $next($request);
    }

    /**
     * Developers may work without a secret; a deployment that lost it must fail closed and loudly.
     *
     * @param  Closure(Request): (Response)  $next
     */
    private function handleWithoutConfiguredSecret(Request $request, Closure $next): Response
    {
        if (app()->environment('local', 'testing')) {
            return $next($request);
        }

        $this->logMissingSecret();

        return $this->reject();
    }

    /**
     * At most once a minute, because any visitor can trigger it. A cache that is down must not turn
     * the rejection into a 500, so then every request is logged.
     */
    private function logMissingSecret(): void
    {
        $isFirstThisMinute = rescue(fn () => Cache::add('bff-secret-missing-logged', true, 60), true, report: false);

        if ($isFirstThisMinute) {
            Log::critical('BFF_SHARED_SECRET is not configured, so the API rejects every BFF request. Set the same value here and in the frontend.');
        }
    }

    /**
     * Returned, not thrown: anyone on the internet can trigger it, and a thrown error is logged.
     */
    private function reject(): Response
    {
        return ApiErrorResponse::make(ErrorCode::BffRequired, 'Only the CommerceHub web app can call this API.');
    }
}
