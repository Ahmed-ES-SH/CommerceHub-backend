<?php

use App\Domain\Stores\Models\Store;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
 * What the isolation tests share. They compare their rows with Laravel's own list of routes, so that
 * a new route without a row fails.
 */

/**
 * The API routes that pass the filter, each as "METHOD uri".
 *
 * @param  (Closure(ApiRoute): bool)|null  $filter
 * @return list<string>
 */
function apiRouteList(?Closure $filter = null): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/') && ($filter === null || $filter($route))) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $routes[] = "{$method} {$route->uri()}";
            }
        }
    }

    return $routes;
}

/**
 * Whether the route belongs to the area, by its address or by its gate: one without the other is a
 * mistake that the tests have to see.
 */
function isInArea(ApiRoute $route, string $area): bool
{
    return str_starts_with($route->uri(), "api/{$area}/") || in_array($area, $route->gatherMiddleware(), true);
}

/**
 * The request to a "METHOD uri" route, with the ids put in its address in order.
 *
 * @param  list<int|string>  $ids
 * @return array{string, string} the method and the address
 */
function requestFor(string $route, array $ids): array
{
    [$method, $uri] = explode(' ', $route);
    $address = preg_replace_callback('/\{\w+\}/', function () use (&$ids): string {
        return (string) array_shift($ids);
    }, $uri);

    return [$method, "/{$address}"];
}

/**
 * Fails naming each route that has no row, and each row that has no route.
 *
 * @param  list<string>  $rows
 * @param  list<string>  $routes
 */
function expectRowForEveryRoute(array $rows, array $routes): void
{
    $missing = array_values(array_diff($routes, $rows));
    $stale = array_values(array_diff($rows, $routes));

    expect($missing)->toBe([], 'No row for: '.implode(', ', $missing))
        ->and($stale)->toBe([], 'No route for: '.implode(', ', $stale));
}

/**
 * What a request could change of the store's, as the database holds it.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function storeRecords(Store $store): array
{
    $records = [];

    foreach (['products', 'product_variants', 'product_images', 'inventory_movements', 'coupons', 'orders'] as $table) {
        $records[$table] = DB::table($table)->where('store_id', $store->id)->orderBy('id')->get()
            ->map(fn (stdClass $row): array => (array) $row)->all();
    }

    return $records;
}
