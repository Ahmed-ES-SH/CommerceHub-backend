<?php

namespace App\Http\Middleware;

use App\Support\ApiErrorResponse;
use App\Support\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the demo admin look at everything and change nothing, because anyone can sign in as it
 * (FR-ID-3). It runs after EnsurePlatformAdmin, so anyone else still gets the plain refusal.
 */
class BlockDemoMutations
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && $request->user()->demo_role !== null) {
            // Returned, not thrown: anyone can trigger it, and a thrown error is logged.
            return ApiErrorResponse::make(ErrorCode::DemoReadOnly, 'The demo admin can look around but cannot change anything.');
        }

        return $next($request);
    }
}
