<?php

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
        // The Vue app logs in with a session cookie (Sanctum SPA authentication)
        $middleware->statefulApi();

        // The phone app reaches Laravel through the Caddy HTTPS proxy inside Docker:
        // trust only the Docker network, so the login limits count each phone, not the proxy
        $middleware->trustProxies(at: ['172.16.0.0/12']);

        $middleware->alias([
            'role'         => \App\Http\Middleware\EnsureRole::class,
            'log.activity' => \App\Http\Middleware\LogActivity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
