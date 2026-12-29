<?php

namespace App\Filament\Staff\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use App\Models\Payslip;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/**
 * My payslip (point 72): own payslips only, never another person's.
 * Shared staff page — BD can register it later without changes.
 */
class MyPayslip extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'My payslip';

    protected static ?string $title = 'My payslip';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'my-payslip';

    protected string $view = 'filament.staff.pages.my-payslip';

    public array $payslips = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->is_admin || $user->role !== null);
    }

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user || ! Schema::hasTable('payslips')) {
            return;
        }

        // Own rows only; draft numbers can still change, so hide drafts.
        $this->payslips = Payslip::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['approved', 'released', 'held'])
            ->with('run')->orderByDesc('id')->limit(24)->get()
            ->map(fn (Payslip $slip) => [
                'month' => $slip->run?->month,
                'status' => ucfirst((string) $slip->status),
                'basic' => self::money($slip->basic),
                'allowances' => self::money($slip->allowances),
                'overtime' => self::money($slip->overtime_amount),
                'bonus' => self::money($slip->bonus),
                'deductions' => self::money($slip->deductions),
                'advance' => self::money($slip->advance_adjusted),
                'net' => self::money($slip->net),
                'note' => $slip->note,
            ])->all();
    }

    protected static function money($value): string
    {
        // V103: float e boro amount er cent hariye jeto; minor-unit exact.
        return \App\Support\Money::display($value);
    }
}
