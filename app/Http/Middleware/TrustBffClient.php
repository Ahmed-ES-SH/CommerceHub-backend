<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replaces the request IP with the shopper's IP forwarded by the Next.js BFF, but only when the
 * request proves it comes from the BFF (NFR-SEC-3, research R5). Rate limiters and logs then key
 * on the real client, not on the BFF host.
 */
class TrustBffClient
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $clientIp = $request->header('X-Client-IP');

        if ($this->isFromBff($request) && filter_var($clientIp, FILTER_VALIDATE_IP) !== false) {
            $request->server->set('REMOTE_ADDR', $clientIp);
        }

        return $next($request);
    }

    private function isFromBff(Request $request): bool
    {
        $sharedSecret = (string) config('services.bff.shared_secret');

        return $sharedSecret !== '' && hash_equals($sharedSecret, (string) $request->header('X-BFF-Secret'));
    }
}
