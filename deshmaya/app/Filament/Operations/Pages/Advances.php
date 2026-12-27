<?php
namespace App\Filament\Operations\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\User;
use App\Services\PayrollService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Advances (Step 8) Money group. OM all; others own only. */
class Advances extends Page
{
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
        $this->outstandingTotal = \App\Support\Money::format($payroll->advanceOutstandingTotal());
        if ($this->isManager) {
            $this->staff = User::whereNotNull('role')->orderBy('name')
                ->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all();
        }
        $this->rows = $payroll->advancesFor($user)->map(fn ($a) => [
            'name' => $a->user?->name ?? '—',
            'amount' => \App\Support\Money::format($a->amount),
            'adjusted' => \App\Support\Money::format($a->adjusted_amount),
            'outstanding' => \App\Support\Money::format($a->outstanding()),
            'status' => $a->status, 'reason' => $a->reason ?? '—',
            'given' => $a->given_at?->format('d M Y') ?? '—',
        ])->all();
    }
}
