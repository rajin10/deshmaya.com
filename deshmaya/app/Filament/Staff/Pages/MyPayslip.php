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
            && ($user->is_admin || $user->staffRole() !== null);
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
        // Own rows only; draft numbers can still change, so hide drafts.
        // V157: twin run (2026-11 + 2026/11) e ek-i month er
        // payslip duibar asto, total o 2 — Salary page/export
        // V155 dedupe korleo ei page bypass korto. Month proti
        // ekta: released > approved > held, tarpor notun id.
        $allSlips = Payslip::query()
            ->where('user_id', $user->id)
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('approved','released','held')")
            ->with('run')
            ->orderByDesc('id')->get();
        $monthKey = function (?string $month): ?string {
            // V216: Bengali/fullwidth/tab month local regex e
            // porto na — twin payslip duibar asto. Age shared
            // monthKey fold, tarpor ulta format.
            $folded = \App\Support\TextGuard::monthKey($month);
            if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $folded)) {
                return $folded;
            }
            $value = trim((string) $month);
            if (preg_match('/^(\d{4})[-\/.](\d{1,2})$/', $value, $m)
                && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
                return $m[1].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT);
            }
            if (preg_match('/^(\d{1,2})[-\/.](\d{4})$/', $value, $m)
                && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
                return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
            }

            return null;
        };
        $slipRank = ['released' => 3, 'approved' => 2, 'held' => 1];
        $chosen = [];
        foreach ($allSlips as $slip) {
            $key = $monthKey($slip->run?->month);
            if ($key === null) {
                $chosen['row-'.$slip->id] = $slip;
                continue;
            }
            $rank = $slipRank[\App\Support\TextGuard::statusKey((string) $slip->status)] ?? 0;
            $current = $chosen[$key] ?? null;
            $currentRank = $current
                ? ($slipRank[\App\Support\TextGuard::statusKey((string) $current->status)] ?? 0) : -1;
            if (! $current || $rank > $currentRank) {
                $chosen[$key] = $slip;
            }
        }
        $deduped = collect(array_values($chosen))
            ->sortByDesc(fn (Payslip $slip) => [
                $monthKey($slip->run?->month) ?? '',
                $slip->id,
            ])->values();
        // V110: 24 cap silent chilo.
        $this->payslipsTotal = $deduped->count();
        $this->payslips = $deduped
            ->take($this->showAllPayslips ? 120 : 24)
            ->map(fn (Payslip $slip) => [
                // V114: raw "2026-12" na, "Dec 2026"; held/
                // approved paid mone hoto — clear label.
                // V122: legacy vul month (2026-13/garbage)
                // payslip page crash ba vul month dekhato.
                'month' => $slip->run?->month
                    ? ($monthKey($slip->run->month) !== null
                        // Day 01 pin: 'Y-m' alone fills in today,
                        // so on the 31st Nov overflowed into Dec.
                        ? \Carbon\Carbon::createFromFormat('Y-m-d', $monthKey($slip->run->month).'-01')
                            ->format('M Y')
                        // V124: legacy vul month e phone/email
                        // thakle heading e raw beriye jeto.
                        : \App\Support\ContactGuard::mask($slip->run->month))
                    : null,
                'status' => ucfirst((string) $slip->status),
                // V133: legacy 'Released'/'Held' casing e label/pill bhul hoto.
                'status_key' => \App\Support\TextGuard::statusKey((string) $slip->status),
                'paid_label' => match (\App\Support\TextGuard::statusKey((string) $slip->status)) {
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
