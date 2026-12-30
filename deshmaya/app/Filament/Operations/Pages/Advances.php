<?php
namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\User;
use App\Services\PayrollService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Advances (Step 8) Money group. OM all; others own only. */
class Advances extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['money', 'advances'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static string|\UnitEnum|null $navigationGroup = 'Money';
    protected static ?string $navigationLabel = 'Advances';
    protected static ?string $title = 'Advances';
    protected static ?int $navigationSort = 3;
    protected static ?string $slug = 'advances';
    protected string $view = 'filament.operations.pages.advances';

    public bool $isManager = false;
    public bool $available = false;
    public string $outstandingTotal = 'BDT 0.00';
    /** @var array<int, array<string, mixed>> */ public array $rows = [];
    /** @var array<int, array<string, mixed>> */ public array $staff = [];

    public function mount(PayrollService $payroll): void
    {
        $user = Auth::user();
        $this->isManager = $payroll->isManager($user);
        $this->available = $payroll->available();
        // Global total is manager-only; others see only their own rows.
        $this->outstandingTotal = $this->isManager
            ? \App\Support\Money::format($payroll->advanceOutstandingTotal()) : '';
        if ($this->isManager) {
            // V122: legacy is_active null staff o picker e (service sudhu false ke inactive dhore).
            $this->staff = User::whereNotNull('role')->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))->orderBy('name')
                ->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all();
        }
        $this->rows = $payroll->advancesFor($user)->map(fn ($a) => [
            'id' => $a->id,
            'can_act' => $this->isManager && in_array($a->status, ['outstanding', 'partially'], true),
            'name' => $a->user?->name ?? '—',
            'amount' => \App\Support\Money::format($a->amount),
            'adjusted' => \App\Support\Money::format($a->adjusted_amount),
            'outstanding' => \App\Support\Money::format($a->outstanding()),
            'status' => $a->status, 'reason' => $a->reason ?? '—',
            // given_at stored UTC; Dhaka date dekhate hobe, na hole
            // 1 tarikh sokaler advance ager month er sesh din dekhato.
            'given' => $a->given_at?->copy()->setTimezone('Asia/Dhaka')->format('d M Y') ?? '—',
        ])->all();
    }
}
