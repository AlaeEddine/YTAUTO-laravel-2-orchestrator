<?php

use App\Http\Middleware\AllowlistGuard;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        web: __DIR__.'/../routes/web.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
        // Every dashboard / Livewire request passes through the optional
        // IP allowlist guard. It is open by default and can be locked down
        // with PIPELINE_ADMIN_IPS (see config/pipeline.php and README).
        //
        $middleware->web(append: [
            AllowlistGuard::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
