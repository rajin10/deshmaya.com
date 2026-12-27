<?php

namespace App\Providers\Filament;

use App\Filament\Staff\Pages\RoleOverview;

class BusinessDevelopmentPanelProvider extends StaffPanelProvider
{
    protected function panelId(): string
    {
        return 'business-development';
    }

    protected function panelPath(): string
    {
        return 'business-development';
    }

    protected function panelName(): string
    {
        return 'Business Development';
    }
    protected function panelPages(): array
    {
        return [RoleOverview::class];
    }
}
