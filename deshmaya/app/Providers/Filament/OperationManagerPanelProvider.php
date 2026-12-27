<?php

namespace App\Providers\Filament;

class OperationManagerPanelProvider extends StaffPanelProvider
{
    protected function panelId(): string
    {
        return 'operation-manager';
    }

    protected function panelPath(): string
    {
        return 'operations';
    }

    protected function panelName(): string
    {
        return 'Operation Manager';
    }
}
