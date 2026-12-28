<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_identity_fields_and_role_helpers(): void
    {
        $user = User::factory()->create([
            'name' => 'Test Person',
            'role' => StaffRole::ContentLead,
            'employee_code' => 'DM-004',
            'is_active' => true,
        ]);

        $this->assertFalse($user->isOperationManager());
        $this->assertSame('Content & Brand Lead', $user->designationLabel());
        $this->assertSame('TP', $user->initials());

        $user->forceFill(['designation' => 'Senior Content Lead'])->save();
        $this->assertSame('Senior Content Lead', $user->fresh()->designationLabel());
    }

    public function test_dashboard_option_prefers_user_override_then_role_default(): void
    {
        $sales = User::factory()->create(['role' => StaffRole::SalesManager]);

        // Role default from config/dashboard.php
        $this->assertSame(['overview'], $sales->dashboardOption('sidebar.command'));
        $this->assertTrue($sales->sidebarItemVisible('business', 'business_overview'));
        $this->assertFalse($sales->sidebarItemVisible('money', 'payments'));
        $this->assertFalse($sales->sidebarItemVisible('system', 'audit_log'));

        // Per-user override set by Operation Manager wins.
        $sales->forceFill(['dashboard_options' => ['sidebar' => ['money' => ['payments', 'salary_payroll']]]])->save();

        $this->assertTrue($sales->fresh()->sidebarItemVisible('money', 'payments'));
    }

    public function test_operation_manager_sees_every_sidebar_item_by_default(): void
    {
        $om = User::factory()->create(['role' => StaffRole::OperationManager]);

        foreach (config('dashboard.sidebar') as $group => $definition) {
            foreach (array_keys($definition['items']) as $item) {
                $this->assertTrue($om->sidebarItemVisible($group, $item), "{$group}.{$item}");
            }
        }
    }

    public function test_audit_helper_records_actor_subject_and_reason(): void
    {
        $om = User::factory()->create(['role' => StaffRole::OperationManager]);
        $staff = User::factory()->create(['role' => StaffRole::Social]);

        $log = Audit::log(
            'user.deactivated',
            $staff,
            before: ['is_active' => true],
            after: ['is_active' => false],
            reason: 'Left the team',
            actor: $om,
        );

        $this->assertInstanceOf(AuditLog::class, $log);
        $this->assertSame($om->id, $log->actor_id);
        $this->assertSame(User::class, $log->subject_type);
        $this->assertSame($staff->id, $log->subject_id);
        $this->assertSame(['is_active' => false], $log->after);
        $this->assertSame('Left the team', $log->reason);
        $this->assertNull($log->updated_at);
    }

    public function test_identity_branding_defaults_exist_in_settings_config(): void
    {
        $identity = config('site-settings.groups.identity.values');

        $this->assertSame('photo', $identity['om_media_type']);
        $this->assertSame('#145a32', $identity['om_ring_color']);
        $this->assertSame(5, config('dashboard.heartbeat_minutes'));
    }
}
