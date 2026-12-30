<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\DailyUpdate;
use App\Services\DailyUpdateService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Daily Updates (Step 7, Work group): own auto-filled submit form +
 * history for everyone; OM sees team submitted/missing today and
 * reviews each update (approved / needs correction).
 */
class DailyUpdates extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['work', 'daily_updates'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|\UnitEnum|null $navigationGroup = 'Work';

    protected static ?string $navigationLabel = 'Daily Updates';

    protected static ?string $title = 'Daily Updates';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'daily-updates';

    protected string $view = 'filament.operations.pages.daily-updates';

    public bool $available = false;

    public bool $isManager = false;

    public string $workDate = '';

    public bool $cutoffPassed = false;

    public string $cutoffLabel = '';

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var array<string, mixed>|null */
    public ?array $today = null;

    /** @var array<int, array<string, mixed>> */
    public array $history = [];

    /** @var array<int, array<string, mixed>> */
    public array $team = [];

    /** @var array<string, int> */
    public array $counts = [];

    public int $teamTotal = 0;

    public function mount(DailyUpdateService $updates): void
    {
        $user = Auth::user();
        $this->available = $updates->available();
        $this->isManager = $updates->isManager($user);
        $this->workDate = $updates->workDate();
        $this->cutoffPassed = $updates->cutoffPassed();
        $this->cutoffLabel = \Carbon\Carbon::parse(
            config('dashboard.attendance.daily_update_cutoff', '21:00'))->format('g:i A');

        if (! $user) {
            return;
        }

        $auto = $updates->autoFill($user);
        $today = $updates->todayFor($user);
        // Ajker row thakle jemon ache temon (clear kora field
        // faka thakbe, auto-fill abar bosbe na).
        $this->form = [
            'plan' => $today ? ($today->plan ?? '') : $auto['plan'],
            'done' => $today ? ($today->done ?? '') : $auto['done'],
            'blockers' => $today ? ($today->blockers ?? '') : $auto['blockers'],
            'tomorrow' => $today ? ($today->tomorrow ?? '') : $auto['tomorrow'],
            'hours_label' => $auto['hours_label'],
            'completed_count' => $auto['completed_count'],
            'open_count' => $auto['open_count'],
        ];
        $this->today = $today ? $this->row($today) : null;
        $this->history = $updates->historyFor($user)
            ->map(fn (DailyUpdate $update) => $this->row($update))->all();

        if ($this->isManager) {
            $this->counts = $updates->countsToday();
            $this->teamTotal = $updates->staffCount();
            $this->team = $updates->teamForDate()->map(fn (array $row) => [
                'name' => $row['user']->name,
                'designation' => $row['user']->designationLabel(),
                'status' => $row['status'],
                'submitted' => $row['submitted'],
                'update' => $row['update'] ? $this->row($row['update']) : null,
            ])->all();
        }
    }

    protected function row(DailyUpdate $update): array
    {
        return [
            'id' => $update->id,
            'date' => $update->work_date?->format('d M Y'),
            'status' => $update->status,
            'status_label' => $update->statusLabel(),
            'plan' => $update->plan,
            'done' => $update->done,
            'blockers' => $update->blockers,
            'tomorrow' => $update->tomorrow,
            'review_note' => $update->review_note,
            'reviewer' => $update->reviewer?->name,
            'submitted_at' => $update->submitted_at
                ?->copy()->setTimezone('Asia/Dhaka')->format('g:i A'),
        ];
    }
}
