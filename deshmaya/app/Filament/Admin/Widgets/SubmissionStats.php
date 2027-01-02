<?php

namespace App\Filament\Admin\Widgets;

use App\Models\BlogSubmission;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

class SubmissionStats extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected function getStats(): array
    {
        // V158: BusinessOverview V146 er motoi — legacy
        // ' New ' casing count e porto na, future-dated
        // lead o "new" hoye agei count hoto. Null date
        // legacy row count e thakbe.
        $fresh = fn (Builder $query, string $status): int => $query
            ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status').' = ?', [$status])
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->count();

        return [
            Stat::make(
                'New contact messages',
                $fresh(ContactMessage::query(), ContactMessage::STATUS_NEW),
            )->description('Awaiting review')->color('warning'),
            Stat::make(
                'New quote requests',
                $fresh(QuoteRequest::query(), QuoteRequest::STATUS_NEW),
            )->description('Awaiting review')->color('primary'),
            Stat::make(
                'Pending blog stories',
                $fresh(BlogSubmission::query(), BlogSubmission::STATUS_PENDING),
            )->description('Awaiting editorial review')->color('warning'),
        ];
    }
}
