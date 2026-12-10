<?php

use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureStoreWritable;
use App\Http\Middleware\EnsureVendor;
use App\Http\Middleware\TrustBffClient;
use App\Support\ApiErrorResponse;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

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
            'store.writable' => EnsureStoreWritable::class,
        ]);

        // The client IP must be known before throttling, and the store must be bound
        // (EnsureVendor, after authentication) before EnsureStoreWritable reads it.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: TrustBffClient::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: EnsureVendor::class);
        $middleware->appendToPriorityList(after: EnsureVendor::class, append: EnsurePlatformAdmin::class);
        $middleware->appendToPriorityList(after: EnsurePlatformAdmin::class, append: EnsureStoreWritable::class);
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
