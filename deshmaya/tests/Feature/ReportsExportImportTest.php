<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\AuditLogs;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\Task;
use App\Models\User;
use App\Services\ExportImportService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Step 9: reports, export/import, control pages. Written, not run in Step 9. */
class ReportsExportImportTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role): User
    {
        // One shared hash: a fresh Hash::make per user makes the
        // auth.session password-hash check log the next actingAs
        // user out when a test switches users (OmShared pattern).
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create(['password' => $passwordHash]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function om(): User
    {
        return $this->staff(StaffRole::OperationManager);
    }

    public function test_report_totals_and_scorecard_own_only(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::ContentLead);
        $other = $this->staff(StaffRole::Creative);
        AttendanceSession::create(['user_id' => $worker->id, 'work_date' => '2026-12-28',
            'status' => 'late', 'late_minutes' => 30, 'worked_minutes' => 480]);
        Task::create(['title' => 'Done task', 'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'approved', 'priority' => 'normal',
            'due_at' => '2026-12-28 18:00:00', 'completed_at' => '2026-12-28 17:00:00']);

        $reports = app(ReportService::class);
        $summary = $reports->summary($om, 'monthly', '2026-12-28');
        $this->assertSame(480, $summary['attendance']['worked_minutes']);
        $this->assertSame(1, $summary['attendance']['late_days']);
        $this->assertSame(1, $summary['tasks']['done']);
        $this->assertSame(100, $summary['tasks']['on_time_percent']);
        $this->assertNotNull($summary['payroll']); // OM sees payroll section

        $own = $reports->summary($worker, 'monthly', '2026-12-28');
        $this->assertNull($own['payroll']); // payroll OM only
        $this->assertCount(1, $own['scorecard']);
        $this->assertSame($worker->id, $own['scorecard'][0]['user_id']);
        $this->assertNotSame($other->id, $own['scorecard'][0]['user_id']);
    }

    public function test_export_csv_content_and_formula_injection_guard(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        Task::create(['title' => '=HYPERLINK("https://example.invalid")',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'new', 'priority' => 'normal']);

        $this->assertSame("'=2+2", ExportImportService::csvSafe('=2+2'));
        $this->assertSame("'+cmd", ExportImportService::csvSafe('+cmd'));
        $this->assertSame('Normal title', ExportImportService::csvSafe('Normal title'));

        // V176: fixed Dec-2026 range Jan-2027 e rollover
        // hole task (created now) range er baire pore
        // test fail korto — current month relative.
        [$headers, $rows] = app(ExportImportService::class)
            ->dataset($om, 'tasks', now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString());
        $this->assertContains('title', $headers);
        $this->assertCount(1, $rows);

        $response = $this->actingAs($om)->get(route('exports.download', 'tasks'));
        $response->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $response->streamedContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'export.tasks', 'actor_id' => $om->id]);
    }

    public function test_v79_csv_utf8_bom_export_template_and_import(): void
    {
        // V79: BOM chara Excel Bangla naam/note garbled dekhay, ar
        // Excel theke save kora (BOM shoho) CSV import e prothom
        // header mile na bole "Missing column(s): name" error asto.
        $om = $this->om();

        $export = $this->actingAs($om)->get(route('exports.download', 'tasks'));
        $export->assertOk();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $export->streamedContent());

        $template = $this->actingAs($om)->get(route('imports.template', 'employees'));
        $template->assertOk();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $template->streamedContent());

        $csv = "\xEF\xBB\xBFname,email,role,employee_code,designation,phone\n"
            ."New Person,new.person@example.com,creative,DM-010,Creative,01\n";
        $this->actingAs($om)->post(route('imports.store', 'employees'), [
            'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
        ])->assertSessionHas('import_status')
            ->assertSessionMissing('control_error');
        // Dry run only: kichu create hoy nai.
        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);
    }

    public function test_export_permissions(): void
    {
        $worker = $this->staff(StaffRole::ContentLead);
        $this->actingAs($worker)->get(route('exports.download', 'audit_log'))->assertForbidden();
        $this->actingAs($worker)->get(route('exports.download', 'payments'))->assertForbidden();
        $this->actingAs($worker)->get(route('exports.download', 'payslips'))->assertOk();
    }

    public function test_import_dry_run_errors_and_confirm_creates_employee(): void
    {
        $om = $this->om();
        $service = app(ExportImportService::class);
        $rows = [
            // V115/V122: phone real number hote hobe — '01'
            // ekhon dry run ei badha (profile phone rule).
            ['name' => 'New Person', 'email' => 'new.person@example.com', 'role' => 'creative',
                'employee_code' => 'DM-010', 'designation' => 'Creative', 'phone' => '01712345678'],
            ['name' => 'Bad Row', 'email' => 'not-an-email', 'role' => 'unknown_role',
                'employee_code' => '', 'designation' => '', 'phone' => ''],
            ['name' => 'Pw Row', 'email' => 'pw@example.com', 'role' => 'social',
                'employee_code' => '', 'designation' => '', 'phone' => '', 'password' => 'hunter2'],
        ];

        $dry = $service->importDryRun($om, 'employees', $rows);
        $this->assertSame(1, $dry['ok']);
        $this->assertNotEmpty($dry['errors']);
        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);

        $result = $service->importConfirm($om, 'employees', $rows);
        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['skipped']);
        $created = User::where('email', 'new.person@example.com')->first();
        $this->assertNotNull($created);
        $this->assertSame(StaffRole::Creative, $created->role);
        $this->assertFalse(Hash::check('hunter2', $created->password));
        $this->assertDatabaseHas('audit_logs', ['action' => 'import.employees', 'actor_id' => $om->id]);

        // Non-OM cannot import.
        $this->expectException(\DomainException::class);
        $service->importDryRun($created, 'employees', $rows);
    }

    public function test_import_tasks_and_attendance(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::ContentLead);
        $service = app(ExportImportService::class);

        $tasks = $service->importConfirm($om, 'tasks', [[
            'title' => 'Imported task', 'assignee_email' => $worker->email,
            'due_at' => '2026-12-30 18:00', 'priority' => 'high', 'brief' => 'Brief',
        ]]);
        $this->assertSame(1, $tasks['created']);
        $this->assertDatabaseHas('tasks', ['title' => 'Imported task', 'assigned_to' => $worker->id]);

        $attendance = $service->importConfirm($om, 'attendance', [[
            'email' => $worker->email, 'date' => '2026-12-28',
            'check_in' => '09:05', 'check_out' => '18:05', 'status' => 'present',
        ]]);
        $this->assertSame(1, $attendance['created']);
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $worker->id, 'worked_minutes' => 540,
        ]);
    }

    public function test_v86_import_dry_run_catches_impossible_date_time_long_field_duplicate_code(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::ContentLead);
        $worker->forceFill(['employee_code' => 'DM-001'])->save();
        $service = app(ExportImportService::class);

        // Attendance: 2026-02-31 does not exist, 99:99 is not a time;
        // both used to pass dry run and roll over / error at confirm.
        $dry = $service->importDryRun($om, 'attendance', [
            ['email' => $worker->email, 'date' => '2026-02-31',
                'check_in' => '09:05', 'check_out' => '18:05', 'status' => 'present'],
            ['email' => $worker->email, 'date' => '2026-12-28',
                'check_in' => '99:99', 'check_out' => '18:05', 'status' => 'present'],
            ['email' => $worker->email, 'date' => '2026-12-28',
                'check_in' => '09:05', 'check_out' => '18:05', 'status' => 'present'],
        ]);
        $this->assertSame(1, $dry['ok']);
        $this->assertStringContainsString('real YYYY-MM-DD', implode(' ', $dry['errors']));
        $this->assertStringContainsString('00:00-23:59', implode(' ', $dry['errors']));

        // Employees: >255 field, another person's code, and the same
        // code for two people in one file all fail the dry run now.
        $dry = $service->importDryRun($om, 'employees', [
            ['name' => str_repeat('A', 256), 'email' => 'long@example.com', 'role' => 'social',
                'employee_code' => '', 'designation' => '', 'phone' => ''],
            ['name' => 'Code Thief', 'email' => 'thief@example.com', 'role' => 'social',
                'employee_code' => 'DM-001', 'designation' => '', 'phone' => ''],
            ['name' => 'First', 'email' => 'first@example.com', 'role' => 'social',
                'employee_code' => 'DM-777', 'designation' => '', 'phone' => ''],
            ['name' => 'Second', 'email' => 'second@example.com', 'role' => 'social',
                'employee_code' => 'DM-777', 'designation' => '', 'phone' => ''],
            // Same person keeping their own code is still fine.
            ['name' => $worker->name, 'email' => $worker->email, 'role' => 'content_lead',
                'employee_code' => 'DM-001', 'designation' => '', 'phone' => ''],
        ]);
        $this->assertSame(2, $dry['ok']);
        $errors = implode(' ', $dry['errors']);
        $this->assertStringContainsString('name is too long', $errors);
        $this->assertStringContainsString('already belongs to another employee', $errors);
        $this->assertStringContainsString('used for two people in this file', $errors);

        // Tasks: impossible due date + over-long title fail dry run.
        $dry = $service->importDryRun($om, 'tasks', [
            ['title' => 'Bad due', 'assignee_email' => $worker->email,
                'due_at' => '2026-02-31 18:00', 'priority' => 'normal', 'brief' => ''],
            ['title' => str_repeat('T', 256), 'assignee_email' => $worker->email,
                'due_at' => '', 'priority' => 'normal', 'brief' => ''],
        ]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('due_at date does not exist', implode(' ', $dry['errors']));
    }

    public function test_employees_edit_om_only_and_audit_page_om_only(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Browser form: back with a clear error, not a raw JSON page.
        $this->actingAs($worker)
            ->post(route('employees.update', $worker), ['designation' => 'Hacked'])
            ->assertRedirect()
            ->assertSessionHas('control_error');

        $this->actingAs($om)
            ->post(route('employees.update', $worker), [
                'role' => 'content_lead', 'designation' => 'Content Lead', 'is_active' => 1,
                'reason' => 'Team change', 'password' => 'secret-password',
            ])->assertRedirect();
        $this->assertSame('Content Lead', $worker->fresh()->designation);
        $this->assertSame(StaffRole::ContentLead, $worker->fresh()->role);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employee.role_changed', 'actor_id' => $om->id, 'reason' => 'Team change']);

        Auth::login($worker);
        $this->assertFalse(AuditLogs::canAccess());
        Auth::login($om);
        $this->assertTrue(AuditLogs::canAccess());
    }

    public function test_om_can_create_role_account_and_soft_delete_without_losing_history(): void
    {
        $om = $this->om();
        $managerAccount = [
            'name' => 'Second Manager',
            'email' => 'second.manager@example.com',
            'role' => StaffRole::OperationManager->value,
            'password' => 'new-user-secret-123',
            'password_confirmation' => 'new-user-secret-123',
        ];
        $this->actingAs($om)->post(route('employees.store'), $managerAccount)
            ->assertSessionHas('control_error');
        $this->assertDatabaseMissing('users', ['email' => 'second.manager@example.com']);
        $this->actingAs($om)->post(route('employees.store'), $managerAccount + [
            'reason' => 'Appoint second manager',
            'current_password' => 'secret-password',
        ])->assertSessionHas('control_status');
        $this->assertDatabaseHas('users', [
            'email' => 'second.manager@example.com',
            'role' => StaffRole::OperationManager->value,
        ]);

        $response = $this->actingAs($om)->post(route('employees.store'), [
            'name' => 'New Sales User',
            'email' => 'new.sales@example.com',
            'role' => StaffRole::SalesManager->value,
            'password' => 'new-user-secret-123',
            'password_confirmation' => 'new-user-secret-123',
            'designation' => 'Sales',
        ]);

        $response->assertRedirect()->assertSessionHas('control_status');
        $created = User::where('email', 'new.sales@example.com')->firstOrFail();
        $this->assertSame(StaffRole::SalesManager, $created->role);
        $this->assertTrue(Hash::check('new-user-secret-123', $created->password));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'employee.created',
            'actor_id' => $om->id,
            'subject_id' => $created->id,
        ]);
        // Created user er password OM er theke alada — session
        // password-hash na muchle auth.session take logout kore
        // /sync e pathiye dito (302). Notun browser session.
        $this->flushSession();
        $this->actingAs($created)->get('/sales')->assertOk();
        $this->flushSession();

        AttendanceSession::create([
            'user_id' => $created->id,
            'work_date' => '2026-12-28',
            'status' => 'present',
            'worked_minutes' => 480,
        ]);

        $this->actingAs($om)->post(route('employees.delete', $created), [
            'confirmation' => '1',
            'reason' => 'Account no longer needed',
            'password' => 'secret-password',
        ])->assertRedirect()->assertSessionHas('control_status');

        $deleted = User::withTrashed()->findOrFail($created->id);
        $this->assertNotNull($deleted->deleted_at);
        $this->assertFalse((bool) $deleted->is_active);
        $this->assertStringStartsWith('deleted-user-'.$created->id.'@', $deleted->email);
        $this->assertDatabaseHas('attendance_sessions', ['user_id' => $created->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'employee.deleted',
            'actor_id' => $om->id,
            'subject_id' => $created->id,
            'reason' => 'Account no longer needed',
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'new.sales@example.com']);
        $this->actingAs($om)->post(route('employees.store'), [
            'name' => 'Rehired Sales User',
            'email' => 'new.sales@example.com',
            'role' => StaffRole::SalesManager->value,
            'password' => 'rehired-user-secret-123',
            'password_confirmation' => 'rehired-user-secret-123',
        ])->assertSessionHas('control_status');
    }

    public function test_non_manager_cannot_create_or_delete_employee_accounts(): void
    {
        $worker = $this->staff(StaffRole::Social);
        $other = $this->staff(StaffRole::Creative);

        $this->actingAs($worker)->post(route('employees.store'), [
            'name' => 'Unauthorized',
            'email' => 'unauthorized@example.com',
            'role' => StaffRole::Viewer->value,
            'password' => 'new-user-secret-123',
            'password_confirmation' => 'new-user-secret-123',
        ])->assertSessionHas('control_error');
        $this->assertDatabaseMissing('users', ['email' => 'unauthorized@example.com']);

        $this->actingAs($worker)->post(route('employees.delete', $other), [
            'confirmation' => '1',
            'reason' => 'Unauthorized delete attempt',
            'password' => 'secret-password',
        ])->assertSessionHas('control_error');
        $this->assertNull($other->fresh()->deleted_at);
    }

    public function test_dashboard_options_toggle_saves(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);

        $this->actingAs($om)->post(route('dashboard-options.update', $worker), [
            'sidebar' => ['command' => ['overview'], 'work' => ['my_tasks']],
        ])->assertRedirect();

        $worker->refresh();
        $this->assertTrue($worker->sidebarItemVisible('work', 'my_tasks'));
        $this->assertFalse($worker->sidebarItemVisible('money', 'payments'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'dashboard_options.updated']);
    }

    public function test_v118_import_attendance_derives_late_status_and_overtime(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::ContentLead);
        $service = app(ExportImportService::class);

        // 11:00-20:00 blank status: late + overtime 120
        // (shift-end 18:00 er pore 2 ghonta).
        $service->importConfirm($om, 'attendance', [[
            'email' => $worker->email, 'date' => '2026-12-28',
            'check_in' => '11:00', 'check_out' => '20:00', 'status' => '',
        ]]);
        $session = AttendanceSession::where('user_id', $worker->id)->firstOrFail();
        $this->assertSame('late', $session->status);
        $this->assertSame(120, (int) $session->late_minutes);
        $this->assertSame(540, (int) $session->worked_minutes);
        $this->assertSame(120, (int) $session->overtime_minutes);

        // Ek side (sudhu check-out) bodlaleo overtime stale
        // thakbe na: 11:00-19:00, overtime 60.
        $service->importConfirm($om, 'attendance', [[
            'email' => $worker->email, 'date' => '2026-12-28',
            'check_in' => '', 'check_out' => '19:00', 'status' => '',
        ]]);
        $session->refresh();
        $this->assertSame('late', $session->status);
        $this->assertSame(480, (int) $session->worked_minutes);
        $this->assertSame(60, (int) $session->overtime_minutes);

        // Explicit leave status derive hoye bodlabe na.
        // V138: leave/absent + check time ek sathe ekhon
        // coherence guard e reject hoy (payroll double-count),
        // tai leave row time charai ashe.
        $other = $this->staff(StaffRole::Creative);
        $service->importConfirm($om, 'attendance', [[
            'email' => $other->email, 'date' => '2026-12-28',
            'check_in' => '', 'check_out' => '', 'status' => 'leave',
        ]]);
        $this->assertSame('leave', AttendanceSession::where('user_id', $other->id)
            ->firstOrFail()->status);
    }

    public function test_v118_last_operation_manager_guard(): void
    {
        $om = $this->om();
        // Sesh OM demote hobe na.
        $this->actingAs($om)->post(route('employees.update', $om->id), [
            'role' => 'sales_manager', 'reason' => 'Step down',
            'password' => 'secret-password',
        ])->assertSessionHas('control_error');
        $this->assertSame(StaffRole::OperationManager, $om->fresh()->role);

        // Ditiyo OM thakle demote hobe.
        $second = $this->staff(StaffRole::OperationManager);
        $this->actingAs($om)->post(route('employees.update', $om->id), [
            'role' => 'sales_manager', 'reason' => 'Step down',
            'password' => 'secret-password',
        ])->assertSessionHas('control_status');
        $this->assertSame(StaffRole::SalesManager, $om->fresh()->role);
        $this->assertSame(StaffRole::OperationManager, $second->fresh()->role);
    }
}
