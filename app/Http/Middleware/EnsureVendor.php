<?php

namespace App\Http\Middleware;

use App\Domain\Stores\Models\Store;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admits only store owners and binds their store into the container, so vendor controllers
 * receive it by type-hinting Store. Vendor routes never take a store id (research R15).
 */
class EnsureVendor
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $store = $request->user()?->store;

        abort_if($store === null, 403, 'Only store owners can do this.');

        app()->instance(Store::class, $store);

        return $next($request);
    }
}
