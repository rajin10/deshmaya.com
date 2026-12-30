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
        $statusFilter = QueryParam::string(request()->query('status'));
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
            $query = Task::query()->with(['assignee'])->withCount('assets')
                ->whereNotIn('status', ['cancelled'])
                // V103: approved purono task 300 cap kheye notun open
                // task lukiye dito — open age, approved pore.
                ->orderByRaw("CASE WHEN status = 'approved' THEN 1 ELSE 0 END")
                ->orderByRaw('due_at IS NULL, due_at ASC')->limit(300);

            if (! $this->isManager) {
                $query->where('assigned_to', $user->id);
            } elseif ($personFilter > 0) {
                $query->where('assigned_to', $personFilter);
            }
            if (in_array($statusFilter, Task::STATUSES, true)) {
                $query->where('status', $statusFilter);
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
                'tasks' => $all->where('status', $status)->map(fn (Task $task) => [
                    'id' => $task->id,
                    'status' => $task->status,
                    'title' => $task->title,
                    'assignee' => $task->assignee?->name,
                    'assigned_to' => $task->assigned_to,
                    'priority' => $task->priority,
                    'progress' => max(0, min(100, (int) $task->progress_percent)),
                    'due_label' => $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('d M, g:i A'),
                    'due_value' => $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('Y-m-d\TH:i'),
                    'overdue' => $task->isOverdue(),
                    'assets' => (int) $task->assets_count,
                    'blocked_reason' => $task->blocked_reason,
                ])->values()->all(),
            ])->values()->all();

        // V103: assign form manager-only; staff snapshot e pathano hobe na.
        if (! $this->isManager) {
            return;
        }

        try {
            $this->templates = TaskTemplate::query()->where('is_active', true)
                ->orderBy('name')->limit(100)->get(['id', 'name'])
                ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->all();
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            // V122: legacy is_active null staff o picker e.
            $this->people = User::query()->whereNotNull('role')->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))->orderBy('name')
                ->limit(200)->get(['id', 'name', 'designation']) // V115
                ->map(fn (User $p) => ['id' => $p->id, 'assignable' => true, 'name' => $p->name.($p->designation ? ' · '.$p->designation : '')])->all();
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
                    'assignable' => (bool) ($filtered->role || $filtered->is_admin)
                        && $filtered->is_active !== false];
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
