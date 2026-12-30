<?php

namespace App\Providers\Filament;

use App\Filament\Operations\Pages\Announcements;
use App\Filament\Operations\Pages\Attendance;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Operations\Pages\TeamChannel;
use App\Filament\Staff\Pages\MyPayslip;
use App\Filament\Staff\Pages\MyProfile;
use App\Filament\Staff\Pages\TeamDashboard;

/** Team Member panel from Fahad's Team_dashboard design (31 Dec 2026). */
class TeamPanelProvider extends StaffPanelProvider
{
    protected function panelId(): string
    {
        return 'team';
    }

    protected function panelPath(): string
    {
        return 'team';
    }

    protected function panelName(): string
    {
        return 'Team';
    }

    protected function panelPages(): array
    {
        return [TeamDashboard::class, DailyUpdates::class, Inbox::class, TeamChannel::class, Announcements::class, Attendance::class, MyPayslip::class, MyProfile::class];
    }
}
