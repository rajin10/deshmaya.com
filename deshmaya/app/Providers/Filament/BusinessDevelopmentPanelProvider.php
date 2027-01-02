<?php

namespace App\Providers\Filament;

use App\Filament\Operations\Pages\Attendance;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\MyPayslip;
use App\Filament\Staff\Pages\MyProfile;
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
        // Inbox / Daily update / Attendance are role-aware pages:
        // staff see only their own data, OM sees the team.
        $pages = [RoleOverview::class, BdMarket::class, Inbox::class, DailyUpdates::class, Attendance::class, MyPayslip::class, MyProfile::class];
        // Shared tool pages (calendar / scorecard / photo / voice / offline)
        // register here automatically if another dashboard adds the class.
        // Until then BdMarket links to the existing pages and says so.
        foreach ([
            'App\\Filament\\Operations\\Pages\\Calendar',
            'App\\Filament\\Operations\\Pages\\Scorecard',
            'App\\Filament\\Operations\\Pages\\PhotoProof',
            'App\\Filament\\Operations\\Pages\\VoiceNotes',
            'App\\Filament\\Operations\\Pages\\OfflineDrafts',
            'App\\Filament\\Staff\\Pages\\Calendar',
            'App\\Filament\\Staff\\Pages\\Scorecard',
        ] as $sharedPage) {
            if (class_exists($sharedPage)) {
                $pages[] = $sharedPage;
            }
        }

        return $pages;
    }
}
