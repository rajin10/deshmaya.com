<?php

namespace App\Providers\Filament;

use App\Filament\Operations\Pages\Announcements;
use App\Filament\Operations\Pages\Attendance;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Operations\Pages\QualityReview;
use App\Filament\Operations\Pages\SopAssets;
use App\Filament\Operations\Pages\TeamChannel;
use App\Filament\Staff\Pages\MyPayslip;
use App\Filament\Staff\Pages\MyProfile;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Filament\Staff\Pages\RoleOverview;

/**
 * Quality & Export Ops panel (Fahad, 30 Dec 2026): dedicated premium
 * dashboard like Operation Manager / Sales / BD, same shared core.
 * Login: /quality-export/login
 */
class QualityExportPanelProvider extends StaffPanelProvider
{
    protected function panelId(): string
    {
        return 'quality-export';
    }

    protected function panelPath(): string
    {
        return 'quality-export';
    }

    protected function panelName(): string
    {
        return 'Quality & Export Ops';
    }

    protected function panelPages(): array
    {
        // QualityReview/SopAssets/Announcements/TeamChannel are
        // non-manager safe: own stats/assets only, read announcements,
        // team participant chat. Manager data stays OM-only.
        return [RoleOverview::class, QualityExportOps::class, QualityReview::class, SopAssets::class, Inbox::class, TeamChannel::class, Announcements::class, DailyUpdates::class, Attendance::class, MyPayslip::class, MyProfile::class];
    }
}
