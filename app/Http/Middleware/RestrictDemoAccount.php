<?php

namespace App\Http\Middleware;

use App\Domain\Identity\Enums\DemoRole;
use App\Support\ApiErrorResponse;
use App\Support\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the three demo logins may not do, because anyone can sign in as them (FR-ID-3, US-DEMO-03).
 * The demo admin changes nothing but its cart. The demo customer and seller can't add pictures to
 * public pages or put anything in the admin's queues. It looks at `demo_role`, not `is_demo`, which
 * also marks seeded people.
 */
class RestrictDemoAccount
{
    /**
     * Changes the demo admin can still make. Signing in merges the guest cart.
     */
    private const array AdminOpenRoutes = ['auth.logout', 'cart.*'];

    private const array RestrictedRoutes = [
        'stores.store',
        'vendor.store.logo.*',
        'vendor.products.images.store',
        'vendor.products.images.destroy',
        'vendor.products.featured-nomination',
    ];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $role = $request->user()->demo_role;

        // Returned, not thrown: anyone can trigger it, and a thrown error is logged.
        if ($role === DemoRole::Admin) {
            if (! $request->isMethodSafe() && ! $request->routeIs(...self::AdminOpenRoutes)) {
                return ApiErrorResponse::make(ErrorCode::DemoReadOnly, 'The demo admin can look around but cannot change anything.');
            }
        } elseif ($role !== null && $request->routeIs(...self::RestrictedRoutes)) {
            return ApiErrorResponse::make(ErrorCode::DemoRestricted, 'Demo accounts cannot do this.');
        }

        return $next($request);
    }
}
