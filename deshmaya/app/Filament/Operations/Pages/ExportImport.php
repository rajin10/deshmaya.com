<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Services\ExportImportService;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Export / Import (Step 9): CSV now; XLSX/PDF later, no fake buttons. */
class ExportImport extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['reports', 'export_import'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    protected static string|\UnitEnum|null $navigationGroup = 'Reports';
    protected static ?string $navigationLabel = 'Export / Import';
    protected static ?string $title = 'Export / Import';
    protected static ?int $navigationSort = 3;
    protected static ?string $slug = 'export-import';
    protected string $view = 'filament.operations.pages.export-import';

    public array $exportTypes = [];
    public array $importTypes = [];
    public bool $isManager = false;
    public string $from = '';
    public string $to = '';

    public function mount(ExportImportService $service): void
    {
        $user = Auth::user();
        $this->isManager = (bool) $user && $service->isManager($user);
        $this->from = now('Asia/Dhaka')->startOfMonth()->toDateString();
        $this->to = now('Asia/Dhaka')->endOfMonth()->toDateString(); // V108: UTC hole masher 1 tarikh sokale range ulta hoto
        $labels = ['attendance' => 'Attendance', 'tasks' => 'Tasks',
            'daily_updates' => 'Daily updates', 'payments' => 'Payments (OM/Accounts)',
            'payslips' => 'Payslips (own; OM all)', 'audit_log' => 'Audit log (OM)'];
        $this->exportTypes = collect(ExportImportService::EXPORT_TYPES)
            ->map(fn ($t) => ['value' => $t, 'label' => $labels[$t] ?? $t])->all();
        $this->importTypes = collect(ExportImportService::IMPORT_TYPES)
            ->map(fn ($t) => ['value' => $t, 'label' => ucfirst($t)])->all();
    }
}
