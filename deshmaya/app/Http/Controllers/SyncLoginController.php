<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SyncLoginController extends Controller
{
    /** Single Desh Maya login for every dashboard (deshmaya.com/sync). */
    public function create(): View|RedirectResponse
    {
        if (Auth::check()) {
            $user = Auth::user();
            // V142: role sorano/inactive purono session /sync
            // theke 403 loop e ghurchilo, logout er poth chilo na.
            if ($user->is_active === false
                || (! $user->is_admin && $user->staffRole() === null)) {
                Auth::logout();
                request()->session()->invalidate();
                request()->session()->regenerateToken();

                return redirect('/sync')->withErrors([
                    'email' => $user->is_active === false
                        ? 'This account is deactivated. Please contact the Operation Manager.'
                        : 'Your role was removed. Please contact the Operation Manager.',
                ]);
            }

            return redirect($user->dashboardPath());
        }

        return view('auth.sync-login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $throttleKey = Str::lower($credentials['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return back()
                ->withErrors(['email' => 'Too many login attempts. Please try again in '.RateLimiter::availableIn($throttleKey).' seconds.'])
                ->onlyInput('email');
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);

            return back()
                ->withErrors(['email' => 'Email or password is incorrect.'])
                ->onlyInput('email');
        }

        RateLimiter::clear($throttleKey);

        $user = Auth::user();

        if ($user->is_active === false
            || (! $user->is_admin && $user->staffRole() === null)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()
                ->withErrors(['email' => $user->is_active === false
                    ? 'This account is deactivated. Please contact the Operation Manager.'
                    : 'Your role was removed. Please contact the Operation Manager.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();

        // Always own dashboard: an intended URL from another panel
        // would 403 for this role.
        return redirect($user->dashboardPath());
    }
}
