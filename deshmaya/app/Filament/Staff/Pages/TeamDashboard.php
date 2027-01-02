<?php

namespace App\Filament\Staff\Pages;

use App\Models\Conversation;
use App\Models\DailyUpdate;
use App\Models\Task;
use App\Services\AttendanceService;
use BackedEnum;
use Carbon\Carbon;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;
use App\Support\QueryParam;
use Illuminate\Support\Facades\Auth;

/**
 * Team Member home — Fahad's Team_dashboard design integrated with
 * real tasks, attendance, daily update, inbox and profile data.
 */
class TeamDashboard extends Dashboard
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?string $navigationLabel = 'Home';

    protected static ?string $title = 'Team';

    protected static ?string $slug = '';

    protected string $view = 'filament.staff.pages.team-dashboard';

    public array $me = [];

    public bool $checkedIn = false;

    public bool $checkedOut = false;

    public array $week = [];

    public int $weekDone = 0;

    public int $weekTotal = 0;

    public int $weekPct = 0;

    public string $date = '';

    public array $dates = [];

    public array $tasks = [];

    public array $stats = [];

    public array $update = [];

    public int $filled = 0;

    public array $messages = [];

    public function mount(): void
    {
        $user = Auth::user();
        $tz = 'Asia/Dhaka';
        $today = Carbon::now($tz)->startOfDay();
        // V140: ?date[]=x array hoye 500 hoto; strict Y-m-d
        // na hole ajker date (2026-02-31 overflow o na).
        $requested = QueryParam::string(request()->query('date'), $today->toDateString());
        $selected = $today;
        $this->date = $today->toDateString();
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $requested) === 1) {
            try {
                $parsed = Carbon::createFromFormat('Y-m-d', $requested, $tz)->startOfDay();
                if ($parsed->format('Y-m-d') === $requested) {
                    $selected = $parsed;
                    $this->date = $requested;
                }
            } catch (\Throwable) {
                // Fall back to today above.
            }
        }

        $this->me = [
            'name' => $user->name,
            'first' => str($user->name)->before(' ')->toString(),
            'initials' => str($user->name)->explode(' ')->take(2)->map(fn ($p) => strtoupper(substr($p, 0, 1)))->implode(''),
            'designation' => $user->designation ?: 'Team Member',
            'email' => $user->email,
            'phone' => $user->phone,
            'photo' => $user->photo_path ? asset('storage/'.$user->photo_path) : null,
        ];

        $session = app(AttendanceService::class)->openSessionFor($user);
        $this->checkedIn = (bool) $session?->isCheckedIn();
        $this->checkedOut = (bool) ($session?->check_in_at && $session?->check_out_at);

        // Saturday–Thursday week like the design, real assigned tasks.
        $start = $today->copy();
        while ($start->dayOfWeek !== Carbon::SATURDAY) {
            $start->subDay();
        }
        for ($i = 0; $i < 6; $i++) {
            $day = $start->copy()->addDays($i);
            // V149: future-created task week/day te asto;
            // cancelled assigned e, submitted done e count
            // hoto (SalesTools e done = approved only).
            $notFuture = fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('created_at')->orWhere('created_at', '<=', now()));
            $assigned = Task::where('assigned_to', $user->id)
                ->tap($notFuture)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'cancelled'")
                ->whereBetween('due_at', [$day->copy()->setTimezone('UTC'), $day->copy()->endOfDay()->setTimezone('UTC')])
                ->count();
            $done = Task::where('assigned_to', $user->id)
                ->tap($notFuture)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'approved'")
                ->whereBetween('due_at', [$day->copy()->setTimezone('UTC'), $day->copy()->endOfDay()->setTimezone('UTC')])
                ->count();
            $this->week[] = ['label' => $day->format('D'), 'assigned' => $assigned, 'done' => $done];
            $this->weekTotal += $assigned;
            $this->weekDone += $done;
        }
        $this->weekPct = $this->weekTotal ? (int) round($this->weekDone * 100 / $this->weekTotal) : 0;

        for ($i = -2; $i <= 4; $i++) {
            $day = $today->copy()->addDays($i);
            $this->dates[] = ['date' => $day->toDateString(), 'wd' => $day->format('D'), 'num' => $day->format('j')];
        }

        $dayTasks = Task::where('assigned_to', $user->id)
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->whereBetween('due_at', [$selected->copy()->setTimezone('UTC'), $selected->copy()->endOfDay()->setTimezone('UTC')])
            ->orderBy('due_at')->get();
        // Tasks without a due date still belong on today's list.
        if ($selected->isSameDay($today)) {
            $dayTasks = $dayTasks->concat(Task::where('assigned_to', $user->id)
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereNull('due_at')
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('approved','cancelled')")->get());
        }
        // V140: legacy 'In_Progress' casing e blade proof/submit
        // option lukiye dito — known status canonical pathao
        // (RoleOverview V138 er motoi), unknown token.
        $this->tasks = $dayTasks->map(function (Task $t) use ($tz) {
            $norm = \App\Support\TextGuard::statusKey((string) $t->status);
            $known = in_array($norm, Task::STATUSES, true);
            // V148: legacy title/priority raw asto (RoleOverview
            // te masked chilo) — bhag kora contact shoho sob
            // displayed field eksathe maskSplitRow check.
            $masked = \App\Support\ContactGuard::maskSplitRow(
                ['title' => $t->title,
                    'priority' => ucfirst((string) $t->priority),
                    'status_label' => $t->statusLabel()],
                ['title' => \App\Support\ContactGuard::maskText($t->title),
                    'priority' => \App\Support\ContactGuard::mask(
                        ucfirst((string) $t->priority)),
                    'status_label' => \App\Support\ContactGuard::mask(
                        $t->statusLabel())]);

            return [
                'id' => $t->id,
                'name' => $masked['title'],
                'meta' => ($masked['priority'] ?: 'Normal').' priority'.($t->due_at ? ', due '.$t->due_at->copy()->setTimezone($tz)->format('d M, h:i A') : ''),
                'status' => $known ? $norm
                    : \App\Support\ContactGuard::statusToken($t->status, Task::STATUSES),
                'label' => match ($known ? $norm : null) {
                    'new', 'accepted', 'rework' => 'To do',
                    'in_progress', 'blocked' => 'In progress',
                    'submitted', 'qa_review' => 'Review',
                    'approved' => 'Done',
                    default => $masked['status_label'],
                },
            ];
        })->all();
        // V149: bucket jog Total er soman hobe — cancelled
        // Total e na, Done sudhu approved, baki Pending.
        $statTasks = collect($this->tasks)
            ->reject(fn ($t) => ($t['status'] ?? null) === 'cancelled');
        $inProgress = $statTasks->where('label', 'In progress')->count();
        $doneCount = $statTasks->where('label', 'Done')->count();
        $this->stats = [
            ['Total', $statTasks->count()],
            ['In progress', $inProgress],
            ['Done', $doneCount],
            ['Pending', max(0, $statTasks->count() - $inProgress - $doneCount)],
        ];

        $daily = DailyUpdate::where('user_id', $user->id)
            ->whereDate('work_date', $today->toDateString())->first();
        $this->update = [
            'plan' => $daily?->plan ?? '',
            'done' => $daily?->done ?? '',
            'blockers' => $daily?->blockers ?? '',
            'tomorrow' => $daily?->tomorrow ?? '',
            // V140: legacy 'Submitted' daily editable form
            // dekhaito — canonical hole blade read-only kore.
            'status' => in_array(\App\Support\TextGuard::statusKey((string) $daily?->status),
                    ['draft', 'submitted', 'approved', 'needs_correction'], true)
                ? \App\Support\TextGuard::statusKey((string) $daily->status)
                : $daily?->status,
            'date_label' => $today->format('d F'),
        ];
        $this->filled = collect([$this->update['plan'], $this->update['done'], $this->update['blockers']])
            ->filter(fn ($v) => filled(trim((string) $v)))->count();

        // V136: participant row thaklei preview na — observer row
        // ar demoted OM er purono task thread inbox er motoi
        // accessibleIds diye atkate hobe, na hole body leak hoy.
        $this->messages = Conversation::whereIn('id',
            app(\App\Services\ConversationService::class)->accessibleIds($user))
            ->with(['latestMessage.sender', 'participants'])
            ->orderByDesc('last_message_at')->limit(10)->get()
            ->filter(fn ($c) => $c->latestMessage)
            ->map(fn ($c) => [
                'id' => $c->id,
                'from' => $c->latestMessage->sender?->name ?? $c->displayTitle($user),
                'initial' => strtoupper(substr($c->latestMessage->sender?->name ?? 'T', 0, 1)),
                'text' => $c->latestMessage->body,
                'time' => $c->latestMessage->created_at?->copy()->setTimezone($tz)->format('h:i A'),
            ])->values()->all();
    }
}
