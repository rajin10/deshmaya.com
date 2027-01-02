<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\Task;
use App\Services\ConversationService;
use App\Services\TaskService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * My Tasks (Step 5, Work group): own tasks with asset bundle,
 * checklist and accept/start/block/submit-proof actions. Isolation:
 * a person only ever sees tasks assigned to them here.
 */
class MyTasks extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['work', 'my_tasks'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|\UnitEnum|null $navigationGroup = 'Work';

    protected static ?string $navigationLabel = 'My Tasks';

    protected static ?string $title = 'My Tasks';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'my-tasks';

    protected string $view = 'filament.operations.pages.my-tasks';

    public bool $available = false;

    /** @var array<int, array<string, mixed>> */
    public array $tasks = [];

    public int $tasksTotal = 0;

    public function mount(TaskService $tasks, ConversationService $conversations): void
    {
        $user = Auth::user();
        $this->available = $tasks->available();

        if (! $this->available || ! $user) {
            return;
        }

        $this->tasksTotal = $tasks->myTasksCount($user);
        $this->tasks = $tasks->myTasks($user)->map(fn (Task $task) => [
            'id' => $task->id,
            'title' => $task->title,
            'brief' => $task->brief,
            // V147: legacy status e Accept/Start/Submit button
            // gayeb thakto, checklist lock ulta dekhaito.
            'status' => \App\Support\TextGuard::statusKey((string) $task->status),
            'status_label' => $task->statusLabel(),
            // V185: legacy ' High '/'URGENT' card e raw
            // dekhaito (QualityReview V184 er motoi normalize,
            // unknown jemon ache temon-i thakbe).
            'priority' => \App\Support\TextGuard::statusKey((string) $task->priority),
            // V124: legacy progress 100 er beshi/negative hole
            // bar + aria-valuenow range er baire jeto.
            'progress' => max(0, min(100, (int) $task->progress_percent)),
            'due_label' => $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('d M, g:i A'),
            'overdue' => $task->isOverdue(),
            'blocked_reason' => $task->blocked_reason,
            'assets' => $task->assets->map(fn ($a) => [
                'type' => $a->type, 'title' => $a->title,
                'url' => safe_web_url($a->url), 'note' => $a->note,
                'is_required' => (bool) $a->is_required,
                // V173: file asset download link.
                'download_url' => filled($a->path)
                    ? route('tasks.asset-download', [$task->id, $a->id])
                    : null,
            ])->all(),
            'thread_url' => ($thread = $conversations->ensureTaskThread($task))
                ? url('/operations/inbox?conversation='.$thread->id) : null,
            // V125: review te checklist button dead chilo.
            'can_toggle_checklist' => $tasks->isManager($user)
                || ! in_array(\App\Support\TextGuard::statusKey((string) $task->status),
                    ['submitted', 'qa_review'], true),
            'checklist' => $task->checklist->map(fn ($c) => [
                'id' => $c->id, 'label' => $c->label, 'is_done' => (bool) $c->is_done,
            ])->all(),
        ])->all();
    }
}
