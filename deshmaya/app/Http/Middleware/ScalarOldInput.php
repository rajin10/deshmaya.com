<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * V120: note[]=x type array input validation fail hole
 * _old_input e array flash hoye blade e old('note') echo
 * korte giye 500 hoto. Session er _old_input sudhu
 * scalar/null rakho. Web group e StartSession er pore
 * chole; request er age (ager flash) ar pore (ei request
 * e notun flash, session save er age) duibar filter kore,
 * tai Filament page e redirect geleo array thake na.
 */
class ScalarOldInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $this->filter($request);
        $response = $next($request);
        $this->filter($request);

        return $response;
    }

    private function filter(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $session = $request->session();
        if (! $session->isStarted()) {
            return;
        }
        $old = $session->get('_old_input');
        if ($old === null) {
            return;
        }
        if (! is_array($old)) {
            $session->forget('_old_input');

            return;
        }
        $clean = array_filter($old,
            fn ($value) => $value === null || is_scalar($value));
        if (count($clean) !== count($old)) {
            $session->put('_old_input', $clean);
        }
    }
}
