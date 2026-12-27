<?php

namespace App\Providers\Filament;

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
}
