<?php
namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Services\PaymentService;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Payments (Step 8) Money group. Accounts prepares; OM releases. */
class Payments extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['money', 'payments'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|\UnitEnum|null $navigationGroup = 'Money';
    protected static ?string $navigationLabel = 'Payments';
    protected static ?string $title = 'Payments';
    protected static ?int $navigationSort = 1;
    protected static ?string $slug = 'payments';
    protected string $view = 'filament.operations.pages.payments';

    public bool $isManager = false;
    public bool $canPrepare = false;
    public bool $available = false;
    /** @var array<int, array<string, mixed>> */ public array $rows = [];
    /** @var array<string, mixed> */ public array $totals = [];
    public int $totalCount = 0;

    public function mount(PaymentService $payments): void
    {
        $user = Auth::user();
        $this->isManager = $payments->isManager($user);
        $this->canPrepare = $this->isManager || ($user && $user->staffRole()?->value === 'accounts');
        $this->available = $payments->available();
        // Totals only for manager/accounts; others see own rows only.
        $this->totals = $this->canPrepare ? $payments->totals() : [];
        // V109: 100 cap chupchap chilo — total alada count.
        $this->totalCount = $payments->countFor($user);
        $this->rows = $payments->listFor($user)->map(fn ($p) => [
            // V168: legacy ' IN ' row te Out dekhaito, total e
            // In count hoto — confirm ulta (to/from) bolto.
            'id' => $p->id, 'type' => \App\Support\TextGuard::statusKey((string) $p->type),
            'direction' => \App\Support\TextGuard::statusKey((string) $p->direction),
            'party' => $p->party_name, 'amount' => \App\Support\Money::format($p->amount, $p->currency),
            // V147: legacy ' Pending ' status e action-i asto na.
            'method' => \App\Support\TextGuard::statusKey((string) $p->method),
            'status' => \App\Support\TextGuard::statusKey((string) $p->status),
            // V116: reference/note approving OM dekhte peto na.
            'reference' => $p->reference, 'note' => $p->note,
            'due' => $p->due_at?->format('d M Y') ?? '—',
            'creator' => $p->creator?->name ?? '—',
        ])->all();
    }
}
