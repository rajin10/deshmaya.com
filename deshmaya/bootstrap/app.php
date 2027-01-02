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
        // Single login is /sync (sync.login); there is no route
        // named "login", so Laravel's default guest redirect
        // (auth + auth.session password-change logout) 500'd.
        $middleware->redirectGuestsTo(fn () => route('sync.login'));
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
                // V143: invisible-only daily text trim hoye
                // faka clear hoye jeto, draft muche jeto.
                'daily-updates',
                'daily-updates/*/review',
                // V163: invisible-only partner note / shipment
                // destination-origin-note trim hoye chupchap
                // faka hoye jeto — controller trim kore.
                'bd/partners',
                'export/shipments',
                // V173: BD edit endpoint (V168) list e chilo
                // na — invisible-only edit trim hoye chupchap
                // clear hoye jeto, create er motoi guard lagbe.
                'bd/notes/*/update',
                'bd/partners/*/update',
                // V156: SOP brief/assets ZWSP-only trim hoye
                // null hoye visible() guard bypass korto —
                // controller trim kore.
                'sop/templates',
                'sop/templates/*/update',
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
