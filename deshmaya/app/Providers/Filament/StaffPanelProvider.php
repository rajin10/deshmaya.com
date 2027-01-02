<?php

namespace App\Providers\Filament;

use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Enums\ThemeMode;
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
        // Sales/BD sidebar order (Sales75, BD64): Home, Quotes/Market
        // (ungrouped) first, then Inbox, Daily Updates, Attendance.
        if ($this->panelId() !== 'operation-manager') {
            return [
                NavigationGroup::make('Conversation'),
                NavigationGroup::make('Work'),
                NavigationGroup::make('People'),
            ];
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
            ->favicon(asset('favicon.ico').'?v=20270102b')
            ->colors([
                'primary' => Color::Green,
            ])
            // Dark mode is Filament native (user-menu switcher, stored
            // by Filament as localStorage "theme"); light by default.
            ->darkMode()
            ->defaultThemeMode(ThemeMode::Light)
            ->login(\App\Filament\Auth\SyncRedirectLogin::class)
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
                        '<script defer src="'.asset('js/desh-maya-presence.js').'?v='.(file_exists(public_path('js/desh-maya-presence.js')) ? filemtime(public_path('js/desh-maya-presence.js')) : '1').'"'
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
                    $base = '/'.$this->panelPath();
                    $isOm = $this->panelId() === 'operation-manager';
                    $home = url($base);
                    $user = auth()->user();
                    // V103: OM panel share kora onno role OM er name/photo
                    // nijer header e dekhto + dead Employees/Settings link.
                    // Identity + OM sheet shudhu OM/admin user er jonno.
                    $isOmUser = $isOm && ($user->isOperationManager() || $user->is_admin);
                    $identity = $isOmUser ? app(\App\Services\SettingService::class)->group('identity') : [];
                    $photo = (($identity['om_media_type'] ?? 'photo') === 'video'
                        ? ($identity['om_fallback_photo'] ?? $user->photo_path ?? null)
                        : ($identity['om_media_path'] ?? $identity['om_fallback_photo'] ?? $user->photo_path ?? null));
                    $displayName = filled($identity['om_name'] ?? null) ? $identity['om_name'] : $user->name;
                    $displayRole = filled($identity['om_designation'] ?? null) ? $identity['om_designation'] : $user->designationLabel();
                    $tasksUrl = $isOm ? url('/operations/my-tasks') : $home.'#dm-tasks';
                    $inboxUrl = url($base.'/inbox');
                    $checkinUrl = url($base.'/attendance');
                    $seeAllUrl = $isOmUser ? url('/operations/action-centre') : $inboxUrl;
                    // V103: Quality panel e 'Market' link Home e jeto.
                    $roleUrl = $this->panelId() === 'sales-manager' ? url('/sales/quotes')
                        : ($this->panelId() === 'business-development' ? url('/business-development/market')
                        : ($this->panelId() === 'quality-export' ? url('/quality-export/quality-export-ops') : $home));
                    $roleLabel = $this->panelId() === 'sales-manager' ? 'Quotes'
                        : ($this->panelId() === 'quality-export' ? 'Quality' : 'Market');
                    $photoUrl = $photo ? (str_starts_with($photo, 'http') ? $photo : asset('storage/'.$photo)) : null;
                    // V43: identity video/ring/glass actually drive the header.
                    $mediaType = $isOmUser ? (string) ($identity['om_media_type'] ?? 'photo') : 'photo';
                    $mediaPath = $isOmUser ? ($identity['om_media_path'] ?? null) : null;
                    $mediaUrl = $mediaPath ? (str_starts_with($mediaPath, 'http') ? $mediaPath : asset('storage/'.$mediaPath)) : null;
                    $ring = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($identity['om_ring_color'] ?? '')) ? $identity['om_ring_color'] : '#145a32';
                    $glass = $isOmUser && is_numeric($identity['om_glass_opacity'] ?? null)
                        ? max(0.55, min(1.0, (float) $identity['om_glass_opacity'])) : 0.96;
                    $notifTotal = 0; $notifItems = ''; $notifStates = [];
                    try { $ac = app(\App\Services\ActionCentreService::class)->forUser($user);
                        // Server read/working state (all devices); guarded
                        // so a pre-migration database still renders.
                        $notifStateRows = collect();
                        try { $notifStateRows = \App\Models\NotificationState::query()
                            ->where('user_id', $user->id)
                            ->get(['notification_key', 'state', 'updated_at']);
                            $notifStates = $notifStateRows
                                ->pluck('state', 'notification_key')->all();
                        } catch (\Throwable) {}
                        $readCount = $ac['items']->filter(fn ($it) => ($notifStates[$it['key'] ?? ''] ?? null) === 'read')->count();
                        // V115: exact total cap er beshi hole mark-all
                        // er watermark diye cap er baire read o bad dao;
                        // age badge 10 e atke thakto chirodin.
                        $beyondCap = max(0, (int) $ac['total'] - $ac['items']->count());
                        $watermark = $notifStateRows
                            ->firstWhere('notification_key', '__all_read__')?->updated_at;
                        $listedKeys = $ac['items']->pluck('key')->all();
                        $readBeyond = $watermark ? min($beyondCap, $notifStateRows
                            ->filter(fn ($r) => $r->state === 'read'
                                && ! in_array($r->notification_key, $listedKeys, true)
                                && $r->notification_key !== '__all_read__'
                                && $r->updated_at >= $watermark)->count()) : 0;
                        $notifTotal = max(0, (int) $ac['total'] - $readCount - $readBeyond);
                        // V115: read row age bad, tarpor 5 — age top 5
                        // read hole popover faka dekhato, unread thakleo.
                        foreach ($ac['items']->filter(fn ($it) => ($notifStates[$it['key'] ?? ''] ?? null) !== 'read')->take(5) as $it) {
                            $type = $it['type'] ?? '';
                            $href = $isOmUser ? $it['link'] : match ($type) {
                                'missing_check_in' => $checkinUrl,
                                'urgent_message' => $inboxUrl,
                                'missing_daily_update' => url($base.'/daily-updates'),
                                default => $home.'#dm-tasks',
                            };
                            $state = $notifStates[$it['key'] ?? ''] ?? '';
                            $notifItems .= '<span class="dm-notif-row'.($state ? ' dm-'.$state : '').'" data-key="'.e($it['key'] ?? md5($it['title'])).'"'.($state === 'read' ? ' style="display:none"' : '').'>'
                                .'<a class="dm-notif-item" href="'.e($href).'"><strong>'.e($it['title']).'</strong><small>'.e($it['meta']).'</small></a>'
                                .'<span class="dm-notif-actions"><button type="button" data-act="read" aria-label="Mark read: '.e($it['title']).'">Read</button><button type="button" data-act="working" aria-label="Working on: '.e($it['title']).'">Working</button></span></span>';
                        }
                    } catch (\Throwable) {}
                    if ($notifItems === '') { $notifItems = '<span class="dm-notif-empty">No new notification</span>'; }
                    $avatar = ($mediaType === 'video' && $mediaUrl)
                        ? '<video src="'.e($mediaUrl).'"'.($photoUrl ? ' poster="'.e($photoUrl).'"' : '').' muted loop autoplay playsinline aria-hidden="true"></video>'
                        : ($photoUrl ? '<img src="'.e($photoUrl).'" alt="">' : '<span>'.e($user->initials()).'</span>');
                    $notifLabel = $notifTotal > 0 ? 'Notifications, '.$notifTotal.' unread' : 'Notifications, no new';
                    return new HtmlString(
                        '<header class="dm-global-header" style="--dm-glass:'.$glass.'">'
                        .'<a class="dm-gh-profile" href="'.$home.'"><span class="dm-gh-avatar" style="border-color:'.e($ring).'">'.$avatar.'<i></i></span><span class="dm-gh-meta"><strong>'.e($displayName).'</strong><small>'.e(mb_strtoupper($displayRole)).' · Desh Maya</small></span></a>'
                        .'<span class="dm-notif-wrap"><button type="button" class="dm-gh-btn" aria-label="'.e($notifLabel).'" aria-haspopup="true" aria-expanded="false" aria-controls="dm-notif-pop" onclick="dmToggle(this,\'dm-notif-pop\')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 9a6 6 0 1 0-12 0c0 6-2 7-2 7h16s-2-1-2-7M10 20a2 2 0 0 0 4 0"/></svg>'.($notifTotal > 0 ? '<i class="dm-badge-point" data-total="'.$notifTotal.'">'.$notifTotal.'</i>' : '').'</button><span class="dm-notif-pop" id="dm-notif-pop" role="region" aria-label="Notifications"><strong>Notifications</strong><small class="dm-notif-hint">Swipe or tap Read / Working</small>'.($notifTotal > 0 ? '<button type="button" class="dm-notif-markall" data-act-all="read">Mark all read</button>' : '').$notifItems.'<a class="dm-notif-all" href="'.$seeAllUrl.'">See all</a></span></span>'
                        .'</header>'
                        .'<nav class="dm-footer" aria-label="Quick navigation">'
                        .'<a href="'.$home.'" aria-label="Home" data-en="Home" data-bn="হোম"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 11l8-7 8 7v9a1 1 0 0 1-1 1h-5v-6h-4v6H5a1 1 0 0 1-1-1z"/></svg><small>Home</small></a>'
                        .'<a href="'.$tasksUrl.'" aria-label="My tasks" data-en="Tasks" data-bn="কাজ" data-en-label="My tasks" data-bn-label="আমার কাজ"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12l4 4L19 6"/></svg><small>Tasks</small></a>'
                        .'<button type="button" class="dm-menu-toggle" aria-label="Menu" data-en="Menu" data-bn="মেনু" aria-haspopup="true" aria-expanded="false" aria-controls="dm-bottom-sheet" onclick="dmToggle(this,\'dm-bottom-sheet\')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg><small>Menu</small></button>'
                        .'<a href="'.$inboxUrl.'" aria-label="Inbox" data-en="Inbox" data-bn="ইনবক্স"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16v12H4zM4 7l8 6 8-6"/></svg><small>Inbox</small></a>'
                        .'<a href="'.$checkinUrl.'" aria-label="Check-in" data-en="Check-in" data-bn="চেক-ইন"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21a9 9 0 1 1 0-18 9 9 0 0 1 0 18zM12 7v5l3 2"/></svg><small>Check-in</small></a>'
                        .'</nav>'
                          .'<script>function dmToggle(btn,id){var el=document.getElementById(id);var open=!el.classList.contains("dm-open");var ids=["dm-notif-pop","dm-bottom-sheet","dm-fab-menu"];ids.forEach(function(p){var x=document.getElementById(p);if(x)x.classList.toggle("dm-open",open&&p===id);});document.querySelectorAll("[aria-controls]").forEach(function(b){if(ids.indexOf(b.getAttribute("aria-controls"))>-1)b.setAttribute("aria-expanded",open&&b.getAttribute("aria-controls")===id?"true":"false");});window.__dmLastToggle=open?btn:null;}
(function(){
var NOTIF_URL='.json_encode(route('notifications.state')).';var CSRF='.json_encode(csrf_token()).';
var HOME='.json_encode($home).';var TASKS='.json_encode($tasksUrl).';var INBOX='.json_encode($inboxUrl).';
var st='.json_encode($notifStates, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT).';
function postState(payload){try{return fetch(NOTIF_URL,{method:"POST",headers:{"Content-Type":"application/json","Accept":"application/json","X-CSRF-TOKEN":CSRF},body:JSON.stringify(payload),keepalive:true}).then(function(r){return r.ok;}).catch(function(){return false;});}catch(e){return Promise.resolve(false);}}
function notifError(){var pop=document.getElementById("dm-notif-pop");if(!pop)return;var err=pop.querySelector(".dm-notif-error");if(!err){err=document.createElement("span");err.className="dm-notif-error";err.setAttribute("role","alert");pop.insertBefore(err,pop.querySelector(".dm-notif-all"));}err.textContent="Not saved. Try again.";}
var badge=document.querySelector(".dm-badge-point");
var badgeN=badge?(parseInt(badge.dataset.total||"0",10)||0):0;
var notifBtn=document.querySelector(".dm-gh-btn");
function updateBadge(){if(badge){badge.textContent=badgeN;badge.style.display=badgeN?"":"none";}
if(notifBtn)notifBtn.setAttribute("aria-label",badgeN>0?"Notifications, "+badgeN+" unread":"Notifications, no new");}
function refreshNotifEmpty(){var pop=document.getElementById("dm-notif-pop");if(!pop)return;var visible=0;pop.querySelectorAll(".dm-notif-row").forEach(function(r){if(r.style.display!=="none")visible++;});var empty=pop.querySelector(".dm-notif-empty");var ma2=pop.querySelector("[data-act-all]");var hint=pop.querySelector(".dm-notif-hint");var none=badgeN<=0&&visible===0;if(none&&!empty){empty=document.createElement("span");empty.className="dm-notif-empty";empty.textContent="No new notification";pop.insertBefore(empty,pop.querySelector(".dm-notif-all"));}if(empty)empty.style.display=none?"":"none";if(ma2)ma2.style.display=badgeN<=0?"none":"";if(hint)hint.style.display=none?"none":"";}
function applyState(row,state){var k=row.dataset.key;var was=st[k];st[k]=state;
row.classList.toggle("dm-read",state==="read");row.classList.toggle("dm-working",state==="working");
row.style.display=state==="read"?"none":"";
if(state==="read"&&was!=="read"&&badgeN>0)badgeN--;
if(state!=="read"&&was==="read")badgeN++;
updateBadge();refreshNotifEmpty();}
function setState(row,state,post){var k=row.dataset.key;var was=st[k];var badgeWas=badgeN;applyState(row,state);
if(post!==false)postState({key:k,state:state}).then(function(ok){if(!ok&&st[k]===state){applyState(row,was||"");badgeN=badgeWas;updateBadge();refreshNotifEmpty();notifError();}});}
document.querySelectorAll(".dm-notif-row").forEach(function(row){
row.querySelectorAll("[data-act]").forEach(function(btn){btn.addEventListener("click",function(){setState(row,btn.dataset.act);});});
var x=0,y=0,swiped=false;
row.addEventListener("touchstart",function(e){x=e.touches[0].clientX;y=e.touches[0].clientY;swiped=false;row.style.transition="none";},{passive:true});
row.addEventListener("touchmove",function(e){var d=e.touches[0].clientX-x;var dy=e.touches[0].clientY-y;row.style.transform=Math.abs(d)>Math.abs(dy)?"translateX("+d+"px)":"";},{passive:true});
row.addEventListener("touchend",function(e){var d=e.changedTouches[0].clientX-x;var dy=e.changedTouches[0].clientY-y;row.style.transition="";row.style.transform="";if(Math.abs(d)>Math.abs(dy)){if(d<-60){swiped=true;setState(row,"read");}else if(d>60){swiped=true;setState(row,"working");}}});
row.addEventListener("touchcancel",function(){swiped=false;row.style.transition="";row.style.transform="";});
row.addEventListener("click",function(e){if(swiped){e.preventDefault();swiped=false;}});});
updateBadge();refreshNotifEmpty();
var ma=document.querySelector("[data-act-all]");
if(ma){ma.addEventListener("click",function(){var rows=Array.prototype.slice.call(document.querySelectorAll(".dm-notif-row"));var before=rows.map(function(row){return st[row.dataset.key]||"";});var badgeWas=badgeN;
rows.forEach(function(row){setState(row,"read",false);});
badgeN=0;updateBadge();refreshNotifEmpty();
postState({all:true,state:"read"}).then(function(ok){if(!ok){rows.forEach(function(row,i){applyState(row,before[i]);});badgeN=badgeWas;updateBadge();refreshNotifEmpty();notifError();}});});}
function closeAll(){window.__dmLastToggle=null;["dm-notif-pop","dm-bottom-sheet","dm-fab-menu"].forEach(function(id){var el=document.getElementById(id);if(el)el.classList.remove("dm-open");});
var help=document.getElementById("dm-shortcut-help");if(help)help.hidden=true;
document.querySelectorAll("[aria-controls]").forEach(function(b){if(["dm-notif-pop","dm-bottom-sheet","dm-fab-menu"].indexOf(b.getAttribute("aria-controls"))>-1)b.setAttribute("aria-expanded","false");});}
document.addEventListener("click",function(e){if(!e.target.closest(".dm-notif-wrap,.dm-footer,.dm-fab-wrap,.dm-bottom-sheet,.dm-shortcut-help"))closeAll();});
function dmMarkFooter(){var links=Array.prototype.slice.call(document.querySelectorAll(".dm-footer a"));var hashHit=links.some(function(a){try{var u=new URL(a.href);return u.pathname===location.pathname&&!!u.hash&&u.hash===location.hash;}catch(e){return false;}});links.forEach(function(a){try{var u=new URL(a.href);var cur=u.pathname===location.pathname&&(u.hash?u.hash===location.hash:!hashHit);if(cur)a.setAttribute("aria-current","page");else a.removeAttribute("aria-current");}catch(e){}});}
dmMarkFooter();window.addEventListener("hashchange",dmMarkFooter);
/* Bangla / English footer + menu labels */
function applyLang(lang){document.querySelectorAll("[data-en][data-bn]").forEach(function(el){var t=el.querySelector("small")||el;t.textContent=lang==="bn"?el.dataset.bn:el.dataset.en;el.setAttribute("lang",lang==="bn"?"bn":"en");if(el.hasAttribute("aria-label"))el.setAttribute("aria-label",lang==="bn"?(el.dataset.bnLabel||el.dataset.bn):(el.dataset.enLabel||el.dataset.en));});
try{localStorage.setItem("dmLang",lang);}catch(e){}}
var lang="en";try{lang=localStorage.getItem("dmLang")==="bn"?"bn":"en";}catch(e){}
applyLang(lang);
/* Menu sheet is printed after this script, so wire its buttons once parsed. */
function dmWireMenu(){applyLang(lang);
var langBtn=document.getElementById("dm-lang-toggle");
if(langBtn){langBtn.setAttribute("aria-label",lang==="bn"?"Switch to English":"Switch to Bangla");
langBtn.addEventListener("click",function(){lang=lang==="bn"?"en":"bn";applyLang(lang);
langBtn.setAttribute("aria-label",lang==="bn"?"Switch to English":"Switch to Bangla");});}
var darkBtn=document.getElementById("dm-dark-toggle");
if(darkBtn)darkBtn.setAttribute("aria-pressed",document.documentElement.classList.contains("dark")?"true":"false");}
if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",dmWireMenu);else dmWireMenu();
/* Keyboard: g then h/t/i, ? help, Esc close. Never while typing. */
var gAt=0;
document.addEventListener("keydown",function(e){
if(e.key==="Escape"){var t=window.__dmLastToggle;closeAll();if(t)t.focus();return;}
if(e.metaKey||e.ctrlKey||e.altKey)return;
var tag=(e.target&&e.target.tagName)||"";
if(tag==="INPUT"||tag==="TEXTAREA"||tag==="SELECT"||(e.target&&e.target.isContentEditable))return;
if(e.key==="?"){var help=document.getElementById("dm-shortcut-help");if(help)help.hidden=!help.hidden;return;}
var now=Date.now();
if(e.key==="g"||e.key==="G"){gAt=now;return;}
if(now-gAt<900){var k=e.key.toLowerCase();
if(k==="h"){location.href=HOME;}else if(k==="t"){location.href=TASKS;}else if(k==="i"){location.href=INBOX;}}
});
})();</script>'
                        .'<div class="dm-bottom-sheet" id="dm-bottom-sheet" role="region" aria-label="Menu"><div class="dm-sheet-handle" aria-hidden="true"></div>'
                        .($isOmUser
                            ? '<a href="'.url('/operations/assign-board').'" data-en="Create task" data-bn="কাজ তৈরি">Create task</a><a href="'.url('/operations/action-centre').'" data-en="Action Centre" data-bn="অ্যাকশন সেন্টার">Action Centre</a><a href="'.url('/operations/work-intake').'" data-en="Work Intake" data-bn="কাজের তালিকা">Work Intake</a><a href="'.url('/operations/employees').'" data-en="Employees" data-bn="কর্মী">Employees</a><a href="'.url('/operations/attendance').'" data-en="Attendance" data-bn="উপস্থিতি">Attendance</a><a href="'.url('/operations/payments').'" data-en="Payments" data-bn="পেমেন্ট">Payments</a><a href="'.url('/operations/salary-payroll').'" data-en="Salary" data-bn="বেতন">Salary</a><a href="'.url('/operations/reports').'" data-en="Reports" data-bn="রিপোর্ট">Reports</a><a href="'.url('/operations/identity-branding').'" data-en="Settings" data-bn="সেটিংস">Settings</a>'
                            : '<a href="'.$home.'" data-en="Home" data-bn="হোম">Home</a>'.($isOm ? '<a href="'.url('/operations/my-tasks').'">My tasks</a>' : '<a href="'.$roleUrl.'">'.$roleLabel.'</a>').'<a href="'.$inboxUrl.'" data-en="Inbox" data-bn="ইনবক্স">Inbox</a><a href="'.url($base.'/daily-updates').'" data-en="Daily update" data-bn="দৈনিক আপডেট">Daily update</a><a href="'.$tasksUrl.'" data-en="My tasks" data-bn="আমার কাজ">My tasks</a><a href="'.$checkinUrl.'" data-en="Attendance" data-bn="উপস্থিতি">Attendance</a>')
                        .'<button type="button" id="dm-lang-toggle">বাংলা / English</button>'
                        .'<button type="button" id="dm-dark-toggle" aria-pressed="false" data-en="Dark mode" data-bn="ডার্ক মোড" onclick="var d=document.documentElement.classList.toggle(\'dark\');this.setAttribute(\'aria-pressed\',d?\'true\':\'false\');try{localStorage.setItem(\'theme\',d?\'dark\':\'light\');localStorage.removeItem(\'dmDark\')}catch(e){}">Dark mode</button><form method="POST" action="'.url($base.'/logout').'"><input type="hidden" name="_token" value="'.csrf_token().'"><button type="submit">Sign out</button></form></div>'
                        .'<div class="dm-fab-wrap"><div class="dm-fab-menu" id="dm-fab-menu" role="region" aria-label="Quick actions">'
                        .($isOmUser
                            ? '<a href="'.url('/operations/assign-board').'">+ Create task</a><a href="'.url('/operations/attendance').'">◷ Check-in</a>'
                            : '<a href="'.url($base.'/daily-updates').'">✎ Daily update</a><a href="'.$checkinUrl.'">◷ Check-in</a>')
                        .'</div><button type="button" class="dm-fab" aria-label="Quick actions" aria-haspopup="true" aria-expanded="false" aria-controls="dm-fab-menu" onclick="dmToggle(this,\'dm-fab-menu\')">+</button></div>'
                        .'<div class="dm-shortcut-help" id="dm-shortcut-help" hidden role="dialog" aria-label="Keyboard shortcuts"><strong>Keyboard</strong><p>g then h — Home</p><p>g then t — Tasks</p><p>g then i — Inbox</p><p>? — this help</p><p>Esc — close</p></div>'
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
