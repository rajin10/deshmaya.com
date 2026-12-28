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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Step 9: reports, export/import, control pages. Written, not run in Step 9. */
class ReportsExportImportTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role): User
    {
        $user = User::factory()->create(['password' => Hash::make('secret-password')]);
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

        [$headers, $rows] = app(ExportImportService::class)
            ->dataset($om, 'tasks', '2026-12-01', '2026-12-31');
        $this->assertContains('title', $headers);
        $this->assertCount(1, $rows);

        $response = $this->actingAs($om)->get(route('exports.download', 'tasks'));
        $response->assertOk();
        $this->assertStringContainsString("'=HYPERLINK", $response->streamedContent());
        $this->assertDatabaseHas('audit_logs', ['action' => 'export.tasks', 'actor_id' => $om->id]);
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
            ['name' => 'New Person', 'email' => 'new.person@example.com', 'role' => 'creative',
                'employee_code' => 'DM-010', 'designation' => 'Creative', 'phone' => '01'],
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
}
