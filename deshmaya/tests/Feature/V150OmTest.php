<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Advances;
use App\Filament\Operations\Pages\SalaryPayroll;
use App\Filament\Operations\Pages\SopAssets;
use App\Models\AttendanceSession;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\SalaryStructure;
use App\Models\Task;
use App\Models\TaskAsset;
use App\Models\TaskChecklist;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ExportImportService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V150 OM: triple split, legacy idem, profile/SOP split, attendance, OT floor, payslip CSV, pickers, future checklist. */
class V150OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create([
            'name' => $name, 'password' => $passwordHash,
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v150_triple_split_task_reassign_guard(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Triple V150');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Triple V150');
        $salesTwo = $this->staff(StaffRole::SalesManager, 'Sales Two Triple V150');
        $content = $this->staff(StaffRole::ContentLead, 'Content Triple V150');
        $tasks = app(TaskService::class);

        // Tin field e bhag kora email: john + @gmail. + com.
        $task = Task::create([
            'title' => 'john', 'brief' => 'Mango export',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);
        TaskAsset::create(['task_id' => $task->id, 'type' => 'brief',
            'title' => 'com']);
        TaskChecklist::create(['task_id' => $task->id,
            'label' => '@gmail.', 'sort' => 0]);

        $this->assertTrue($tasks->taskHasBuyerContact($task->fresh()));
        $this->assertTrue($tasks->hasOpenContactTask($sales->fresh()));

        try {
            $tasks->reassign($om, $task->fresh(),
                ['assigned_to' => $content->id]);
            $this->fail('Triple-split contact task Content e gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('buyer contact',
                $e->getMessage());
        }
        $this->assertSame($sales->id, $task->fresh()->assigned_to);

        // Sales er kache reassign cholbe.
        $tasks->reassign($om, $task->fresh(),
            ['assigned_to' => $salesTwo->id]);
        $this->assertSame($salesTwo->id, $task->fresh()->assigned_to);
    }

    public function test_v150_legacy_money_idem_replay_dedupes(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Idem V150');
        $worker = $this->staff(StaffRole::Social, 'Worker Idem V150');
        $payments = app(PaymentService::class);
        $data = ['type' => 'expense', 'direction' => 'out',
            'party_name' => 'Vendor V150', 'amount' => 1000,
            'method' => 'bank', 'currency' => 'BDT',
            'idem_key' => 'v150-payment-token'];
        $payment = $payments->create($om, $data);
        // Canonical replay ek-i row ferot.
        $this->assertSame($payment->id, $payments->create($om, $data)->id);

        // Legacy stored casing/space holeo hubohu replay dedupe.
        DB::table('payments')->where('id', $payment->id)->update([
            'type' => ' Expense ', 'direction' => ' OUT ',
            'party_name' => ' Vendor V150 ', 'method' => ' Bank ',
            'currency' => ' bdt ',
        ]);
        $this->assertSame($payment->id, $payments->create($om, $data)->id);
        $this->assertDatabaseCount('payments', 1);

        // Amount bodlale tokhono different payment error.
        try {
            $payments->create($om, array_merge($data, ['amount' => 2000]));
            $this->fail('Different amount replay success holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('different payment',
                $e->getMessage());
        }

        // Payslip adjustment: legacy ' Bonus ' type, service +
        // controller duita pre-check ei dedupe hobe.
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'draft', 'total_net' => 30000,
        ]);
        $payslip = $run->payslips()->create([
            'user_id' => $worker->id, 'basic' => 30000,
            'net' => 30000, 'status' => 'draft',
        ]);
        $payroll = app(PayrollService::class);
        $payroll->adjustPayslip($om, $payslip->fresh(), 'bonus', 500,
            'Bonus V150', 'v150-adjust-token');
        $this->assertSame('30500.00', (string) $payslip->fresh()->net);
        DB::table('salary_adjustments')
            ->update(['type' => ' Bonus ']);

        $payroll->adjustPayslip($om, $payslip->fresh(), 'bonus', 500,
            'Bonus V150', 'v150-adjust-token');
        $this->assertSame('30500.00', (string) $payslip->fresh()->net);
        $this->assertDatabaseCount('salary_adjustments', 1);

        $this->actingAs($om)->postJson(
            route('payslips.adjust', $payslip), [
                'type' => 'bonus', 'amount' => 500,
                'reason' => 'Bonus V150', '_idem' => 'v150-adjust-token',
            ])->assertOk()->assertJson(['duplicate' => true]);
        $this->assertSame('30500.00', (string) $payslip->fresh()->net);
        $this->assertDatabaseCount('salary_adjustments', 1);
    }

    public function test_v150_profile_rename_split_contact_rejected(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Profile V150');
        $worker->forceFill(['designation' => '345678',
            'employee_code' => 'DM-150'])->save();

        // Designation er sathe jora dile phone: 01712 + 345678.
        $this->actingAs($worker)->post(route('profile.update'), [
            'name' => '01712',
        ])->assertSessionHasErrors('name');
        $this->assertSame('Worker Profile V150', $worker->fresh()->name);

        // Normal rename save hobe. (Naam e digit suffix
        // 'V150' dile designation 345678 er sathe 9-digit
        // run hoye guard thik-i atke — tai plain naam.)
        $this->post(route('profile.update'), [
            'name' => 'Rahim Uddin',
        ])->assertSessionHas('profile_status');
        $this->assertSame('Rahim Uddin', $worker->fresh()->name);

        // Employee code diyeo split hole ek-i badha.
        $second = $this->staff(StaffRole::Creative, 'Second Profile V150');
        $second->forceFill(['designation' => 'Manager',
            'employee_code' => '345678'])->save();
        $this->actingAs($second)->post(route('profile.update'), [
            'name' => '01712',
        ])->assertSessionHasErrors('name');
        $this->assertSame('Second Profile V150', $second->fresh()->name);
    }

    public function test_v150_sop_split_contact_masked_for_non_sales(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Sop V150');
        $social = $this->staff(StaffRole::Social, 'Social Sop V150');
        $split = TaskTemplate::create([
            'name' => 'john', 'brief' => 'com',
            'checklist' => ['@gmail.'], 'is_active' => true,
        ]);
        TaskTemplate::create([
            'name' => 'Mango SOP V150', 'brief' => 'Pack mango',
            'checklist' => ['Check weight'], 'assets' => ['Photo guide'],
            'is_active' => true,
        ]);
        $task = Task::create([
            'title' => 'Own task V150', 'assigned_to' => $social->id,
            'assigned_by' => $sales->id, 'status' => 'accepted',
            'priority' => 'normal',
        ]);
        $asset = TaskAsset::create(['task_id' => $task->id,
            'type' => 'brief', 'title' => 'john', 'url' => '@gmail.',
            'note' => 'com']);

        $this->actingAs($social);
        $page = new SopAssets;
        $page->mount();
        $row = collect($page->templates)->firstWhere('id', $split->id);
        $this->assertNotNull($row);
        $this->assertSame('Hidden', $row['name']);
        $this->assertSame('Hidden', $row['brief']);
        $this->assertSame(['Hidden'], $row['checklist']);
        $assetRow = collect($page->assets)->firstWhere('id', $asset->id);
        $this->assertNotNull($assetRow);
        $this->assertSame('Hidden', $assetRow['title']);
        $this->assertSame('Hidden', $assetRow['note']);
        $this->assertNull($assetRow['url']);

        // Normal template jemon ache temon-i.
        $normal = collect($page->templates)
            ->firstWhere('name', 'Mango SOP V150');
        $this->assertNotNull($normal);
        $this->assertSame('Pack mango', $normal['brief']);
        $this->assertSame(['Check weight'], $normal['checklist']);

        // Sales raw dekhbe.
        $this->actingAs($sales);
        $salesPage = new SopAssets;
        $salesPage->mount();
        $salesRow = collect($salesPage->templates)
            ->firstWhere('id', $split->id);
        $this->assertSame('john', $salesRow['name']);
        $this->assertSame('com', $salesRow['brief']);
        $this->assertSame(['@gmail.'], $salesRow['checklist']);
    }

    public function test_v150_legacy_attendance_status_recomputed(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 12:00:00', 'Asia/Dhaka'));
        $om = $this->staff(StaffRole::OperationManager, 'Manager Att V150');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V150');
        $attendance = app(AttendanceService::class);

        // Legacy ' Late ', kintu check-in on time (09:05 Dhaka):
        // form pre-select 'late' pathaleo present derive hobe.
        $late = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'check_in_at' => '2026-12-28 03:05:00',
            'check_out_at' => '2026-12-28 12:10:00',
            'status' => 'present', 'worked_minutes' => 480,
            'break_minutes' => 60, 'overtime_minutes' => 0,
            'late_minutes' => 90,
        ]);
        DB::table('attendance_sessions')->where('id', $late->id)
            ->update(['status' => ' Late ']);
        $corrected = $attendance->correct($late->fresh(), $om, [
            'check_in_at' => Carbon::parse(
                '2026-12-28 09:05:00', 'Asia/Dhaka'),
            'status' => 'late',
        ], 'Fix late V150');
        $this->assertNotNull($corrected);
        $this->assertSame('present', $corrected->status);

        // Legacy ' Present ', check-in deri (10:30 Dhaka):
        // note correction ei late derive hobe.
        $present = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-29',
            'check_in_at' => '2026-12-29 04:30:00',
            'check_out_at' => '2026-12-29 12:10:00',
            'status' => 'present', 'worked_minutes' => 400,
            'break_minutes' => 60, 'overtime_minutes' => 0,
            'late_minutes' => 0,
        ]);
        DB::table('attendance_sessions')->where('id', $present->id)
            ->update(['status' => ' Present ']);
        $corrected = $attendance->correct($present->fresh(), $om,
            ['note' => 'Note V150'], 'Fix note V150');
        $this->assertNotNull($corrected);
        $this->assertSame('late', $corrected->status);

        // Check-in chara legacy ' Present ': absent hobe.
        $noIn = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-30',
            'status' => 'present', 'worked_minutes' => 0,
            'break_minutes' => 0, 'overtime_minutes' => 0,
            'late_minutes' => 0,
        ]);
        DB::table('attendance_sessions')->where('id', $noIn->id)
            ->update(['status' => ' Present ']);
        $corrected = $attendance->correct($noIn->fresh(), $om,
            ['note' => 'Note V150'], 'Fix note V150');
        $this->assertNotNull($corrected);
        $this->assertSame('absent', $corrected->status);

        // CSV import: existing legacy ' Late ' + on-time
        // check-in, status blank — present derive hobe.
        $imported = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-24',
            'check_in_at' => '2026-12-24 03:05:00',
            'check_out_at' => '2026-12-24 12:10:00',
            'status' => 'present', 'worked_minutes' => 480,
            'break_minutes' => 60, 'overtime_minutes' => 0,
            'late_minutes' => 90,
        ]);
        DB::table('attendance_sessions')->where('id', $imported->id)
            ->update(['status' => ' Late ']);
        $result = app(ExportImportService::class)
            ->importConfirm($om, 'attendance', [[
                'email' => $worker->email, 'date' => '2026-12-24',
                'check_in' => '09:05', 'check_out' => '18:10',
                'status' => '',
            ]]);
        $this->assertSame(1, $result['updated']);
        $this->assertSame('present', $imported->fresh()->status);
    }

    public function test_v150_approved_ot_floor_legacy_and_max(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Ot V150');
        OvertimeRequest::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'minutes' => 90, 'status' => ' Approved ',
        ]);
        OvertimeRequest::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'minutes' => 60, 'status' => 'approved',
        ]);
        OvertimeRequest::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'minutes' => 200, 'status' => ' Pending ',
        ]);

        // Floor hobe max approved (90) — jog (150) na,
        // pending (200) o na.
        $minutes = app(AttendanceService::class)->overtimeMinutes(
            $worker->id, '2026-12-28', 480,
            Carbon::parse('2026-12-28 18:00:00', 'Asia/Dhaka'));
        $this->assertSame(90, $minutes);
    }

    public function test_v150_payslip_csv_padded_month_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Csv V150');
        $worker = $this->staff(StaffRole::Social, 'Worker Csv V150');
        $run = PayrollRun::create([
            'month' => '2026-12', 'status' => 'approved',
            'total_net' => 30000,
        ]);
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['month' => ' 2026-12 ']);
        $run->payslips()->create([
            'user_id' => $worker->id, 'basic' => 30000,
            'net' => 30000, 'status' => 'approved',
        ]);

        $exports = app(ExportImportService::class);
        [, $omRows] = $exports->dataset($om, 'payslips',
            '2026-12-01', '2026-12-31');
        $this->assertCount(1, $omRows);
        $this->assertSame('2026-12', trim((string) $omRows[0][0]));

        [, $ownRows] = $exports->dataset($worker, 'payslips',
            '2026-12-01', '2026-12-31');
        $this->assertCount(1, $ownRows);
    }

    public function test_v150_salary_advance_pickers_admin_and_valid_role(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Picker V150');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Picker V150');
        $invalid = $this->staff(StaffRole::Creative, 'Invalid Picker V150');
        DB::table('users')->where('id', $invalid->id)
            ->update(['role' => 'legacy_x']);
        $admin = User::factory()->create(['name' => 'Admin Picker V150']);
        $admin->forceFill(['role' => null, 'is_admin' => true,
            'is_active' => true])->save();
        $inactive = $this->staff(StaffRole::Social, 'Inactive Picker V150');
        $inactive->forceFill(['is_active' => false])->save();
        SalaryStructure::create(['user_id' => $inactive->id,
            'basic' => 20000, 'is_active' => true]);

        $this->actingAs($om);
        $salary = new SalaryPayroll;
        $salary->mount(app(PayrollService::class));
        $salaryIds = array_column($salary->staff, 'id');
        $this->assertContains($admin->id, $salaryIds);
        $this->assertContains($viewer->id, $salaryIds);
        $this->assertContains($om->id, $salaryIds);
        // Structure thaka inactive staff picker e thakbe.
        $this->assertContains($inactive->id, $salaryIds);
        $this->assertNotContains($invalid->id, $salaryIds);

        $advances = new Advances;
        $advances->mount(app(PayrollService::class));
        $advanceIds = array_column($advances->staff, 'id');
        $this->assertContains($admin->id, $advanceIds);
        $this->assertContains($viewer->id, $advanceIds);
        $this->assertNotContains($invalid->id, $advanceIds);
        $this->assertNotContains($inactive->id, $advanceIds);
    }

    public function test_v150_future_task_checklist_not_ticked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Future V150');
        $worker = $this->staff(StaffRole::Social, 'Worker Future V150');
        $tasks = app(TaskService::class);
        $task = Task::create([
            'title' => 'Future task V150', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'accepted',
            'priority' => 'normal',
        ]);
        $item = TaskChecklist::create(['task_id' => $task->id,
            'label' => 'Step V150', 'sort' => 0]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['created_at' => now()->addDay()]);

        try {
            $tasks->toggleChecklist($worker, $item->fresh(), true);
            $this->fail('Future task checklist tick holo.');
        } catch (\DomainException $e) {
            $this->assertSame('Task not found. Refresh the page.',
                $e->getMessage());
        }
        $this->assertFalse((bool) $item->fresh()->is_done);

        // Normal task e tick cholbe.
        $normal = Task::create([
            'title' => 'Normal task V150', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'accepted',
            'priority' => 'normal',
        ]);
        $normalItem = TaskChecklist::create(['task_id' => $normal->id,
            'label' => 'Step V150', 'sort' => 0]);
        $tasks->toggleChecklist($worker, $normalItem->fresh(), true);
        $this->assertTrue((bool) $normalItem->fresh()->is_done);
    }
}
