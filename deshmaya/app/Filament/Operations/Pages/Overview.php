<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\AttendanceSession;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\PresenceService;
use App\Services\SettingService;
use App\Services\TaskService;
use Carbon\Carbon;
use Filament\Pages\Dashboard;
use Illuminate\Support\Facades\Auth;

/**
 * Operation Manager main view — "Command Theatre" (Step 5 elevation).
 *
 * Aurora glass identity hero with team presence orbit, live pulse,
 * decision cards, team constellation, intake river, today timeline
 * and action queue. Every number is real (presence Step 3,
 * attendance Step 4, intake/tasks Step 5) or an honest empty state;
 * conversation preview is real (Step 6); decision strip + action
 * queue are wired to the Action Centre (Step 7: approvals, quality,
 * missing updates, urgent unread); money execution is Step 8.
 * Other staff roles share this panel, so the page is visible to all
 * panel users; identity branding itself is OM-only (IdentityBranding).
 */
class Overview extends Dashboard
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['command', 'overview'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static string|\UnitEnum|null $navigationGroup = 'Command';

    protected static ?string $navigationLabel = 'Overview';

    protected static ?string $title = 'Overview';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = '';

    protected string $view = 'filament.operations.pages.overview';

    /** @var array<string, mixed> */
    public array $identity = [];

    /** @var array<int, array<string, mixed>> */
    public array $team = [];

    public string $ownPresence = PresenceService::OFFLINE;

    public int $onlineCount = 0;

    /** @var array<string, mixed> Own attendance today (Step 4). */
    public array $ownAttendance = [];

    public int $missingCheckInCount = 0;

    /** V116: team-wide graph/river/timeline sudhu manager view. */
    public bool $isManagerView = false;

    public string $greeting = '';

    public string $dhakaNow = '';

    /** @var array<string, int> */
    public array $taskCounts = [];

    public int $checkedInCount = 0;

    /** V189: team cap-200 er exact total. */
    public int $teamTotal = 0;

    /** @var array<int, array<string, mixed>> */
    public array $intakeRiver = [];

    /** @var array<int, array<string, mixed>> */
    public array $timeline = [];

    /** @var array<int, array<string, mixed>> */
    public array $actionQueue = [];

    public int $unreadMessages = 0;

    public int $urgentMessages = 0;

    /** @var array<int, array<string, mixed>> */
    public array $latestUnread = [];

    /** @var array<string, int> Step 7 Action Centre counts. */
    public array $actionCounts = [];

    public int $actionTotal = 0;

    /** @var array<string, mixed> Gold money strip (Step 8). */
    public array $moneyStrip = [];

    public function mount(SettingService $settings, PresenceService $presence, AttendanceService $attendance, TaskService $tasks, ConversationService $conversations, ActionCentreService $actions, \App\Services\PaymentService $payments, \App\Services\PayrollService $payroll): void
    {
        $this->loadData($settings, $presence, $attendance, $tasks, $conversations, $actions, $payments, $payroll, syncIntake: true);
    }

    /** OM99: live refresh every 30s (wire:poll in the blade). */
    public function refreshOverview(SettingService $settings, PresenceService $presence, AttendanceService $attendance, TaskService $tasks, ConversationService $conversations, ActionCentreService $actions, \App\Services\PaymentService $payments, \App\Services\PayrollService $payroll): void
    {
        $this->loadData($settings, $presence, $attendance, $tasks, $conversations, $actions, $payments, $payroll, syncIntake: false);
    }

    protected function loadData(SettingService $settings, PresenceService $presence, AttendanceService $attendance, TaskService $tasks, ConversationService $conversations, ActionCentreService $actions, \App\Services\PaymentService $payments, \App\Services\PayrollService $payroll, bool $syncIntake): void
    {
        $defaults = config('site-settings.groups.identity.values', []);
        $stored = $settings->group('identity');
        $identity = array_replace($defaults, array_filter($stored, fn ($value) => $value !== null && $value !== ''));

        $user = Auth::user();

        // V124: legacy invisible-only name/designation, invalid
        // ring colour ba range-er-baire opacity save thakle
        // header faka/bhanga dekhato — ekhane fallback.
        // V189: NBSP-only name/designation trim() e dhora porto
        // na, header faka dekhato — invisibleOnly diye check.
        $visible = function ($value): ?string {
            if (! is_string($value)
                || \App\Support\TextGuard::invisibleOnly($value)) {
                return null;
            }
            $clean = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value);

            return $clean !== '' && $clean !== null ? $clean : null;
        };
        $ring = $identity['om_ring_color'] ?? null;
        $this->identity = [
            'name' => $visible($identity['om_name'] ?? null)
                ?? ($user?->isOperationManager() ? $user->name : 'Operation Manager'),
            'designation' => $visible($identity['om_designation'] ?? null) ?? 'Operation Manager',
            'media_type' => in_array($identity['om_media_type'] ?? null, ['photo', 'video', 'gif'], true)
                ? $identity['om_media_type'] : 'photo',
            'media_url' => $this->mediaUrl($identity['om_media_path'] ?? null),
            'fallback_url' => $this->mediaUrl($identity['om_fallback_photo'] ?? null),
            'ring_color' => is_string($ring) && preg_match('/^#[0-9a-fA-F]{6}$/', $ring)
                ? $ring : '#145a32',
            'glass_opacity' => is_numeric($identity['om_glass_opacity'] ?? null)
                ? (string) max(0, min(1, (float) $identity['om_glass_opacity'])) : '0.46',
            'initials' => $user?->initials() ?? 'OM',
        ];

        $nowDhaka = Carbon::now('Asia/Dhaka');
        $this->dhakaNow = $nowDhaka->format('l, d F Y · g:i A').' Dhaka';
        $hour = (int) $nowDhaka->format('G');
        $this->greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

        // V103: OM-panel er onno role (Content/Creative/Social/
        // Accounts/Viewer) global count/intake/timeline dekhbe na —
        // TaskBoard/MyTasks isolation er sathe miliye manager-only.
        $isManagerUser = (bool) $user && ($user->isOperationManager() || $user->is_admin);
        if ($syncIntake && $isManagerUser) { $tasks->syncWebsiteIntake(); }
        $this->taskCounts = $isManagerUser ? $tasks->counts()
            : ['intake_open' => 0, 'overdue' => 0, 'blocked' => 0, 'qa' => 0, 'submitted' => 0, 'moving' => 0];
        $this->intakeRiver = $isManagerUser ? $this->loadIntakeRiver($tasks) : [];
        // V113: non-manager timeline dekhe na, query tao cholbe na.
        $this->timeline = $isManagerUser ? $this->loadTimeline($tasks->todayMonitor()) : [];

        $this->isManagerView = $isManagerUser;
        $this->teamTotal = $presence->teamTotal();
        $this->team = $this->loadTeam($presence, $attendance, $tasks);
        $this->ownAttendance = $this->loadOwnAttendance($user, $attendance);
        // V116: team missing-check-in count sudhu manager —
        // staff er snapshot eo number ta jeto na.
        $this->missingCheckInCount = $isManagerUser
            ? $attendance->missingCheckInCount() : 0;
        $this->ownPresence = $user ? $presence->statusFor($user) : PresenceService::OFFLINE;
        // V118: exact count, team display cap er baireo.
        $this->onlineCount = $presence->onlineCount();
        $total = max(1, count($this->team));
        foreach ($this->team as $i => $member) {
            $this->team[$i]['orbit_angle'] = (int) round($i * 360 / $total);
        }
        if ($user) {
            $this->unreadMessages = $conversations->unreadCount($user);
            $this->latestUnread = $conversations->latestUnread($user)->all();
            // Step 7: one aggregated, severity-sorted action queue.
            $actionCentre = $actions->forUser($user);
            $this->actionCounts = array_merge([
                'approval' => 0, 'quality' => 0, 'overdue' => 0, 'blocked' => 0,
                'not_started' => 0, 'missing_check_in' => 0,
                'missing_daily_update' => 0, 'urgent_message' => 0, 'intake' => 0,
            ], $actionCentre['counts']);
            $this->actionTotal = $actionCentre['total'];
            $this->urgentMessages = (int) ($this->actionCounts['urgent_message'] ?? 0);
            $this->actionQueue = $actionCentre['items']->take(8)
                ->map(fn (array $item) => [
                    'kind' => ucwords(str_replace('_', ' ', $item['type'])),
                    'tone' => $item['tone'],
                    'text' => $item['title'],
                    'meta' => trim($item['meta'].' · '.$item['age_label'], ' ·'),
                    'link' => $item['link'],
                    'action_label' => $item['action_label'],
                ])->all();
        }
        // Step 8 gold money strip: OM sees all; others own payslip status.
        // V99: moneyStrip public Livewire property — blade e hide
        // korleo snapshot e total chole jeto staff er browser e.
        // Manager na hole total server ei banano hobe na.
        $isManager = $payroll->isManager($user);
        $totals = $isManager ? $payments->totals() : null;
        $run = $isManager ? $payroll->currentRun() : null;
        // V103: draft payslip net staff ke final mone hoto — MyPayslip er moto hide.
        $ownPayslip = $user ? $payroll->ownPayslips($user)
            ->first(fn ($p) => in_array(\App\Support\TextGuard::statusKey((string) $p->status), ['approved', 'released', 'held'], true)) : null;
        $this->moneyStrip = [
            'is_manager' => $isManager,
            'due_total' => $isManager ? \App\Support\Money::format($totals['due_total']) : null,
            'due_count' => $isManager ? $totals['due_count'] : null,
            // V119: receivable alada — to-pay er sathe jog na.
            'due_in_total' => $isManager ? \App\Support\Money::format($totals['due_in_total'] ?? '0.00') : null,
            'due_in_count' => $isManager ? ($totals['due_in_count'] ?? 0) : null,
            // V189: legacy " Released " / "2027-1" raw dekhato.
            'payroll_status' => $isManager
                ? ($run ? ucfirst(\App\Support\TextGuard::statusKey((string) $run->status))
                    .' · '.$this->monthLabel($run->month)
                    : 'Not generated · '.now('Asia/Dhaka')->format('Y-m'))
                : null,
            'advance_outstanding' => $isManager ? \App\Support\Money::format($payroll->advanceOutstandingTotal()) : null,
            'own_payslip' => $ownPayslip ? ucfirst(\App\Support\TextGuard::statusKey((string) $ownPayslip->status)).' · '.\App\Support\Money::format($ownPayslip->net) : 'No payslip yet',
        ];
        // V189: exact count — cap-200 list theke gonle baire
        // checked-in manush bad porto.
        $this->checkedInCount = $attendance->checkedInCountToday();
    }

    /**
     * Real staff users with real presence (Step 3), sorted
     * online, idle, away, offline by PresenceService. Guarded so a
     * pre-migration database shows "presence starting", never errors.
     */
    protected function loadTeam(PresenceService $presence, AttendanceService $attendance, TaskService $tasks): array
    {
        // V189: uncapped session map — teamToday() name-order
        // cap-200 presence-order cap-200 er sathe join hole
        // checked-in member eo "Not checked in" dekhato.
        $sessionsByUser = $attendance->todaySessionsByUser();
        $currentTask = $tasks->currentTaskByUser();
        // V103: onner current task title manager chara dekhano hobe na.
        $viewer = Auth::user();
        $canSeeTasks = (bool) $viewer && ($viewer->isOperationManager() || $viewer->is_admin);
        $showTask = fn (User $m) => $canSeeTasks || $m->id === $viewer?->id;

        return $presence->team()->map(fn (User $member): array => [
            'name' => $member->name,
            'designation' => $member->designationLabel(),
            'role_color' => $member->staffRole()?->color() ?? '#145a32',
            'initials' => $member->initials(),
            'photo_url' => $this->mediaUrl($member->photo_path ?? null),
            'presence_status' => $member->presence_status,
            'presence_label' => $member->presence_label,
            'last_seen' => $member->last_seen_label,
            'check_in_label' => $sessionsByUser->get($member->id)?->check_in_at
                ? 'In '.$sessionsByUser->get($member->id)->check_in_at
                    ->copy()->setTimezone($attendance->timezone())->format('g:i A')
                : 'Not checked in',
            'hours_today_label' => AttendanceSession::hoursLabel(
                $attendance->liveWorkedMinutes($sessionsByUser->get($member->id))),
            'late_minutes' => (int) ($sessionsByUser->get($member->id)?->late_minutes ?? 0),
            'on_break' => (bool) $sessionsByUser->get($member->id)?->openBreak(),
            'current_task' => $showTask($member) ? $currentTask->get($member->id)?->title : null,
            'task_status' => $showTask($member) ? $currentTask->get($member->id)?->status : null,
            'task_progress' => $showTask($member)
                ? max(0, min(100, (int) ($currentTask->get($member->id)?->progress_percent ?? 0))) : 0,
            'task_due_label' => $showTask($member) ? $currentTask->get($member->id)?->due_at?->copy()->setTimezone('Asia/Dhaka')->format('g:i A') : null,
            'orbit_angle' => 0,
        ])->all();
    }

    /** Own check-in state for the Overview attendance buttons. */
    protected function loadOwnAttendance(?User $user, AttendanceService $attendance): array
    {
        // V110: moddho-rater pore ager diner open session thakle
        // Overview Check-in dekhato, check-out kora jeto na.
        $session = $user ? $attendance->openSessionFor($user) : null;

        return [
            'available' => $attendance->available(),
            'checked_in' => (bool) $session?->isCheckedIn(),
            'checked_out' => (bool) $session?->check_out_at,
            'on_break' => (bool) $session?->openBreak(),
            'status' => $session?->status,
            'late_minutes' => (int) ($session?->late_minutes ?? 0),
            'check_in_label' => $session?->check_in_at
                ? 'In '.$session->check_in_at->copy()->setTimezone($attendance->timezone())->format('g:i A')
                : 'Not checked in yet',
            'hours_today_label' => AttendanceSession::hoursLabel(
                $attendance->liveWorkedMinutes($session)),
        ];
    }


    protected function loadIntakeRiver(TaskService $tasks): array
    {
        return $tasks->intakeBySource()->map(fn (array $group) => [
            'label' => $group['label'],
            'count' => $group['count'],
            'oldest_label' => $group['oldest']?->diffForHumans() ?? '',
            'first_title' => $group['items']->first()?->title,
        ])->all();
    }

    protected function loadTimeline(array $monitor): array
    {
        return $monitor['timeline']->map(fn ($task) => [
            'time' => $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('g:i A'),
            'title' => $task->title,
            'assignee' => $task->assignee?->name,
            'status' => $task->status,
            'overdue' => $task->isOverdue(),
        ])->all();
    }

    /** V189: legacy month "2027-1" / "1/2027" -> "2027-01". */
    protected function monthLabel(?string $month): string
    {
        $value = trim((string) $month);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})$/', $value, $m)
            && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return $m[1].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{4})$/', $value, $m)
            && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
            return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
        }

        return $value;
    }

    protected function mediaUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') || str_starts_with($path, '/')) {
            return $path;
        }

        return asset('storage/'.$path);
    }
}
