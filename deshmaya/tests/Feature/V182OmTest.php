<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\SalaryPayroll;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V182 OM: delete reason restore, deleted structure name, mode label. */
class V182OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v182_employee_delete_reason_restore_gated(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/employees.blade.php'));
        $this->assertStringContainsString(
            'name="_form" value="employee-delete-{{ $row[\'id\'] }}"', $blade);
        $this->assertStringContainsString(
            "old('_form') === 'employee-delete-'.\$row['id'] ? old('reason') : ''",
            $blade);
    }

    public function test_v182_deleted_employee_structure_name_shows(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM V182');
        $worker = $this->staff(StaffRole::SalesManager, 'Gone Worker V182');
        SalaryStructure::create([
            'user_id' => $worker->id, 'basic' => 20000,
            'allowances_total' => 0, 'deductions_total' => 0,
            'overtime_rate_per_hour' => 0, 'mode' => 'fixed',
            'is_active' => true,
            'effective_from' => now('Asia/Dhaka')->toDateString(),
        ]);
        $worker->delete();

        $this->actingAs($om);
        $page = new SalaryPayroll;
        $page->mount(app(PayrollService::class));
        $names = array_column($page->structures, 'name');
        $this->assertContains('Gone Worker V182 (deleted)', $names);
    }

    public function test_v182_salary_mode_labels(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Mode V182');
        foreach ([['Null Mode V182', null], ['Fixed Mode V182', 'fixed'],
            ['Att Mode V182', 'attendance'],
            ['Legacy Mode V182', ' Weekly ']] as [$name, $mode]) {
            $worker = $this->staff(StaffRole::SalesManager, $name);
            $structure = SalaryStructure::create([
                'user_id' => $worker->id, 'basic' => 10000,
                'allowances_total' => 0, 'deductions_total' => 0,
                'overtime_rate_per_hour' => 0, 'mode' => 'fixed',
                'is_active' => true,
                'effective_from' => now('Asia/Dhaka')->toDateString(),
            ]);
            $structure->forceFill(['mode' => $mode])->save();
        }

        $this->actingAs($om);
        $page = new SalaryPayroll;
        $page->mount(app(PayrollService::class));
        $modes = array_column($page->structures, 'mode', 'name');
        $this->assertSame('Fixed (default)', $modes['Null Mode V182']);
        $this->assertSame('Fixed', $modes['Fixed Mode V182']);
        $this->assertSame('Attendance deduction', $modes['Att Mode V182']);
        $this->assertSame('Weekly', $modes['Legacy Mode V182']);
    }
}
