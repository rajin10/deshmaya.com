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

    public int $openTasks = 0;

    public int $waitingTasks = 0;

    public int $overdueTasks = 0;

    public ?string $nextDue = null;

    public array $attendance = [];

    public string $focus = '';

    /** Staff list for the simple task form (point 62). */
    public array $people = [];

    public function mount(): void
    {
        $user = Auth::user();
        $photo = $user->photo_path
            ? (str_starts_with($user->photo_path, 'http') ? $user->photo_path : asset('storage/'.$user->photo_path))
            : null;
        $this->me = [
            'name' => $user->name,
            'role' => $user->designationLabel(),
            'initials' => $user->initials(),
            'photo' => $photo,
        ];

        if (Schema::hasTable('tasks')) {
            $open = Task::where('assigned_to', $user->id)
                ->whereNotIn('status', ['approved', 'cancelled']);
            $actionable = (clone $open)->whereNotIn('status', ['submitted', 'qa_review']);
            $this->openTasks = (clone $actionable)->count();
            $this->waitingTasks = (clone $open)->whereIn('status', ['submitted', 'qa_review'])->count();
            $this->overdueTasks = (clone $actionable)
                ->whereNotNull('due_at')->where('due_at', '<', now())->count();
            $tasks = $open->with('checklist')->orderByRaw('due_at is null')->orderBy('due_at')
                ->limit(request()->boolean('all') ? 50 : 12)->get();
            $this->myTasks = $tasks->map(fn ($t) => [
                'id' => $t->id,
                'title' => $t->title,
                'brief' => $t->brief,
                'status' => $t->status,
                'status_label' => str_replace('_', ' ', (string) $t->status),
                'priority' => ucfirst((string) $t->priority),
                'due' => $t->due_at?->copy()->setTimezone('Asia/Dhaka')->format('d M, h:i A'),
                'checklist' => $t->checklist->map(fn ($c) => [
                    'id' => $c->id, 'label' => $c->label, 'is_done' => (bool) $c->is_done,
                ])->all(),
                'progress' => (int) $t->progress_percent,
                'overdue' => $t->due_at !== null && $t->due_at->isPast()
                    && ! in_array($t->status, ['submitted', 'qa_review'], true),
            ])->all();
            // V101: 12 ta waiting task list bhore dile actionable
            // task er deadline hariye jeto. Alada query, limit nai.
            $nextDueAt = (clone $actionable)
                ->whereNotNull('due_at')->orderBy('due_at')
                ->value('due_at');
            $this->nextDue = $nextDueAt
                ? \Carbon\Carbon::parse((string) $nextDueAt)->format('d M, h:i A')
                : null;
        }

        $session = app(AttendanceService::class)->todayFor($user);
        $this->attendance = [
            'checked_in' => (bool) ($session?->isCheckedIn()),
            'checked_out' => (bool) ($session?->check_out_at),
            // V100: stored UTC; Dhaka 9 AM showed as 03:00 AM.
            'in_at' => $session?->check_in_at?->copy()->setTimezone('Asia/Dhaka')->format('h:i A'),
            'out_at' => $session?->check_out_at?->copy()->setTimezone('Asia/Dhaka')->format('h:i A'),
        ];

        $this->focus = $this->overdueTasks > 0
            ? $this->overdueTasks.' late task'.($this->overdueTasks > 1 ? 's' : '').'. Do those first.'
            : ($this->openTasks > 0
                ? 'Start with the nearest deadline.'
                : ($this->waitingTasks > 0
                    ? 'All sent for review. Nothing pending.'
                    : 'No task now. New work will show here.'));

        $this->people = User::query()->whereNotNull('role')
            ->where(fn ($w) => $w->where('is_active', true)->orWhereNull('is_active'))
            ->orderBy('name')->get()
            ->map(fn (User $person) => [
                'id' => $person->id,
                'name' => $person->id === $user->id ? $person->name.' (me)' : $person->name,
            ])->all();

        app(PresenceService::class)->touch($user, request()->path());
    }
}
