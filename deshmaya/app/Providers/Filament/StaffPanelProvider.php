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
                    $user = auth()->user();
                    $identity = app(\App\Services\SettingService::class)->group('identity');
                    $photo = $identity['om_media_path'] ?? $identity['om_fallback_photo'] ?? $user->photo_path ?? null;
                    $photoUrl = $photo ? (str_starts_with($photo, 'http') ? $photo : asset('storage/'.$photo)) : null;
                    $notifTotal = 0; $notifItems = '';
                    try { $ac = app(\App\Services\ActionCentreService::class)->forUser($user); $notifTotal = (int) $ac['total'];
                        foreach ($ac['items']->take(5) as $it) { $notifItems .= '<a href="'.e($it['link']).'"><strong>'.e($it['title']).'</strong><small>'.e($it['meta']).'</small></a>'; }
                    } catch (\Throwable) {}
                    if ($notifItems === '') { $notifItems = '<span class="dm-notif-empty">No new notification</span>'; }
                    $avatar = $photoUrl ? '<img src="'.e($photoUrl).'" alt="">' : '<span>'.e($user->initials()).'</span>';
                    return new HtmlString(
                        '<header class="dm-global-header">'
                        .'<a class="dm-gh-profile" href="'.$home.'"><span class="dm-gh-avatar">'.$avatar.'<i></i></span><span class="dm-gh-meta"><strong>'.e($identity['om_name'] ?? $user->name).'</strong><small>'.e($identity['om_designation'] ?? $user->designation ?? $user->role?->label() ?? 'Desh Maya').' · Desh Maya</small></span></a>'
                        .'<span class="dm-notif-wrap"><button type="button" class="dm-gh-btn" aria-label="Notifications" onclick="document.getElementById(\'dm-notif-pop\').classList.toggle(\'dm-open\')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 9a6 6 0 1 0-12 0c0 6-2 7-2 7h16s-2-1-2-7M10 20a2 2 0 0 0 4 0"/></svg>'.($notifTotal > 0 ? '<i class="dm-badge-point">'.$notifTotal.'</i>' : '').'</button><span class="dm-notif-pop" id="dm-notif-pop"><strong>Notifications</strong>'.$notifItems.'<a class="dm-notif-all" href="'.url('/operations/action-centre').'">See all</a></span></span>'
                        .'</header>'
                        .'<nav class="dm-footer" aria-label="Quick navigation">'
                        .'<a href="'.$home.'"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 11l8-7 8 7v9a1 1 0 0 1-1 1h-5v-6h-4v6H5a1 1 0 0 1-1-1z"/></svg></a>'
                        .'<a href="'.url('/operations/my-tasks').'"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l4 4L19 6"/></svg></a>'
                        .'<button type="button" class="dm-menu-toggle" aria-label="Menu" onclick="document.getElementById(\'dm-bottom-sheet\').classList.toggle(\'dm-open\')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg></button>'
                        .'<a href="'.url('/operations/inbox').'"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16v12H4zM4 7l8 6 8-6"/></svg></a>'
                        .'<a href="'.url('/operations/attendance').'"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21a9 9 0 1 1 0-18 9 9 0 0 1 0 18zM12 7v5l3 2"/></svg></a>'
                        .'</nav>'
                        .'<script>(function(){var K="dmNotifState";var st=JSON.parse(localStorage.getItem(K)||"{}");function save(){localStorage.setItem(K,JSON.stringify(st));var n=document.querySelectorAll(".dm-notif-item:not(.dm-read)").length;var b=document.querySelector(".dm-badge-point");if(b){b.textContent=n;b.style.display=n?"":"none";}}document.querySelectorAll(".dm-notif-item").forEach(function(el){var k=el.dataset.key;if(st[k]==="read"){el.classList.add("dm-read");el.style.display="none";}if(st[k]==="working"){el.classList.add("dm-working");}var x=0;el.addEventListener("touchstart",function(e){x=e.touches[0].clientX;},{passive:true});el.addEventListener("touchmove",function(e){var d=e.touches[0].clientX-x;el.style.transform="translateX("+d+"px)";el.style.background=d>0?"linear-gradient(90deg,#dbeafe,#fff)":"linear-gradient(90deg,#fff,#dcfce7)";},{passive:true});el.addEventListener("touchend",function(e){var d=e.changedTouches[0].clientX-x;el.style.transform="";if(d<-60){st[k]="read";el.classList.add("dm-read");el.style.display="none";}else if(d>60){st[k]="working";el.classList.add("dm-working");}save();});});save();})();</script>'
                        .'<div class="dm-bottom-sheet" id="dm-bottom-sheet"><div class="dm-sheet-handle"></div><a href="'.url('/operations/action-centre').'">Action Centre</a><a href="'.url('/operations/work-intake').'">Work Intake</a><a href="'.url('/operations/employees').'">Employees</a><a href="'.url('/operations/attendance').'">Attendance</a><a href="'.url('/operations/payments').'">Payments</a><a href="'.url('/operations/salary-payroll').'">Salary</a><a href="'.url('/operations/reports').'">Reports</a><a href="'.url('/operations/identity-branding').'">Settings</a><button type="button" onclick="document.documentElement.classList.toggle(\'dark\');localStorage.setItem(\'dmDark\',document.documentElement.classList.contains(\'dark\'))">Dark mode</button><form method="POST" action="'.url('/operations/logout').'"><input type="hidden" name="_token" value="'.csrf_token().'"><button type="submit">Sign out</button></form></div>'
                        .'<div class="dm-fab-wrap"><div class="dm-fab-menu" id="dm-fab-menu">'
                        .'<a href="'.url('/operations/assign-board').'">＋ Create task</a>'
                        .'<a href="'.url('/operations/work-intake').'">▣ Work needed</a>'
                        .'<a href="'.url('/operations/inbox').'">✉ Inbox</a>'
                        .'<a href="'.url('/operations/attendance').'">◷ Check-in</a>'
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
