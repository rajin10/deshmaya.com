<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\BusinessDevelopmentPanelProvider;
use App\Providers\Filament\OperationManagerPanelProvider;
use App\Providers\Filament\QualityExportPanelProvider;
use App\Providers\Filament\SalesManagerPanelProvider;
use App\Providers\Filament\TeamPanelProvider;
use App\Providers\SiteServiceProvider;

return [
    AppServiceProvider::class,
    AdminPanelProvider::class,
    OperationManagerPanelProvider::class,
    SalesManagerPanelProvider::class,
    BusinessDevelopmentPanelProvider::class,
    QualityExportPanelProvider::class,
    TeamPanelProvider::class,
    SiteServiceProvider::class,
];
