<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\HtmlString;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

abstract class StaffPanelProvider extends PanelProvider
{
    abstract protected function panelId(): string;

    abstract protected function panelPath(): string;

    abstract protected function panelName(): string;

    /** Pages registered on this panel; OM overrides with its first view. */
    protected function panelPages(): array
    {
        return [Dashboard::class];
    }

    /**
     * Sidebar groups in locked order (config/dashboard.php):
     * COMMAND, PEOPLE, WORK, CONVERSATION, BUSINESS, MONEY, REPORTS,
     * SYSTEM. Empty groups stay hidden until their modules land.
     */
    protected function navigationGroups(): array
    {
        // Locked sidebar groups belong to the Operation Manager panel;
        // Sales/Business Development keep their plain dashboard sidebar.
        if ($this->panelId() !== 'operation-manager') {
            return [];
        }

        return collect(config('dashboard.sidebar', []))
            ->map(fn (array $group): NavigationGroup => NavigationGroup::make($group['label'])->collapsible())
            ->values()
            ->all();
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id($this->panelId())
            ->path($this->panelPath())
            ->brandName($this->panelName())
            ->colors([
                'primary' => Color::Green,
            ])
            ->login()
            ->passwordReset()
            ->pages($this->panelPages())
            ->navigationGroups($this->navigationGroups())
            ->sidebarCollapsibleOnDesktop()
            // Desh Maya Command theme (Step 2). Render-hook CSS instead of
            // viteTheme(): the repo Vite build covers only the public site,
            // so a theme entry would need new build scaffolding. A plain
            // public CSS file needs no build and cannot break the bundle.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString('<link rel="stylesheet" href="'.asset('css/desh-maya-command.css').'?v='.(file_exists(public_path('css/desh-maya-command.css')) ? filemtime(public_path('css/desh-maya-command.css')) : '1').'">'),
            )
            // Presence heartbeat (Step 3): authenticated panel pages only,
            // never the login screen. Endpoint + interval rendered
            // server-side; JS reads the CSRF token from the page meta.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                function (): HtmlString {
                    if (! auth()->check()) {
                        return new HtmlString('');
                    }

                    return new HtmlString(
                        '<script defer src="'.asset('js/desh-maya-presence.js').'"'
                        .' data-heartbeat-url="'.e(route('presence.heartbeat')).'"'
                        .' data-heartbeat-minutes="'.(int) config('dashboard.heartbeat_minutes', 5).'"></script>'
                    );
                },
            )

            ->renderHook(
                PanelsRenderHook::BODY_END,
                function (): HtmlString {
                    if (! auth()->check()) {
                        return new HtmlString('');
                    }
                    $logo = asset('images/deshmaya-footer-logo.jpeg');
                    $home = url('/operations');
                    return new HtmlString(
                        '<header class="dm-global-header">'
                        .'<button type="button" class="dm-gh-btn" aria-label="Back" onclick="history.length>1?history.back():location.href=\''.$home.'\'">←</button>'
                        .'<button type="button" class="dm-gh-btn" aria-label="Menu" onclick="document.querySelector(\'.fi-topbar button\')?.click()">☰</button>'
                        .'<a class="dm-gh-logo" href="'.$home.'"><img src="'.$logo.'" alt="Desh Maya"></a>'
                        .'<a class="dm-gh-btn" aria-label="Notifications" href="'.url('/operations/action-centre').'">🔔</a>'
                        .'</header>'
                        .'<nav class="dm-footer" aria-label="Quick navigation">'
                        .'<a href="'.$home.'"><span>⌂</span>Home</a>'
                        .'<a href="'.url('/operations/my-tasks').'"><span>✓</span>Tasks</a>'
                        .'<a href="https://www.google.com" target="_blank" rel="noopener"><span>G</span>Google</a>'
                        .'<a href="'.url('/operations/inbox').'"><span>✉</span>Inbox</a>'
                        .'<a href="'.url('/operations/attendance').'"><span>◷</span>Check-in</a>'
                        .'</nav>'
                        .'<div class="dm-fab-wrap"><div class="dm-fab-menu" id="dm-fab-menu">'
                        .'<a href="'.url('/operations/assign-board').'">+ Create task</a>'
                        .'<a href="'.url('/operations/work-intake').'">Work needed</a>'
                        .'<a href="'.url('/operations/inbox').'">Inbox</a>'
                        .'<a href="'.url('/operations/attendance').'">Check-in</a>'
                        .'</div><button type="button" class="dm-fab" aria-label="Quick actions" onclick="document.getElementById(\'dm-fab-menu\').classList.toggle(\'dm-open\')">+</button></div>'
                    );
                },
            )
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
