<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\DailyUpdate;
use App\Models\User;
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

    /** @var array<int, array<string, mixed>> */
    public array $pendingOlder = [];

    public int $pendingOlderTotal = 0;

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
                'status' => \App\Support\TextGuard::statusKey((string) $row['status']),
                'submitted' => $row['submitted'],
                'update' => $row['update'] ? $this->row($row['update']) : null,
            ])->all();
            // V179: midnight par howa pending review.
            $this->pendingOlderTotal = $updates->pendingOlderTotal();
            $this->pendingOlder = $updates->pendingOlder()
                ->map(fn (DailyUpdate $update) => [
                    'name' => $update->user?->name,
                    'designation' => $update->user?->designationLabel(),
                    'update' => $this->row($update),
                ])->all();
        }
    }

    protected function reviewerName(DailyUpdate $update): ?string
    {
        if ($update->reviewer) {
            return $update->reviewer->name;
        }
        if (! $update->reviewed_by) {
            return null;
        }
        try {
            $gone = User::withTrashed()->find($update->reviewed_by, ['id', 'name']);
        } catch (\Throwable $e) {
            report($e);
            $gone = null;
        }

        return $gone ? $gone->name.' (deleted)' : null;
    }

    protected function row(DailyUpdate $update): array
    {
        return [
            'id' => $update->id,
            'date' => $update->work_date?->format('d M Y'),
            'work_date' => $update->work_date?->format('Y-m-d'),
            // V147: legacy ' Submitted ' review form peto na.
            'status' => \App\Support\TextGuard::statusKey((string) $update->status),
            // V193: correction draft eo resubmit form dekhabe.
            'correction_draft' => \App\Support\TextGuard::statusKey(
                    (string) $update->status) === 'draft'
                && $update->reviewed_by !== null,
            'status_label' => $update->statusLabel(),
            'plan' => $update->plan,
            'done' => $update->done,
            'blockers' => $update->blockers,
            'tomorrow' => $update->tomorrow,
            'review_note' => $update->review_note,
            // V183: reviewer relation withTrashed na —
            // deleted reviewer er naam hariye "the Operation
            // Manager" hoye jeto; naam + (deleted) rakho.
            'reviewer' => $this->reviewerName($update),
            'submitted_at' => $update->submitted_at
                ?->copy()->setTimezone('Asia/Dhaka')->format('g:i A'),
            // V173: review stale-content stamp.
            'stamp' => \App\Services\DailyUpdateService::contentStamp($update),
        ];
    }
}
