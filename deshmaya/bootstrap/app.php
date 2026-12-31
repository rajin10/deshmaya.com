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
        $middleware->redirectGuestsTo(fn (Request $request): string => route('sync.login'));
        // TrimStrings strips NBSP/ZWSP too, so an invisible-only
        // quote note became an empty clear before the controller
        // guard could reject it. That endpoint trims itself.
        // Same for the V120 invisible-optional-text endpoints
        // (BD note body, shipment destination, QC grade, QA
        // defect reason): their controllers trim after the
        // visible() validation rule has seen the raw input.
        $middleware->trimStrings(except: [
            fn (Request $request): bool => $request->is(
                'quotes/*/details',
                'bd/notes',
                'export/shipments/*/update',
                'export/quality-checks',
                'tasks/*/qa-review',
                'export/shipments/*/check',
            ),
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
