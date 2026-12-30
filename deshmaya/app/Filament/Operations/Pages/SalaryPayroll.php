<?php
namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\User;
use App\Services\PayrollService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Salary & Payroll (Step 8) Money group.
 * OM: structures, generate/adjust/approve/release. Others: own payslips only.
 */
class SalaryPayroll extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['money', 'salary_payroll'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|\UnitEnum|null $navigationGroup = 'Money';
    protected static ?string $navigationLabel = 'Salary & Payroll';
    protected static ?string $title = 'Salary & Payroll';
    protected static ?int $navigationSort = 2;
    protected static ?string $slug = 'salary-payroll';
    protected string $view = 'filament.operations.pages.salary-payroll';

    public bool $isManager = false;
    public bool $available = false;
    public string $currentMonth = '';
    /** @var array<int, array<string, mixed>> */ public array $structures = [];
    /** @var array<int, array<string, mixed>> */ public array $runs = [];
    /** @var array<int, array<string, mixed>> */ public array $ownPayslips = [];
    /** @var array<int, array<string, mixed>> */ public array $staff = [];

    public function mount(PayrollService $payroll): void
    {
        $user = Auth::user();
        $this->isManager = $payroll->isManager($user);
        $this->available = $payroll->available();
        $this->currentMonth = now('Asia/Dhaka')->format('Y-m');
        if ($this->isManager) {
            // V118: structure ache emon inactive staff o picker
            // e thakbe — na hole tar structure edit/off hoto na.
            $structureUserIds = $payroll->structures()->pluck('user_id')->all();
            $this->staff = User::whereNotNull('role')
                ->where(fn ($q) => $q->where('is_active', true)
                    ->orWhereNull('is_active')
                    ->orWhereIn('id', $structureUserIds))
                ->orderBy('name')
                ->get(['id', 'name', 'is_active'])->map(fn ($u) => [
                    'id' => $u->id,
                    'name' => $u->name.($u->is_active === false ? ' (inactive)' : ''),
                ])->all();
            $this->structures = $payroll->structures()->map(fn ($s) => [
                'user_id' => $s->user_id, 'name' => $s->user?->name ?? '—',
                'basic' => $s->basic, 'allowances_total' => $s->allowances_total,
                'overtime_rate_per_hour' => $s->overtime_rate_per_hour,
                'deductions_total' => $s->deductions_total, 'mode' => $s->mode ?: 'config',
                'is_active' => (bool) $s->is_active,
                'effective_from' => $s->effective_from?->toDateString(),
            ])->all();
            $this->runs = $payroll->runs()->map(fn ($run) => [
                'id' => $run->id, 'month' => $run->month, 'status' => $run->status,
                'total' => \App\Support\Money::format($run->total_net),
                'payslips' => $run->payslips->map(fn ($p) => [
                    'id' => $p->id, 'name' => $p->user?->name ?? '—', 'status' => $p->status,
                    // V124: released run er held payslip eo adjust/
                    // unhold button dekhato, service reject korto.
                    'run_status' => $run->status,
                    'basic' => $p->basic, 'allowances' => $p->allowances,
                    'overtime' => $p->overtime_amount, 'bonus' => $p->bonus,
                    'deductions' => $p->deductions, 'advance' => $p->advance_adjusted,
                    'absent' => $p->absent_days, 'late' => $p->late_days,
                    'net' => \App\Support\Money::format($p->net),
                ])->all(),
            ])->all();
        }
        // V103: draft payslip hide (MyPayslip rule); manager run list e sob dekhe.
        $this->ownPayslips = $user ? $payroll->ownPayslips($user)
            ->filter(fn ($p) => $this->isManager || in_array($p->status, ['approved', 'released', 'held'], true))
            ->map(fn ($p) => [
            'month' => $p->run?->month ?? '—', 'status' => $p->status,
            'basic' => $p->basic, 'allowances' => $p->allowances,
            'overtime' => $p->overtime_amount, 'bonus' => $p->bonus,
            'deductions' => $p->deductions, 'advance' => $p->advance_adjusted,
            'net' => \App\Support\Money::format($p->net),
        ])->all() : [];
    }
}
