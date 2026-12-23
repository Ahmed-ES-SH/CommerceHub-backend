<?php

use App\Http\Middleware\BlockDemoMutations;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSameStore;
use App\Http\Middleware\EnsureStoreWritable;
use App\Http\Middleware\EnsureVendor;
use App\Http\Middleware\TrustBffClient;
use App\Support\ApiErrorResponse;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'bff' => TrustBffClient::class,
            'vendor' => EnsureVendor::class,
            'admin' => EnsurePlatformAdmin::class,
            'demo.readonly' => BlockDemoMutations::class,
            'store.writable' => EnsureStoreWritable::class,
            'store.same' => EnsureSameStore::class,
        ]);

        // The API has no login page to send guests to; without this, a request that does not ask for
        // JSON fails on the missing `login` route instead of getting a 401.
        $middleware->redirectGuestsTo(null);

        // The BFF check comes before authentication and throttling (which needs the client IP), and
        // the store must be bound (EnsureVendor, after authentication) before EnsureStoreWritable
        // reads it. The demo block follows the admin check and, like it, comes before route model
        // binding, so it refuses a change whatever record the request names.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: TrustBffClient::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: EnsureVendor::class);
        $middleware->appendToPriorityList(after: EnsureVendor::class, append: EnsurePlatformAdmin::class);
        $middleware->appendToPriorityList(after: EnsurePlatformAdmin::class, append: EnsureStoreWritable::class);
        $middleware->appendToPriorityList(after: EnsurePlatformAdmin::class, append: BlockDemoMutations::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(
            fn (Throwable $exception, Request $request) => $request->is('api/*')
                ? ApiErrorResponse::fromThrowable($exception)
                : null,
        );
    })->create();
