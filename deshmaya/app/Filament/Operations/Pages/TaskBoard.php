<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\TaskService;
use App\Support\QueryParam;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Assign Board / All Tasks (Step 5, Work group): kanban columns by
 * status. OM sees everyone; other staff see the board read-only for
 * their own tasks (full control stays in My Tasks).
 */
class TaskBoard extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['work', 'assign_board'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|\UnitEnum|null $navigationGroup = 'Work';

    protected static ?string $navigationLabel = 'Assign Board';

    protected static ?string $title = 'Assign Board';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'assign-board';

    protected string $view = 'filament.operations.pages.task-board';

    public bool $isManager = false;

    public bool $available = false;

    /** @var array<int, array<string, mixed>> */
    public array $columns = [];

    /** @var array<int, array<string, mixed>> */
    public array $people = [];

    /** V109: 300 cap — asol total + dekhano koyta. */
    public int $taskTotal = 0;

    public int $taskShown = 0;

    public int $personFilter = 0;

    public string $statusFilter = '';

    /** @var array<int, array<string, mixed>> SOP templates for assign form */
    public array $templates = [];

    public int $templatesTotal = 0; // V183

    public int $peopleTotal = 0; // V186

    public function mount(TaskService $tasks): void
    {
        $user = Auth::user();
        $this->isManager = $tasks->isManager($user);
        $this->available = $tasks->available();

        if (! $this->available || ! $user) {
            return;
        }

        // V124: invalid/cancelled status filter select e "All"
        // dekhato kintu board faka thakto; staff er person
        // filter snapshot eo jeto na.
        $personFilter = $this->personFilter = $this->isManager
            ? QueryParam::int(request()->query('person')) : 0;
        // V188: ?status=In_Progress casing e filter hariye jeto.
        $statusFilter = \App\Support\TextGuard::statusKey(
            QueryParam::string(request()->query('status')));
        $statusFilter = $this->statusFilter = in_array($statusFilter, Task::STATUSES, true)
            && $statusFilter !== 'cancelled' ? $statusFilter : '';

        if ($personFilter > 0) {
            try {
                if (! User::query()->whereKey($personFilter)->exists()) {
                    $personFilter = $this->personFilter = 0;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        try {
            // V147: legacy ' In_Progress '/' Cancelled ' status
            // count e dhukto kintu kono column e dekhaito na.
            $query = Task::query()->with(['assignee'])->withCount('assets')
                // V154: future-created task board e dekhaito.
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'cancelled'")
                // V103: approved purono task 300 cap kheye notun open
                // task lukiye dito — open age, approved pore.
                ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." = 'approved' THEN 1 ELSE 0 END")
                ->orderByRaw('due_at IS NULL, due_at ASC')->limit(300);

            if (! $this->isManager) {
                $query->where('assigned_to', $user->id);
            } elseif ($personFilter > 0) {
                $query->where('assigned_to', $personFilter);
            }
            if (in_array($statusFilter, Task::STATUSES, true)) {
                // V207: blank status mane new (V195) — ?status=new
                // filter e blank task hariye jeto.
                // V208: unknown legacy status ('pending_review')
                // o new — count e dhukto, column/filter e na.
                $query->where(fn ($w) => $w
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' = ?', [$statusFilter])
                    ->when($statusFilter === 'new', fn ($w) => $w
                        ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')
                            .' NOT IN ('.implode(',', array_map(
                                fn ($s) => "'{$s}'", Task::STATUSES)).')')));
            }

            // Count age (limit shoho count aggregate full total dey,
            // tobu clone kore limit soriye safe).
            $this->taskTotal = (clone $query)->limit(PHP_INT_MAX)->count();
            $all = $query->get();
            $this->taskShown = $all->count();
        } catch (\Throwable $e) {
            report($e);
            $all = collect();
        }

        $this->columns = collect(Task::STATUSES)
            ->reject(fn (string $s) => $s === 'cancelled')
            ->map(fn (string $status) => [
                'status' => $status,
                'label' => ucwords(str_replace('_', ' ', $status)),
                // V207: blank status count e dhukto kintu kono
                // column ei asto na — blank mane new (V195).
                // V208: unknown legacy status o New column e.
                'tasks' => $all->filter(fn (Task $task) =>
                    \App\Support\TextGuard::statusKey((string) $task->status) === $status
                    || ($status === 'new'
                        && ! in_array(\App\Support\TextGuard::statusKey(
                            (string) $task->status), Task::STATUSES, true)))
                    ->map(fn (Task $task) => [
                    'id' => $task->id,
                    'status' => $status,
                    'title' => $task->title,
                    'assignee' => $task->assignee?->name,
                    'assigned_to' => $task->assigned_to,
                    // V186: legacy ' High '/'URGENT' raw dekhaito,
                    // edit select eo match korto na (MyTasks V185
                    // er moto normalize). Hash er jonno raw alada
                    // rakha — server DB raw diyei hash milay,
                    // normalize korle stale guard bhul kore atkato.
                    'priority' => \App\Support\TextGuard::statusKey((string) $task->priority),
                    'priority_raw' => $task->priority,
                    'progress' => max(0, min(100, (int) $task->progress_percent)),
                    'due_label' => $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('d M, g:i A'),
                    'due_value' => $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i'),
                    'overdue' => $task->isOverdue(),
                    'assets' => (int) $task->assets_count,
                    'blocked_reason' => $task->blocked_reason,
                    // V173: submitted task er owner chole gele
                    // Edit form khulbe (deadlock rework).
                    'assignee_inactive' => $task->assigned_to !== null
                        && ($task->assignee === null
                            || $task->assignee->is_active === false
                            // V193: Viewer owner holeo Edit form
                            // khulbe (deadlock reassign).
                            || (! $task->assignee->is_admin
                                && ($task->assignee->staffRole() === null
                                    || $task->assignee->staffRole()
                                        === \App\Enums\StaffRole::Viewer))),
                ])->values()->all(),
            ])->values()->all();

        // V103: assign form manager-only; staff snapshot e pathano hobe na.
        if (! $this->isManager) {
            return;
        }

        try {
            // V183: cap-100 silent chilo — 101st template
            // (name order e pore) picker e asto na, notice o
            // chilo na; SopAssets er moto total bole dao.
            $templateQuery = TaskTemplate::query()->where('is_active', true);
            $this->templatesTotal = (clone $templateQuery)->count();
            $this->templates = $templateQuery
                ->orderBy('name')->limit(100)->get(['id', 'name'])
                ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->all();
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            // V122: legacy is_active null staff o picker e.
            // V147: WorkIntake er moto assignable assertAssignable
            // mirror — Viewer/invalid filter e thakbe, assign e na;
            // role-null admin o list e.
            // V186: cap-200 silent chilo — 201st manush assign/
            // filter select e asto na, notice o chilo na.
            $peopleQuery = User::query()
                ->where(fn ($q) => $q->where('is_admin', true)->orWhereNotNull('role'))
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'));
            $this->peopleTotal = (clone $peopleQuery)->count();
            $this->people = $peopleQuery->orderBy('name')
                ->limit(200)->get(['id', 'name', 'designation', 'role', 'is_admin', 'is_active']) // V115
                ->map(fn (User $p) => ['id' => $p->id,
                    'assignable' => $p->is_active !== false && ($p->is_admin
                        || ($p->staffRole() !== null
                            && $p->staffRole() !== \App\Enums\StaffRole::Viewer)),
                    'name' => $p->name.($p->designation ? ' · '.$p->designation : '')])->all();
        } catch (\Throwable $e) {
            report($e);
        }

        // V124: filter kora person picker cap/inactive er baire
        // hole select "Everyone" dekhato kintu board filter
        // korto — person ta list e dao, na thakle filter bad.
        if ($this->personFilter > 0
            && ! collect($this->people)->contains('id', $this->personFilter)) {
            try {
                $filtered = User::query()->find($this->personFilter, ['id', 'name', 'role', 'is_active', 'is_admin']);
            } catch (\Throwable $e) {
                report($e);
                $filtered = null;
            }
            if ($filtered) {
                // V125: filter-only person create/edit select eo
                // assignable dekhato, submit e dead error.
                $this->people[] = ['id' => $filtered->id, 'name' => $filtered->name,
                    'assignable' => $filtered->is_active !== false
                        && ($filtered->is_admin
                            || ($filtered->staffRole() !== null
                                && $filtered->staffRole() !== \App\Enums\StaffRole::Viewer))];
            } else {
                $this->personFilter = 0;
            }
        }

        // Current assignee inactive / role-null / 50 cap er baire
        // hole edit select e tar option thakto na, save korlei
        // prothom person ke reassign hoye jeto. Protita task e
        // current assignee option alada kore rakha holo.
        $peopleIds = array_map('intval', array_column($this->people, 'id'));
        foreach ($this->columns as $ci => $column) {
            foreach ($column['tasks'] as $ti => $task) {
                $this->columns[$ci]['tasks'][$ti]['assignee_option'] =
                    $task['assigned_to']
                    && ! in_array((int) $task['assigned_to'], $peopleIds, true)
                        ? ['id' => (int) $task['assigned_to'],
                            'name' => ($task['assignee'] ?: 'Current assignee').' (current)']
                        : null;
            }
        }
    }
}
