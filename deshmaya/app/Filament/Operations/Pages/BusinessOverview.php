<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\WorkIntakeItem;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Business overview (Step 9): quotes/contact/products/website at a glance. */
class BusinessOverview extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['business', 'business_overview'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|\UnitEnum|null $navigationGroup = 'Business';
    protected static ?string $navigationLabel = 'Business Overview';
    protected static ?string $title = 'Business Overview';
    protected static ?int $navigationSort = 1;
    protected static ?string $slug = 'business';
    protected string $view = 'filament.operations.pages.business-overview';

    public array $cards = [];
    public array $gaps = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public function mount(): void
    {
        // One aggregate query per table (was 11 count queries).
        // A failed check shows "—", never a fake 0.
        $stats = function (string $model, array $cases): ?array {
            try {
                $selects = ['COUNT(*) as total'];
                $bindings = [];
                foreach ($cases as $alias => [$column, $operator, $value]) {
                    if ($operator === 'in') {
                        $marks = implode(',', array_fill(0, count($value), '?'));
                        // V146: legacy ' New ' casing card e
                        // count hoto na, intake sync e hoto.
                        $extra = $alias === 'open'
                            ? " AND (created_at IS NULL OR created_at <= ?)" : '';
                        $selects[] = "SUM(CASE WHEN ".\App\Support\TextGuard::sqlStatusKey($column)." IN ({$marks}){$extra} THEN 1 ELSE 0 END) as {$alias}";
                        $bindings = array_merge($bindings, $value);
                        if ($extra !== '') {
                            $bindings[] = now();
                        }
                    } elseif ($operator === 'null') {
                        $selects[] = "SUM(CASE WHEN {$column} IS NULL THEN 1 ELSE 0 END) as {$alias}";
                    } elseif ($operator === 'blank') {
                        // V124: faka/space-only string o missing.
                        // V146: gap sudhu active product e.
                        $selects[] = "SUM(CASE WHEN ({$column} IS NULL OR TRIM({$column}) = '') AND is_active = 1 THEN 1 ELSE 0 END) as {$alias}";
                    } elseif ($operator === 'empty_json') {
                        // V124: [] / {} save holeo field faka, gap
                        // count e asto na. V146: active only.
                        $selects[] = "SUM(CASE WHEN ({$column} IS NULL OR TRIM(CAST({$column} AS CHAR)) IN ('', '[]', '{}', 'null')) AND is_active = 1 THEN 1 ELSE 0 END) as {$alias}";
                    } else {
                        // V146: status casing normalize; fresh
                        // count e future-dated row bad (sync o
                        // ekhon ney na); product gap sudhu
                        // active product e (inactive website e nai).
                        $expr = $column === 'status'
                            ? \App\Support\TextGuard::sqlStatusKey($column) : $column;
                        $extra = '';
                        if (in_array($alias, ['fresh', 'open'], true)) {
                            $extra = " AND (created_at IS NULL OR created_at <= ?)";
                        }
                        $selects[] = "SUM(CASE WHEN {$expr} {$operator} ?{$extra} THEN 1 ELSE 0 END) as {$alias}";
                        $bindings[] = $value;
                        if ($extra !== '') {
                            $bindings[] = now();
                        }
                    }
                }
                $row = $model::query()->selectRaw(implode(', ', $selects), $bindings)->first();

                return collect($row?->getAttributes() ?? [])
                    ->map(fn ($value) => (int) $value)->all();
            } catch (\Throwable $e) {
                report($e);

                return null;
            }
        };

        $quotes = $stats(QuoteRequest::class, ['fresh' => ['status', '=', QuoteRequest::STATUS_NEW]]);
        $contacts = $stats(ContactMessage::class, ['fresh' => ['status', '=', ContactMessage::STATUS_NEW]]);
        $intake = $stats(WorkIntakeItem::class, ['open' => ['status', 'in', ['new', 'organised']]]);
        $products = $stats(Product::class, [
            'active' => ['is_active', '=', true],
            'no_sku' => ['sku', 'blank', null],
            'no_packaging' => ['packaging_options', 'empty_json', null],
            'no_season' => ['season_months', 'empty_json', null],
            'no_guide' => ['supplier_guide_title', 'blank', null],
        ]);

        $note = fn (?array $row, string $key, string $suffix): string => $row === null
            ? 'Check failed — try again'
            : $row[$key].' '.$suffix;

        $this->cards = [
            ['label' => 'Quote requests', 'value' => $quotes['total'] ?? null,
             'note' => $note($quotes, 'fresh', 'new — organise in Work Intake')],
            ['label' => 'Contact messages', 'value' => $contacts['total'] ?? null,
             'note' => $note($contacts, 'fresh', 'new')],
            ['label' => 'Open intake items', 'value' => $intake['open'] ?? null,
             'note' => $intake === null ? 'Check failed — try again' : 'Waiting to be assigned with assets'],
            ['label' => 'Products', 'value' => $products['total'] ?? null,
             'note' => $note($products, 'active', 'active on website')],
        ];
        // Completeness gaps: buyer-facing fields still empty.
        $this->gaps = [
            ['label' => 'Missing SKU', 'value' => $products['no_sku'] ?? null],
            ['label' => 'Missing packaging options', 'value' => $products['no_packaging'] ?? null],
            ['label' => 'Missing season months', 'value' => $products['no_season'] ?? null],
            ['label' => 'Missing supplier guide', 'value' => $products['no_guide'] ?? null],
        ];
    }
}
