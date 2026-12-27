<?php

namespace App\Filament\Operations\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Assign Board / All Tasks (Step 5, Work group): kanban columns by
 * status. OM sees everyone; other staff see the board read-only for
 * their own tasks (full control stays in My Tasks).
 */
class TaskBoard extends Page
{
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

    public function mount(TaskService $tasks): void
    {
        $user = Auth::user();
        $this->isManager = $tasks->isManager($user);
        $this->available = $tasks->available();

        if (! $this->available || ! $user) {
            return;
        }

        $personFilter = (int) request()->query('person', 0);
        $statusFilter = (string) request()->query('status', '');

        try {
            $query = Task::query()->with(['assignee', 'assets'])
                ->whereNotIn('status', ['cancelled'])
                ->orderByRaw('due_at IS NULL, due_at ASC')->limit(300);

            if (! $this->isManager) {
                $query->where('assigned_to', $user->id);
            } elseif ($personFilter > 0) {
                $query->where('assigned_to', $personFilter);
            }
            if (in_array($statusFilter, Task::STATUSES, true)) {
                $query->where('status', $statusFilter);
            }

            $all = $query->get();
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
                    'title' => $task->title,
                    'assignee' => $task->assignee?->name,
                    'priority' => $task->priority,
                    'progress' => (int) $task->progress_percent,
                    'due_label' => $task->due_at?->format('d M, g:i A'),
                    'overdue' => $task->isOverdue(),
                    'assets' => $task->assets->count(),
                    'blocked_reason' => $task->blocked_reason,
                ])->values()->all(),
            ])->values()->all();

        try {
            $this->people = User::query()->whereNotNull('role')->orderBy('name')
                ->limit(50)->get(['id', 'name'])
                ->map(fn (User $p) => ['id' => $p->id, 'name' => $p->name])->all();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
