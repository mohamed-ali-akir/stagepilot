<?php

use App\Http\Middleware\BlockDemo;
use App\Http\Middleware\EnsureOnboarded;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // the Vue module calls /api/v1 with the session cookie of the logged-in student (Sanctum "SPA" mode)
        $middleware->statefulApi();

        // A password change (or a reset by email) closes the sessions open on the other devices: each session
        // remembers a fingerprint of the password it was opened with, checked at every request.
        $middleware->authenticateSessions();

        // CSP, HSTS, X-Frame-Options... on every response, API and error pages included. First of the list: the
        // answers given by the middlewares after it (maintenance page, CORS preflight, request too big) get them too.
        $middleware->prepend(SecurityHeaders::class);

        $middleware->alias([
            'onboarded' => EnsureOnboarded::class,
            'not-demo' => BlockDemo::class,
            'abilities' => CheckAbilities::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
