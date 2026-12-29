<?php

namespace App\Providers\Filament;

use App\Filament\Operations\Pages\Attendance;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Staff\Pages\MyPayslip;
use App\Filament\Staff\Pages\MyProfile;
use App\Filament\Staff\Pages\RoleOverview;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;

class SalesManagerPanelProvider extends StaffPanelProvider
{
    protected function panelId(): string
    {
        return 'sales-manager';
    }

    protected function panelPath(): string
    {
        return 'sales';
    }

    protected function panelName(): string
    {
        return 'Sales Manager';
    }
    protected function panelPages(): array
    {
        // Inbox / Daily update / Attendance are role-aware pages:
        // staff see only their own data, OM sees the team.
        return [RoleOverview::class, SalesQuotes::class, SalesTools::class, Inbox::class, DailyUpdates::class, Attendance::class, MyPayslip::class, MyProfile::class];
    }
}
