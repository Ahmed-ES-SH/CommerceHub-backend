<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/helpers.php';

/*
 * Whom each area of the API refuses (FR-002, SC-007), for every route that Laravel lists, so a new
 * route is checked without a row here. Only a new public one is added to publicApiRoutes(). The ids
 * sent name nothing: the gates answer before a record is looked up.
 */

/**
 * @return list<string> the API routes that anyone may call without signing in
 */
function publicApiRoutes(): array
{
    return [
        'POST api/auth/register',
        'POST api/auth/login',
        'POST api/auth/forgot-password',
        'POST api/auth/reset-password',
        'GET api/home',
        'GET api/stores',
        'GET api/stores/{slug}',
        'GET api/stores/{slug}/page-data',
        'GET api/stores/{slug}/products',
        'GET api/stores/{slug}/products/{productSlug}',
        'GET api/categories',
        'GET api/search',
        'GET api/variants/availability',
        'POST api/cart/preview',
        'POST api/stores/{slug}/newsletter',
        'GET api/newsletter/unsubscribe',
        'POST api/newsletter/unsubscribe',
        // Stripe's signature is its sign-in.
        'POST api/webhooks/stripe',
    ];
}

/**
 * Calls each route and names those that answer anything but the refusal.
 *
 * @param  list<string>  $routes
 * @return list<string>
 */
function routesNotRefusing(array $routes, int $status, string $code): array
{
    $wrong = [];

    foreach ($routes as $route) {
        [$method, $address] = requestFor($route, array_fill(0, substr_count($route, '{'), 999999));
        $response = test()->json($method, $address);

        if ($response->status() !== $status || $response->json('code') !== $code) {
            $wrong[] = "{$route} answered {$response->status()} ".Str::limit((string) $response->getContent(), 80);
        }
    }

    return $wrong;
}

it('answers 401 to a guest on every route that is not public', function () {
    $private = array_values(array_diff(apiRouteList(), publicApiRoutes()));

    expect($private)->toContain('GET api/me', 'GET api/vendor/store', 'GET api/admin/users')
        ->and(routesNotRefusing($private, 401, 'UNAUTHENTICATED'))->toBe([]);
});

it('names as public only routes that exist', function () {
    expect(array_values(array_diff(publicApiRoutes(), apiRouteList())))->toBe([]);
});

it('answers 403 on every admin route to anyone but a platform admin', function (Closure $makeUser) {
    Sanctum::actingAs($makeUser());
    $routes = apiRouteList(fn (ApiRoute $route) => isInArea($route, 'admin'));

    expect($routes)->toContain('GET api/admin/users', 'GET api/admin/alerts')
        ->and(routesNotRefusing($routes, 403, 'FORBIDDEN'))->toBe([]);
})->with([
    'a shopper without a store' => [fn () => User::factory()->create()],
    'a seller' => [fn () => Store::factory()->sellable()->create()->owner],
]);

it('answers 403 on every seller route to a shopper without a store', function () {
    Sanctum::actingAs(User::factory()->create());
    $routes = apiRouteList(fn (ApiRoute $route) => isInArea($route, 'vendor'));

    expect($routes)->toContain('GET api/vendor/store', 'POST api/vendor/products')
        ->and(routesNotRefusing($routes, 403, 'FORBIDDEN'))->toBe([]);
});
