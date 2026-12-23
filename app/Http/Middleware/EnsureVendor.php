<?php

namespace App\Http\Middleware;

use App\Domain\Stores\Exceptions\NotAStoreOwner;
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

        if ($store === null) {
            throw new NotAStoreOwner;
        }

        app()->instance(Store::class, $store);

        return $next($request);
    }
}
