<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalaryAdvance;
use App\Models\Task;
use App\Models\User;
use App\Services\ExportImportService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** V153 OM: twin advance, variant release, export rows, empty correction, admin reactivate, self-review, import expiry, array currency. */
class V153OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        // Release/reactivate test secret-password dhore —
        // factory default 'password' na, hubhu tai bosao.
        static $passwordHash = null;
        $passwordHash ??= \Illuminate\Support\Facades\Hash::make('secret-password');
        $user = User::factory()->create([
            'name' => $name, 'password' => $passwordHash,
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v153_twin_draft_does_not_block_advance(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Twin V153');
        $worker = $this->staff(StaffRole::Social, 'Worker Twin V153');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 10000, 'allowances_total' => 0, 'mode' => 'fixed',
        ]);
        SalaryAdvance::create([
            'user_id' => $worker->id, 'amount' => 20000,
            'given_at' => now()->subMonths(2), 'status' => 'outstanding',
            'created_by' => $om->id,
        ]);
        $month = now('Asia/Dhaka')->subMonth()->format('Y-m');
        $variant = now('Asia/Dhaka')->subMonth()->format('Y/m');
        $twin = PayrollRun::create(['month' => $variant,
            'status' => 'draft', 'total_net' => 0]);
        Payslip::create(['payroll_run_id' => $twin->id,
            'user_id' => $worker->id, 'basic' => 10000,
            'advance_adjusted' => 10000, 'net' => 0, 'status' => 'draft']);

        $run = $payroll->generateRun($om, $month);
        $slip = $run->payslips->firstWhere('user_id', $worker->id);
        $this->assertSame('10000.00', (string) $slip->advance_adjusted);
        $this->assertSame('0.00', (string) $slip->net);
    }

    public function test_v153_variant_month_approved_run_releases(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Rel V153');
        $worker = $this->staff(StaffRole::Social, 'Worker Rel V153');
        $variant = now('Asia/Dhaka')->subMonth()->format('Y/m');
        $run = PayrollRun::create(['month' => $variant,
            'status' => 'approved', 'total_net' => 10000]);
        Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $worker->id, 'basic' => 10000,
            'net' => 10000, 'status' => 'approved']);

        $released = app(PayrollService::class)
            ->releaseRun($om, $run, 'secret-password');
        $this->assertSame('released', $released->fresh()->status);
    }

    public function test_v153_task_export_returns_rows(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Exp V153');
        Task::create(['title' => 'Pack mango V153',
            'assigned_to' => $om->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal']);
        [, $rows] = app(ExportImportService::class)->dataset($om, 'tasks');
        $this->assertNotEmpty($rows);
        $this->assertStringContainsString('Pack mango V153',
            json_encode($rows));
    }

    public function test_v153_empty_correction_creates_no_absent_row(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Att V153');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V153');
        $date = now('Asia/Dhaka')->subDay()->toDateString();
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date,
            'check_in_at' => '', 'check_out_at' => '', 'status' => '',
            'reason' => 'Only reason V153',
        ])->assertSessionHas('attendance_error');
        $this->assertSame(0, AttendanceSession::count());
    }

    public function test_v153_reactivating_admin_needs_password_and_reason(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Adm V153');
        $admin = User::factory()->create(['name' => 'Admin Back V153']);
        $admin->forceFill(['is_admin' => true, 'is_active' => false])->save();

        $this->actingAs($om)->post(route('employees.update', $admin), [
            'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertFalse((bool) $admin->fresh()->is_active);

        // V139: non-admin OM password+reason diyeo admin
        // active state bodlate parbe na — sudhu admin.
        $this->post(route('employees.update', $admin), [
            'is_active' => 1, 'reason' => 'Back after review V153',
            'password' => 'secret-password',
        ])->assertSessionHas('control_error');
        $this->assertFalse((bool) $admin->fresh()->is_active);

        // Admin actor: password+reason chara na, shoho hobe.
        $adminTwo = $this->staff(StaffRole::OperationManager, 'Admin Two V153');
        $adminTwo->forceFill(['is_admin' => true])->save();
        $this->actingAs($adminTwo)->post(route('employees.update', $admin), [
            'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertFalse((bool) $admin->fresh()->is_active);
        $this->post(route('employees.update', $admin), [
            'is_active' => 1, 'reason' => 'Back after review V153',
            'password' => 'secret-password',
        ])->assertSessionHas('control_status');
        $this->assertTrue((bool) $admin->fresh()->is_active);
    }

    public function test_v153_manager_cannot_self_approve_or_tick_in_review(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Self V153');
        $task = Task::create(['title' => 'Own task V153',
            'assigned_to' => $om->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $item = $task->checklist()->create(
            ['label' => 'Check V153', 'sort' => 0]);

        $this->actingAs($om)->post(route('tasks.transition', $task), [
            'status' => 'approved',
        ])->assertSessionHas('task_error');
        $this->assertSame('submitted', $task->fresh()->status);

        $this->post(route('checklist.toggle', $item->id), [
            'is_done' => 1,
        ]);
        $this->assertFalse((bool) $item->fresh()->is_done);
    }

    public function test_v153_import_expiry_not_refreshed_by_error(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Imp V153');
        $csv = "name,email,role,employee_code,designation,phone\n"
            ."New Person,new153@example.com,creative,DM-153,Creative,\n";
        $file = fn () => UploadedFile::fake()
            ->createWithContent('employees.csv', $csv);
        $issued = now()->subMinutes(14)->timestamp;

        // Demote obosthay confirm fail — token er issued-at
        // fresh hobe na, expiry barano jabe na.
        $om->forceFill(['role' => StaffRole::Social])->save();
        $this->actingAs($om->fresh())
            ->withSession(['import_dry_run.employees' => [
                'hash' => hash('sha256', $csv), 'at' => $issued]])
            ->post(route('imports.store', 'employees'), [
                'file' => $file(), 'confirm' => 1,
            ])->assertSessionHas('control_error')
            ->assertSessionHas('import_dry_run.employees', [
                'hash' => hash('sha256', $csv), 'at' => $issued]);
        $this->assertDatabaseMissing('users',
            ['email' => 'new153@example.com']);
    }

    public function test_v153_array_currency_is_validation_error(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Pay V153');
        $this->actingAs($om)->post(route('payments.store'), [
            'type' => 'expense', 'direction' => 'out',
            'party_name' => 'Shop V153', 'amount' => 10,
            'currency' => ['BDT'],
        ])->assertSessionHasErrors('currency');
        $this->assertDatabaseCount('payments', 0);
    }
}
