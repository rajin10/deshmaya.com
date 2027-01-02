<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\LeaveRequest;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ExportImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V156 OM: employee_code contact/free, leave clear, SOP invisible, name guard, CSV row, import claim, daily export. */
class V156OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function om(): User
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM V156');
        $om->forceFill(['password' => Hash::make('om-secret-v156')])->save();

        return $om;
    }

    public function test_v156_employee_code_contact_blocked_update_and_store(): void
    {
        $om = $this->om();
        $employee = $this->staff(StaffRole::Social, '01712');

        // Name fragment + code fragment = phone, save hobe na.
        $this->actingAs($om)->post(route('employees.update', $employee), [
            'employee_code' => '345678',
        ])->assertSessionHas('control_error');
        $this->assertNull($employee->fresh()->employee_code);

        // Code nijei full phone holeo na.
        $this->post(route('employees.update', $employee), [
            'employee_code' => '01712345678',
        ])->assertSessionHas('control_error');
        $this->assertNull($employee->fresh()->employee_code);

        // Create path eo ek-i guard.
        $this->post(route('employees.store'), [
            'name' => 'Code Phone V156',
            'email' => 'codephone156@example.com',
            'role' => StaffRole::Social->value,
            'password' => 'new-user-secret-156',
            'password_confirmation' => 'new-user-secret-156',
            'employee_code' => '01712345678',
        ])->assertSessionHas('control_error');
        $this->assertDatabaseMissing('users',
            ['email' => 'codephone156@example.com']);

        // Sadharon code cholbe.
        $this->post(route('employees.update', $employee), [
            'employee_code' => 'DM-156',
        ])->assertSessionHas('control_status');
        $this->assertSame('DM-156', $employee->fresh()->employee_code);
    }

    public function test_v156_deleted_employee_code_can_be_reused(): void
    {
        $om = $this->om();
        $employee = $this->staff(StaffRole::Social, 'Leaving V156');
        $employee->forceFill(['employee_code' => 'DM-001'])->save();

        $this->actingAs($om)->post(route('employees.delete', $employee), [
            'confirmation' => '1',
            'reason' => 'Left the company',
            'password' => 'om-secret-v156',
        ])->assertSessionHas('control_status');
        $this->assertNull(
            User::withTrashed()->findOrFail($employee->id)->employee_code);

        $this->post(route('employees.store'), [
            'name' => 'Replacement V156',
            'email' => 'replacement156@example.com',
            'role' => StaffRole::Social->value,
            'password' => 'new-user-secret-156',
            'password_confirmation' => 'new-user-secret-156',
            'employee_code' => 'DM-001',
        ])->assertSessionHas('control_status');
        $this->assertSame('DM-001', User::where(
            'email', 'replacement156@example.com')->firstOrFail()
            ->employee_code);
    }

    public function test_v156_approved_leave_clears_orphan_checkout_minutes(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social, 'Leave Worker V156');
        $date = now('Asia/Dhaka')->addDays(3)->toDateString();
        AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $date,
            'status' => 'present',
            'check_out_at' => $date.' 17:00:00',
            'worked_minutes' => 480, 'overtime_minutes' => 60,
            'break_minutes' => 30, 'late_minutes' => 10,
        ]);
        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $date, 'to_date' => $date,
            'reason' => 'Family', 'status' => 'pending',
        ]);

        app(ApprovalService::class)->decideLeave($om, $leave, 'approved');

        $session = AttendanceSession::where('user_id', $worker->id)
            ->firstOrFail();
        $this->assertSame('leave', $session->status);
        $this->assertNull($session->check_out_at);
        $this->assertSame(0, (int) $session->worked_minutes);
        $this->assertSame(0, (int) $session->overtime_minutes);
        $this->assertSame(0, (int) $session->break_minutes);
        $this->assertSame(0, (int) $session->late_minutes);
    }

    public function test_v156_sop_template_invisible_brief_assets_rejected(): void
    {
        $om = $this->om();

        $this->actingAs($om)->post(route('sop.templates.store'), [
            'name' => 'Invisible SOP V156',
            'brief' => "\u{200B}",
            'assets' => "\u{200B}",
        ])->assertSessionHasErrors();
        $this->assertSame(0, TaskTemplate::count());

        $this->post(route('sop.templates.store'), [
            'name' => 'Real SOP V156',
            'brief' => 'Pack carefully',
            'assets' => 'Carton list',
        ])->assertSessionHas('control_status');
        $this->assertSame(1, TaskTemplate::count());
    }

    public function test_v156_punctuation_and_newline_names_rejected(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Real Name V156');

        $this->actingAs($worker)->post(route('profile.update'), [
            'name' => '---',
        ])->assertSessionHasErrors('name');
        $this->post(route('profile.update'), [
            'name' => "A\nB",
        ])->assertSessionHasErrors('name');
        $this->assertSame('Real Name V156', $worker->fresh()->name);

        $om = $this->om();
        // Worker session er password_hash OM er sathe mile
        // na — AuthenticateSession logout kore dito.
        $this->flushSession();
        $this->actingAs($om)->post(route('employees.store'), [
            'name' => '...',
            'email' => 'dots156@example.com',
            'role' => StaffRole::Social->value,
            'password' => 'new-user-secret-156',
            'password_confirmation' => 'new-user-secret-156',
        ])->assertSessionHasErrors('name');
        $this->assertDatabaseMissing('users',
            ['email' => 'dots156@example.com']);
    }

    public function test_v156_import_code_claim_after_duplicate_email_check(): void
    {
        $om = $this->om();
        $rows = [
            ['name' => 'First V156', 'email' => 'first156@example.com',
                'role' => 'social', 'employee_code' => 'DM-A'],
            // Duplicate email — ei row code claim korbe na.
            ['name' => 'Dupe V156', 'email' => 'first156@example.com',
                'role' => 'social', 'employee_code' => 'DM-B'],
            ['name' => 'Third V156', 'email' => 'third156@example.com',
                'role' => 'social', 'employee_code' => 'DM-B'],
        ];

        $dry = app(ExportImportService::class)
            ->importDryRun($om, 'employees', $rows);
        $this->assertSame(2, $dry['ok']);
        $this->assertCount(1, $dry['errors']);
        $this->assertStringContainsString('used twice', $dry['errors'][0]);
    }

    public function test_v156_import_employee_code_contact_rejected(): void
    {
        $om = $this->om();
        $dry = app(ExportImportService::class)
            ->importDryRun($om, 'employees', [[
                'name' => '01712', 'email' => 'frag156@example.com',
                'role' => 'social', 'employee_code' => '345678',
            ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertNotEmpty($dry['errors']);
    }

    public function test_v156_csv_error_row_number_after_blank_line(): void
    {
        $om = $this->om();
        $headers = app(ExportImportService::class)
            ->templateHeaders('employees');
        $blank = implode(',', array_fill(0, count($headers), ''));
        $row = array_fill_keys($headers, '');
        $row['name'] = 'Bad Email V156';
        $row['email'] = 'not-an-email';
        $row['role'] = 'social';
        $csv = implode(',', $headers)."\n".$blank."\n"
            .implode(',', array_values($row))."\n";
        $file = UploadedFile::fake()
            ->createWithContent('employees.csv', $csv);

        $response = $this->actingAs($om)
            ->post(route('imports.store', 'employees'), [
                'file' => $file,
            ]);
        $response->assertSessionHas('import_errors');
        $errors = session('import_errors');
        $this->assertStringContainsString('Row 3',
            implode(' ', (array) $errors));
    }

    public function test_v156_manager_daily_updates_export_not_empty(): void
    {
        $om = $this->om();
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Export V156');
        $today = now('Asia/Dhaka')->toDateString();
        DailyUpdate::create([
            'user_id' => $bd->id, 'work_date' => $today,
            'status' => 'submitted', 'plan' => 'Buyer calls V156',
        ]);
        DailyUpdate::create([
            'user_id' => $om->id, 'work_date' => $today,
            'status' => 'draft', 'plan' => 'OM draft V156',
        ]);
        DailyUpdate::create([
            'user_id' => $bd->id,
            'work_date' => now('Asia/Dhaka')->subDay()->toDateString(),
            'status' => 'draft', 'plan' => 'BD draft V156',
        ]);

        [, $rows] = app(ExportImportService::class)
            ->dataset($om, 'daily_updates');
        $plans = array_column($rows, 4);
        $this->assertContains('Buyer calls V156', $plans);
        $this->assertContains('OM draft V156', $plans);
        $this->assertNotContains('BD draft V156', $plans);
    }
}
