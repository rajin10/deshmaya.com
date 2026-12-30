<?php

use App\Http\Middleware\CountPageView;
use App\Http\Middleware\ScalarOldInput;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // TrimStrings strips NBSP/ZWSP too, so an invisible-only
        // quote note became an empty clear before the controller
        // guard could reject it. That endpoint trims itself.
        $middleware->trimStrings(except: [
            fn (Request $request): bool => $request->is('quotes/*/details'),
        ]);
        $middleware->append(SecurityHeaders::class);
        $middleware->append(CountPageView::class);
        // V120: web group er seshe (StartSession er pore) —
        // array _old_input blade 500 korto.
        $middleware->web(append: [ScalarOldInput::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
