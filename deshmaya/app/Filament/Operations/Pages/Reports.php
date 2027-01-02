<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Models\AttendanceSession;
use App\Services\ReportService;
use App\Support\QueryParam;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Reports (Step 9): period summary + person scorecard. */
class Reports extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['reports', 'reports'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';
    protected static ?string $navigationLabel = 'Reports';
    protected static ?string $title = 'Reports';
    protected static ?int $navigationSort = 1;
    protected static ?string $slug = 'reports';
    protected string $view = 'filament.operations.pages.reports';

    public array $summary = [];
    public string $period = 'monthly';
    public string $date = '';
    public array $periods = ['daily' => 'Daily', 'monthly' => 'Monthly', 'yearly' => 'Yearly'];

    public function mount(ReportService $reports): void
    {
        $user = Auth::user();
        // V188: ?period=DAILY casing e Monthly hoye jeto.
        $period = \App\Support\TextGuard::statusKey(
            QueryParam::string(request()->query('period'), 'monthly'));
        $this->period = in_array($period, ReportService::PERIODS, true) ? $period : 'monthly';
        // V189: space-wala date link e filter hariye jeto.
        $requested = \App\Support\TextGuard::unicodeTrim(QueryParam::string(request()->query('date')));
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $requested, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        $this->date = $valid ? $requested : now($reports->timezone())->toDateString();
        $this->summary = $user ? $reports->summary($user, $this->period, $this->date) : [];
        if (isset($this->summary['attendance'])) {
            $this->summary['attendance']['worked_label'] =
                AttendanceSession::hoursLabel($this->summary['attendance']['worked_minutes']);
            $this->summary['attendance']['overtime_label'] =
                AttendanceSession::hoursLabel($this->summary['attendance']['overtime_minutes']);
        }
    }
}
