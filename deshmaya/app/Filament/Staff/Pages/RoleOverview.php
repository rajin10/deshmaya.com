<?php

namespace App\Filament\Staff\Pages;

use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\PresenceService;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * Sales / Business Development home. Short text, own tasks with real
 * actions, correct check-in state. Role pages (quotes, partners)
 * build on this in later versions.
 */
class RoleOverview extends Dashboard
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?string $navigationLabel = 'Home';

    protected static ?string $title = 'Home';

    protected static ?string $slug = '';

    protected string $view = 'filament.staff.pages.role-overview';

    public array $me = [];

    public array $myTasks = [];

    /** All open+waiting tasks (myTasks list cap er baire shoho). */
    public int $totalTasks = 0;

    public bool $showingAllTasks = false;

    public int $openTasks = 0;

    public int $waitingTasks = 0;

    public int $overdueTasks = 0;

    public ?string $nextDue = null;

    public bool $nextDueLate = false;

    public array $attendance = [];

    public string $focus = '';

    /** Staff list for the simple task form (point 62). */
    public array $people = [];

    public function mount(): void
    {
        $user = Auth::user();
        // V122: me hero te dekhabe; unused initials/photo
        // dead chilo, bad.
        $this->me = [
            'name' => $user->name,
            'role' => $user->designationLabel(),
        ];

        if (Schema::hasTable('tasks')) {
            // V138: legacy ' Approved '/'Submitted' casing e
            // home count vul + actionable task dead-end chilo —
            // SalesTools er motoi LOWER(TRIM(status)).
            $open = Task::where('assigned_to', $user->id)
                ->whereRaw("LOWER(TRIM(status)) NOT IN ('approved','cancelled')");
            $actionable = (clone $open)
                ->whereRaw("LOWER(TRIM(status)) NOT IN ('submitted','qa_review')");
            $this->openTasks = (clone $actionable)->count();
            $this->waitingTasks = (clone $open)
                ->whereRaw("LOWER(TRIM(status)) IN ('submitted','qa_review')")->count();
            $this->overdueTasks = (clone $actionable)
                ->whereNotNull('due_at')->where('due_at', '<', now())->count();
            $this->totalTasks = $this->openTasks + $this->waitingTasks;
            $this->showingAllTasks = request()->boolean('all');
            // V109: ?all=1 eo limit 50 chilo — 50+ task hole
            // "Show all" link nijei loop korto. All mane 200,
            // tar beshi hole blade "Showing X of Y" bole.
            // V110: waiting (submitted/qa) task age slot kheye
            // actionable late task 12 er baire lukiye dito.
            // Actionable age, tarpor waiting; due onujayi.
            $tasks = $open->with('checklist')
                ->orderByRaw("CASE WHEN LOWER(TRIM(status)) IN ('submitted', 'qa_review') THEN 1 ELSE 0 END")
                ->orderByRaw('due_at is null')->orderBy('due_at')
                ->limit($this->showingAllTasks ? 200 : 12)->get();
            $this->myTasks = $tasks->map(fn ($t) => [
                'id' => $t->id,
                'title' => $t->title,
                'brief' => $t->brief,
                // V121: legacy status snapshot e raw jeto.
                // Known status jemon ache (blade compare kore),
                // legacy hole token — compare emniteo milto na.
                // V138: known status casing-variant hole canonical
                // pathao — blade button dekhabe, legacy token na.
                'status' => in_array(strtolower(trim((string) $t->status)), Task::STATUSES, true)
                    ? strtolower(trim((string) $t->status))
                    : \App\Support\ContactGuard::statusToken(
                        $t->status, Task::STATUSES),
                // V119: raw lowercase "qa review" dekhaito.
                // V121: label eo legacy contact masked.
                'status_label' => \App\Support\ContactGuard::mask(
                    $t->statusLabel()),
                'priority' => \App\Support\ContactGuard::mask(
                    ucfirst((string) $t->priority)),
                // V122: year chara due date year-boundary te ambiguous.
                'due' => $t->due_at?->copy()->setTimezone('Asia/Dhaka')->format('d M Y, h:i A'),
                'checklist' => $t->checklist->map(fn ($c) => [
                    'id' => $c->id, 'label' => $c->label, 'is_done' => (bool) $c->is_done,
                ])->all(),
                // V122: legacy progress 100 er beshi hole bar/aria venge jeto.
                'progress' => max(0, min(100, (int) $t->progress_percent)),
                // V125: legacy status task e button/note kichui
                // chilo na — blade "ask OM" dekhabe.
                'legacy_status' => ! in_array(strtolower(trim((string) $t->status)), \App\Models\Task::STATUSES, true),
                'overdue' => $t->due_at !== null && $t->due_at->isPast()
                    && ! in_array(strtolower(trim((string) $t->status)), ['submitted', 'qa_review'], true),
            ])->all();
            // V101: 12 ta waiting task list bhore dile actionable
            // task er deadline hariye jeto. Alada query, limit nai.
            $nextDueAt = (clone $actionable)
                ->whereNotNull('due_at')->orderBy('due_at')
                ->value('due_at');
            // V106: value() raw UTC string dey — row Dhaka, header
            // 6 ghonta age dekhato. Dhaka te convert kore dao.
            $nextDueCarbon = $nextDueAt
                ? \Carbon\Carbon::parse((string) $nextDueAt, 'UTC') : null;
            $this->nextDue = $nextDueCarbon
                ? $nextDueCarbon->copy()->setTimezone('Asia/Dhaka')
                    ->format('d M Y, h:i A')
                : null;
            // V119: past deadline keo "Next deadline" bolto.
            $this->nextDueLate = $nextDueCarbon !== null
                && $nextDueCarbon->isPast();
        }

        // V110: gotokal check-out na korle home e Check-in loop
        // hoto, check-out button asto na. Open session nao.
        $attendanceService = app(AttendanceService::class);
        $session = $attendanceService->openSessionFor($user);
        $openPrior = (bool) $session?->isCheckedIn()
            && $session->work_date?->toDateString() !== $attendanceService->workDate();
        $this->attendance = [
            'checked_in' => (bool) ($session?->isCheckedIn()),
            'checked_out' => (bool) ($session?->check_out_at),
            'open_prior' => $openPrior,
            'open_since_label' => $openPrior
                ? $session->work_date?->format('d M Y') : null,
            // V100: stored UTC; Dhaka 9 AM showed as 03:00 AM.
            'in_at' => $session?->check_in_at?->copy()->setTimezone('Asia/Dhaka')->format('h:i A'),
            'out_at' => $session?->check_out_at?->copy()->setTimezone('Asia/Dhaka')->format('h:i A'),
        ];

        $this->focus = $this->overdueTasks > 0
            ? $this->overdueTasks.' late task'.($this->overdueTasks > 1 ? 's' : '').'. Do those first.'
            : ($this->openTasks > 0
                ? ($this->nextDue
                    ? 'Start with the nearest deadline.'
                    : 'Start with your open tasks.')
                : ($this->waitingTasks > 0
                    ? 'All sent for review. Nothing pending.'
                    : 'No task now. New work will show here.'));

        // V109: admin er role null — whereNotNull('role') take
        // quick-task list theke baad dito, othocho controller
        // admin ke assignee hishebe ney.
        $peopleRows = User::query()
            ->where(fn ($w) => $w->whereNotNull('role')->orWhere('is_admin', true))
            ->where(fn ($w) => $w->where('is_active', true)->orWhereNull('is_active'))
            ->orderBy('name')->get();
        // V125: ek-i namer dujon thakle task vul joner kache
        // jeto — duplicate name e #id (V124 owner select er moto).
        $nameCounts = $peopleRows->countBy(
            fn (User $person) => \App\Support\TextGuard::normKey($person->name));
        $this->people = $peopleRows
            ->map(fn (User $person) => [
                'id' => $person->id,
                'name' => ($person->id === $user->id ? $person->name.' (me)' : $person->name)
                    .(($nameCounts[\App\Support\TextGuard::normKey($person->name)] ?? 0) > 1
                        ? ' #'.$person->id : ''),
            ])->all();

        // V128: path activity bool er jaygay jeto — current_path
        // save hoto na, ip/user-agent o muche jeto.
        app(PresenceService::class)->touch($user, true,
            '/'.request()->path(), request()->ip(),
            request()->userAgent());
    }
}
