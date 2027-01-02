<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\ActionCentre;
use App\Filament\Operations\Pages\Approvals;
use App\Filament\Operations\Pages\Reports;
use App\Filament\Operations\Pages\SalaryPayroll;
use App\Models\ApprovalRequest;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ActionCentreService;
use App\Services\ApprovalService;
use App\Services\PayrollService;
use App\Services\ReportService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V188 OM: own cap totals, intake source, mode, designation, aria, params. */
class V188OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v188_approvals_own_cap_total_and_notice(): void
    {
        $worker = $this->staff(StaffRole::SalesManager, 'Worker V188');
        for ($i = 1; $i <= 51; $i++) {
            ApprovalRequest::create([
                'type' => 'other', 'title' => 'Request V188 '.$i,
                'requester_id' => $worker->id, 'status' => 'approved',
            ]);
        }

        $this->actingAs($worker);
        $page = new Approvals;
        $page->mount(app(ApprovalService::class));
        $this->assertSame(51, $page->ownTotal);
        $this->assertCount(50, $page->own);
        $this->assertSame(0, $page->ownLeaveTotal);
        $this->assertSame(0, $page->ownOvertimeTotal);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/approvals.blade.php'));
        $this->assertStringContainsString(
            'of {{ $ownTotal }} requests', $blade);
    }

    public function test_v188_intake_source_legacy_group_merge(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Intake V188');
        WorkIntakeItem::create([
            'source' => 'website_quote', 'title' => 'Intake A V188',
            'status' => 'new', 'priority' => 'normal',
            'created_by' => $om->id,
        ]);
        $legacy = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'Intake B V188',
            'status' => 'new', 'priority' => 'normal',
            'created_by' => $om->id,
        ]);
        DB::table('work_intake_items')->where('id', $legacy->id)
            ->update(['source' => ' Website_Quote ']);

        $groups = app(TaskService::class)->intakeBySource();
        $this->assertCount(1, $groups);
        $this->assertSame('website_quote', $groups[0]['source']);
        $this->assertSame('Website Quote', $groups[0]['label']);
        $this->assertSame(2, $groups[0]['count']);
    }

    public function test_v188_salary_mode_legacy_preselect(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Salary V188');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Salary V188');
        SalaryStructure::create([
            'user_id' => $worker->id, 'basic' => 10000,
            'allowances_total' => 0, 'deductions_total' => 0,
            'overtime_rate_per_hour' => 0, 'mode' => 'attendance',
            'is_active' => true,
            'effective_from' => now('Asia/Dhaka')->toDateString(),
        ]);
        DB::table('salary_structures')->where('user_id', $worker->id)
            ->update(['mode' => ' Attendance ']);

        $this->actingAs($om);
        $page = new SalaryPayroll;
        $page->mount(app(PayrollService::class));
        $row = collect($page->staff)->firstWhere('id', $worker->id);
        $this->assertSame('attendance', $row['mode']);
    }

    public function test_v188_designation_whitespace_fallback(): void
    {
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Desig V188');
        DB::table('users')->where('id', $worker->id)
            ->update(['designation' => "  \u{00A0} "]);

        $this->assertSame(StaffRole::SalesManager->label(),
            $worker->fresh()->designationLabel());
    }

    public function test_v188_export_import_aria_labels(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/export-import.blade.php'));
        $this->assertStringContainsString(
            'aria-label="Download {{ $type[\'label\'] }} CSV"', $blade);
        $this->assertStringContainsString(
            'aria-label="Dry run {{ $type[\'label\'] }} import"', $blade);
        $this->assertStringNotContainsString('aria-label="From"', $blade);
    }

    public function test_v188_om_query_param_casing(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Param V188');
        $this->actingAs($om);

        request()->query->replace(['type' => ' Approval ']);
        $page = new ActionCentre;
        $page->mount(app(ActionCentreService::class));
        $this->assertSame('approval', $page->typeFilter);

        request()->query->replace(['period' => 'DAILY']);
        $reports = new Reports;
        $reports->mount(app(ReportService::class));
        $this->assertSame('daily', $reports->period);
    }
}
