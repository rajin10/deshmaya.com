<?php
namespace App\Filament\Staff\Pages;
use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Filament\Pages\Dashboard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use App\Models\Task;
use App\Models\WorkIntakeItem;
use App\Services\AttendanceService;
use App\Services\PresenceService;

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
    public int $intakeOpen = 0;
    public array $attendance = [];
    public string $focus = '';

    public function mount(): void
    {
        $user = Auth::user();
        $this->me = ['name' => $user->name, 'role' => $user->role?->label() ?? 'Team', 'initials' => $user->initials()];
        if (Schema::hasTable('tasks')) {
            $tasks = Task::where('assigned_to', $user->id)->whereNotIn('status', ['approved','cancelled'])->orderBy('due_at')->limit(8)->get();
            $this->myTasks = $tasks->map(fn ($t) => ['title' => $t->title, 'status' => $t->status, 'due' => $t->due_at?->format('d M, h:i A')])->all();
            $this->openTasks = $tasks->count();
        }
        if (Schema::hasTable('work_intake_items')) {
            $this->intakeOpen = WorkIntakeItem::where('status', 'open')->count();
        }
        $session = app(AttendanceService::class)->todayFor($user); $this->attendance = ['checked_in' => (bool) ($session?->check_in_at)];
        $this->focus = $this->openTasks > 0 ? 'Prothome sobcheye kacher deadline er kajta sesh koro.' : 'Notun kaj ashle ekhane dekhabe. Intake check koro.';
        app(PresenceService::class)->touch($user, request()->path());
    }
}
