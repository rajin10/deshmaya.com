<?php

namespace App\Providers\Filament;

use App\Filament\Staff\Pages\RoleOverview;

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
        return [RoleOverview::class];
    }
}
