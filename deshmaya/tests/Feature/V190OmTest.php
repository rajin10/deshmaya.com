<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Advances;
use App\Filament\Operations\Pages\DashboardOptions;
use App\Filament\Operations\Pages\SalaryPayroll;
use App\Filament\Operations\Pages\SopAssets;
use App\Filament\Operations\Pages\WorkIntake;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ConversationService;
use App\Services\DailyUpdateService;
use App\Services\PayrollService;
use App\Services\QualityService;
use App\Services\TaskService;
use App\Support\QueryParam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V190 OM: legacy-role SQL scope, NBSP role/param, SOP separator role. */
class V190OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function legacyRole(User $user, string $role): User
    {
        DB::table('users')->where('id', $user->id)->update(['role' => $role]);

        return $user->fresh();
    }

    public function test_v190_nbsp_role_and_query_param(): void
    {
        $this->assertSame('operation_manager',
            User::normalizeRoleValue("operation\u{00A0}manager"));
        $this->assertSame('sales_manager',
            User::normalizeRoleValue("\u{00A0}Sales\u{00A0}Manager\u{200B}"));
        $om = $this->legacyRole(
            $this->staff(StaffRole::OperationManager, 'OM NBSP V190'),
            "operation\u{00A0}manager");
        $this->assertTrue($om->isOperationManager());
        $this->assertSame(2, QueryParam::int("\u{00A0}2\u{200B}", 1));
    }

    public function test_v190_self_approval_blocked_by_legacy_om(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Self V190');
        $this->legacyRole(
            $this->staff(StaffRole::OperationManager, 'OM Legacy V190'),
            ' Operation Manager ');
        $approvals = app(ApprovalService::class);
        $approval = $approvals->request($om, 'other', 'Own V190', ['x' => 1]);

        try {
            $approvals->decide($om, $approval, 'approved');
            $this->fail('Self-approval should fail with legacy OM present');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('own request', $e->getMessage());
        }
        $this->assertSame('pending', $approval->fresh()->status);
    }

    public function test_v190_legacy_staff_in_pickers_not_dashboard_options(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Picker V190');
        $legacySales = $this->legacyRole(
            $this->staff(StaffRole::SalesManager, 'Sales Legacy V190'),
            'sales-manager');
        $legacyOm = $this->legacyRole(
            $this->staff(StaffRole::OperationManager, 'OM Legacy2 V190'),
            ' Operation Manager ');
        $blank = $this->legacyRole(
            $this->staff(StaffRole::Social, 'Blank Role V190'), '');
        $invalid = $this->legacyRole(
            $this->staff(StaffRole::Creative, 'Invalid Role V190'), 'legacy_x');

        $this->actingAs($om);
        request()->query->replace([]);
        $salary = new SalaryPayroll;
        $salary->mount(app(PayrollService::class));
        $this->assertContains($legacySales->id, array_column($salary->staff, 'id'));

        $advances = new Advances;
        $advances->mount(app(PayrollService::class));
        $this->assertContains($legacySales->id, array_column($advances->staff, 'id'));

        $intake = new WorkIntake;
        $intake->mount(app(TaskService::class));
        $this->assertContains($legacySales->id, array_column($intake->people, 'id'));
        $this->assertSame(count($intake->people), $intake->peopleTotal);

        $options = new DashboardOptions;
        $options->mount();
        $ids = array_column($options->users, 'id');
        $this->assertContains($legacySales->id, $ids);
        $this->assertNotContains($legacyOm->id, $ids);
        $this->assertNotContains($blank->id, $ids);
        $this->assertNotContains($invalid->id, $ids);
        $this->assertSame(1, $options->usersTotal);
    }

    public function test_v190_legacy_staff_in_service_scopes(): void
    {
        $this->staff(StaffRole::OperationManager, 'OM Scope V190');
        $legacy = $this->legacyRole(
            $this->staff(StaffRole::TeamMember, 'Team Legacy V190'),
            'team member');

        $this->assertContains($legacy->id,
            app(ConversationService::class)->staffUsers()->pluck('id')->all());
        $this->assertContains($legacy->id,
            app(DailyUpdateService::class)->staffUsers()->pluck('id')->all());
        $this->assertSame(2, app(DailyUpdateService::class)->staffCount());
        $this->assertSame(2, app(QualityService::class)->teamStatsTotal());
    }

    public function test_v190_sop_separator_role_canonical(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Sop V190');
        TaskTemplate::create([
            'name' => 'BD Template V190', 'is_active' => true,
            'role' => 'Business Development',
            'checklist' => ['Step one'], 'assets' => [],
        ]);

        $this->actingAs($om);
        request()->query->replace([]);
        $page = new SopAssets;
        $page->mount();
        $row = collect($page->templates)->firstWhere('name', 'BD Template V190');
        $this->assertNotNull($row);
        $this->assertSame('business_development', $row['role']);
        $this->assertSame('Business Development', $row['role_label']);
    }
}
