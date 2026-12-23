<?php

namespace App\Http\Middleware;

use App\Domain\Stores\Exceptions\StoreNotWritable;
use App\Domain\Stores\Models\Store;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks mutations by a suspended store (FR-008). Runs after EnsureVendor on the vendor group;
 * reads always pass, and routes that stay open while suspended (fulfillment updates) opt out with
 * `withoutMiddleware(EnsureStoreWritable::class)`.
 */
class EnsureStoreWritable
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && ! app(Store::class)->isWritable()) {
            throw new StoreNotWritable;
        }

        return $next($request);
    }
}
