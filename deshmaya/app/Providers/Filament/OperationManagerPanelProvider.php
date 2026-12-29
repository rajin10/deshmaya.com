<?php

namespace App\Providers\Filament;

use App\Filament\Operations\Pages\ActionCentre;
use App\Filament\Operations\Pages\ExportImport;
use App\Filament\Operations\Pages\Reports;
use App\Filament\Operations\Pages\SystemHealth;
use App\Filament\Operations\Pages\BusinessOverview;
use App\Filament\Operations\Pages\SopAssets;
use App\Filament\Operations\Pages\AuditLogs;
use App\Filament\Operations\Pages\DashboardOptions;
use App\Filament\Operations\Pages\RolesControl;
use App\Filament\Operations\Pages\Employees;
use App\Filament\Operations\Pages\Advances;
use App\Filament\Operations\Pages\Payments;
use App\Filament\Operations\Pages\SalaryPayroll;
use App\Filament\Operations\Pages\Announcements;
use App\Filament\Operations\Pages\Approvals;
use App\Filament\Operations\Pages\Attendance;
use App\Filament\Operations\Pages\Broadcast;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Operations\Pages\TeamChannel;
use App\Filament\Operations\Pages\IdentityBranding;
use App\Filament\Operations\Pages\MyTasks;
use App\Filament\Operations\Pages\Overview;
use App\Filament\Operations\Pages\QualityReview;
use App\Filament\Operations\Pages\TaskBoard;
use App\Filament\Operations\Pages\WorkIntake;
use App\Filament\Staff\Pages\MyProfile;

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

    /**
     * OM first view replaces the default Filament dashboard (Step 2);
     * Identity Branding lives under the System sidebar group.
     */
    protected function panelPages(): array
    {
        return [
            Overview::class,
            ActionCentre::class,
            WorkIntake::class,
            Approvals::class,
            MyTasks::class,
            TaskBoard::class,
            DailyUpdates::class,
            QualityReview::class,
            Attendance::class,
            Payments::class,
            SalaryPayroll::class,
            Advances::class,
            Inbox::class,
            TeamChannel::class,
            Broadcast::class,
            Announcements::class,
            Employees::class,
            RolesControl::class,
            DashboardOptions::class,
            AuditLogs::class,
            SopAssets::class,
            BusinessOverview::class,
            SystemHealth::class,
            Reports::class,
            ExportImport::class,
            IdentityBranding::class,
            MyProfile::class,
        ];
    }
}
