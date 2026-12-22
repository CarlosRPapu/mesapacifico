<?php

use App\Http\Middleware\EnsurePinVerified;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureServiceActive;
use App\Http\Middleware\LocalHttpSessionCompatibility;
use App\Http\Middleware\PreventHtmlResponseCache;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(LocalHttpSessionCompatibility::class);
        $middleware->append(PreventHtmlResponseCache::class);

        $middleware->alias([
            'role' => EnsureRole::class,
            'pin' => EnsurePinVerified::class,
            'service' => EnsureServiceActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
