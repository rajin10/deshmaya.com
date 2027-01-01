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

    public bool $onBreak = false;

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
        $this->date = request('date', $today->toDateString());
        try {
            $selected = Carbon::createFromFormat('Y-m-d', $this->date, $tz)->startOfDay();
        } catch (\Throwable) {
            $selected = $today;
            $this->date = $today->toDateString();
        }

        $this->me = [
            'name' => $user->name,
            'first' => str($user->name)->before(' ')->toString(),
            'initials' => str($user->name)->explode(' ')->take(2)->map(fn ($p) => strtoupper(substr($p, 0, 1)))->implode(''),
            'designation' => $user->designation,
            'email' => $user->email,
            'phone' => $user->phone,
            'photo' => $user->photo_path ? asset('storage/'.$user->photo_path) : null,
        ];

        $attendance = app(AttendanceService::class);
        $session = $attendance->openSessionFor($user);
        $this->checkedIn = (bool) $session?->isCheckedIn();
        $this->onBreak = (bool) $session?->openBreak();

        // The office week runs Saturday through Friday.
        $start = $today->copy();
        while ($start->dayOfWeek !== Carbon::SATURDAY) {
            $start->subDay();
        }
        for ($i = 0; $i < 7; $i++) {
            $day = $start->copy()->addDays($i);
            $assigned = Task::where('assigned_to', $user->id)
                ->whereBetween('due_at', [$day->copy()->setTimezone('UTC'), $day->copy()->endOfDay()->setTimezone('UTC')])
                ->count();
            $done = Task::where('assigned_to', $user->id)
                ->whereIn('status', ['submitted', 'qa_review', 'approved'])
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
            ->with(['assigner:id,name', 'assets', 'checklist'])
            ->whereBetween('due_at', [$selected->copy()->setTimezone('UTC'), $selected->copy()->endOfDay()->setTimezone('UTC')])
            ->orderBy('due_at')->get();
        // Tasks without a due date still belong on today's list.
        if ($selected->isSameDay($today)) {
            $dayTasks = $dayTasks->concat(Task::where('assigned_to', $user->id)
                ->with(['assigner:id,name', 'assets', 'checklist'])
                ->whereNull('due_at')->whereNotIn('status', ['approved', 'cancelled'])->get());
        }
        $this->tasks = $dayTasks->map(fn (Task $t) => [
            'id' => $t->id,
            'name' => $t->title,
            'brief' => $t->brief,
            'assigned_at' => $t->assigned_at?->copy()->setTimezone($tz)->format('d M, h:i A'),
            'assigned_by' => $t->assigner?->name,
            'planned_start_at' => $t->planned_start_at?->copy()->setTimezone($tz)->format('d M, h:i A'),
            'due_at' => $t->due_at?->copy()->setTimezone($tz)->format('d M, h:i A'),
            'meta' => ucfirst((string) $t->priority).' priority'.($t->due_at ? ', due '.$t->due_at->copy()->setTimezone($tz)->format('d M, h:i A') : ''),
            'priority' => ucfirst((string) $t->priority),
            'status' => $t->status,
            'label' => match ($t->status) {
                'new', 'accepted', 'rework' => 'To do',
                'in_progress', 'blocked' => 'In progress',
                'submitted', 'qa_review' => 'Review',
                'approved' => 'Done',
                default => $t->statusLabel(),
            },
            'blocked_reason' => $t->blocked_reason,
            'proof_url' => safe_web_url($t->proof_url),
            'proof_path' => $t->proof_path,
            'proof_note' => $t->proof_note,
            'assets' => $t->assets->map(fn ($asset) => [
                'title' => $asset->title,
                'note' => $asset->note,
                'url' => safe_web_url($asset->url),
            ])->all(),
            'checklist' => $t->checklist->map(fn ($item) => [
                'label' => $item->label,
                'is_done' => $item->is_done,
            ])->all(),
        ])->all();
        $this->stats = [
            ['Total', count($this->tasks)],
            ['In progress', collect($this->tasks)->where('label', 'In progress')->count()],
            ['Done', collect($this->tasks)->whereIn('label', ['Done', 'Review'])->count()],
            ['Pending', collect($this->tasks)->where('label', 'To do')->count()],
        ];

        $daily = DailyUpdate::where('user_id', $user->id)
            ->whereDate('work_date', $today->toDateString())->first();
        $this->update = [
            'plan' => $daily?->plan ?? '',
            'done' => $daily?->done ?? '',
            'blockers' => $daily?->blockers ?? '',
            'tomorrow' => $daily?->tomorrow ?? '',
            'status' => $daily?->status,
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
                'from_is_employee' => $c->latestMessage->sender !== null,
                'initial' => strtoupper(substr($c->latestMessage->sender?->name ?? 'T', 0, 1)),
                'text' => $c->latestMessage->body,
                'time' => $c->latestMessage->created_at?->copy()->setTimezone($tz)->format('h:i A'),
            ])->values()->all();
    }
}
