<?php

namespace App\Http\Middleware;

use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a change sent from a page that shows another store, such as a tab left open for a deleted
 * one, when the request names it in `store_id`. The field only checks: the store is always the one
 * EnsureVendor bound.
 */
class EnsureSameStore
{
    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws ApiException STORE_CHANGED
     */
    public function handle(Request $request, Closure $next): Response
    {
        $input = $request->validate(['store_id' => ['sometimes', 'integer']]);

        if (isset($input['store_id']) && (int) $input['store_id'] !== app(Store::class)->id) {
            throw new ApiException(ErrorCode::StoreChanged, 'This change was sent for a store that is no longer yours.');
        }

        return $next($request);
    }
}
