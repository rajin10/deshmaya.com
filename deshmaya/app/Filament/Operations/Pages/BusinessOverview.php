<?php

namespace App\Filament\Operations\Pages;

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
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBriefcase;

    protected static string|\UnitEnum|null $navigationGroup = 'Business';
    protected static ?string $navigationLabel = 'Business Overview';
    protected static ?string $title = 'Business Overview';
    protected static ?int $navigationSort = 1;
    protected static ?string $slug = 'business';
    protected string $view = 'filament.operations.pages.business-overview';

    public array $cards = [];
    public array $gaps = [];

    public function mount(): void
    {
        $count = function (string $model, ?callable $scope = null): int {
            try {
                $q = $model::query();
                if ($scope) $scope($q);
                return (int) $q->count();
            } catch (\Throwable $e) { report($e); return 0; }
        };
        $this->cards = [
            ['label' => 'Quote requests', 'value' => $count(QuoteRequest::class),
             'note' => $count(QuoteRequest::class, fn ($q) => $q->where('status', QuoteRequest::STATUS_NEW)).' new — organise in Work Intake'],
            ['label' => 'Contact messages', 'value' => $count(ContactMessage::class),
             'note' => $count(ContactMessage::class, fn ($q) => $q->where('status', ContactMessage::STATUS_NEW)).' new'],
            ['label' => 'Open intake items', 'value' => $count(WorkIntakeItem::class,
                fn ($q) => $q->whereIn('status', ['new', 'organised'])), 'note' => 'Waiting to be assigned with assets'],
            ['label' => 'Products', 'value' => $count(Product::class),
             'note' => $count(Product::class, fn ($q) => $q->where('is_active', true)).' active on website'],
        ];
        // Completeness gaps: buyer-facing fields still empty.
        $this->gaps = [
            ['label' => 'Missing SKU', 'value' => $count(Product::class, fn ($q) => $q->whereNull('sku'))],
            ['label' => 'Missing packaging options', 'value' => $count(Product::class, fn ($q) => $q->whereNull('packaging_options'))],
            ['label' => 'Missing season months', 'value' => $count(Product::class, fn ($q) => $q->whereNull('season_months'))],
            ['label' => 'Missing supplier guide', 'value' => $count(Product::class, fn ($q) => $q->whereNull('supplier_guide_title'))],
        ];
    }
}
