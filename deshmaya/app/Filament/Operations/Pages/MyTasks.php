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

    public function mount(TaskService $tasks, ConversationService $conversations): void
    {
        $user = Auth::user();
        $this->available = $tasks->available();

        if (! $this->available || ! $user) {
            return;
        }

        $this->tasks = $tasks->myTasks($user)->map(fn (Task $task) => [
            'id' => $task->id,
            'title' => $task->title,
            'brief' => $task->brief,
            'status' => $task->status,
            'status_label' => $task->statusLabel(),
            'priority' => $task->priority,
            'progress' => (int) $task->progress_percent,
            'due_label' => $task->due_at?->copy()->setTimezone('Asia/Dhaka')->format('d M, g:i A'),
            'overdue' => $task->isOverdue(),
            'blocked_reason' => $task->blocked_reason,
            'assets' => $task->assets->map(fn ($a) => [
                'type' => $a->type, 'title' => $a->title,
                'url' => safe_web_url($a->url), 'note' => $a->note,
                'is_required' => (bool) $a->is_required,
            ])->all(),
            'thread_url' => ($thread = $conversations->ensureTaskThread($task))
                ? url('/operations/inbox?conversation='.$thread->id) : null,
            'checklist' => $task->checklist->map(fn ($c) => [
                'id' => $c->id, 'label' => $c->label, 'is_done' => (bool) $c->is_done,
            ])->all(),
        ])->all();
    }
}
