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

    public int $payslipsTotal = 0;

    public bool $showAllPayslips = false;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // V138: inactive staff purono session e payslip/profile
        // dekhte parto (BdMarket V123 er motoi guard).
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin || $user->role !== null);
    }

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user || ! Schema::hasTable('payslips')) {
            return;
        }

        // V122: 24 er beshi payslip hole purono gula
        // dekhar kono poth chilo na — show more dao.
        $this->showAllPayslips = \App\Support\QueryParam::string(
            request()->query('payslips')) === 'all';
        // V110: 24 cap silent chilo.
        $this->payslipsTotal = Payslip::query()
            ->where('user_id', $user->id)
            ->whereRaw("LOWER(TRIM(status)) IN ('approved','released','held')")->count();
        // Own rows only; draft numbers can still change, so hide drafts.
        // V112: id order e pore banano purono masher slip
        // notun masher upore asto. Month onujayi sajao.
        $this->payslips = Payslip::query()
            ->where('user_id', $user->id)
            ->whereRaw("LOWER(TRIM(status)) IN ('approved','released','held')")
            ->with('run')
            ->orderByDesc(\App\Models\PayrollRun::query()
                ->select('month')
                ->whereColumn('payroll_runs.id', 'payslips.payroll_run_id'))
            ->orderByDesc('id')->limit($this->showAllPayslips ? 120 : 24)->get()
            ->map(fn (Payslip $slip) => [
                // V114: raw "2026-12" na, "Dec 2026"; held/
                // approved paid mone hoto — clear label.
                // V122: legacy vul month (2026-13/garbage)
                // payslip page crash ba vul month dekhato.
                'month' => $slip->run?->month
                    ? (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $slip->run->month) === 1
                        ? \Carbon\Carbon::createFromFormat('!Y-m', $slip->run->month)
                            ->format('M Y')
                        // V124: legacy vul month e phone/email
                        // thakle heading e raw beriye jeto.
                        : \App\Support\ContactGuard::mask($slip->run->month))
                    : null,
                'status' => ucfirst((string) $slip->status),
                // V133: legacy 'Released'/'Held' casing e label/pill bhul hoto.
                'status_key' => strtolower(trim((string) $slip->status)),
                'paid_label' => match (strtolower(trim((string) $slip->status))) {
                    'released' => 'Released — paid.',
                    'held' => 'Held — not paid yet. Ask OM.',
                    default => 'Approved — payment pending.',
                },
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
