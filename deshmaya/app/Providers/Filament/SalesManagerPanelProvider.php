<?php

namespace App\Providers\Filament;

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
}
