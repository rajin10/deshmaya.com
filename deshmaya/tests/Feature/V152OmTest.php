<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\PayrollRun;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ExportImportService;
use App\Services\PayrollService;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V152 OM: five split, entity/symbol-at, payroll variant, attendance checkout, viewer checkout, export mask/draft. */
class V152OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v152_five_field_split_contact_caught_and_masked(): void
    {
        $this->assertTrue(ContactGuard::splitContains(
            ['john', 'com', '@', '.', 'gmail']));
        $masked = ContactGuard::maskSplitRow(
            ['a' => 'john', 'b' => 'com', 'c' => '@',
                'd' => '.', 'e' => 'gmail'],
            ['a' => 'john', 'b' => 'com', 'c' => '@',
                'd' => '.', 'e' => 'gmail']);
        $this->assertSame(['Hidden', 'Hidden', 'Hidden',
            'Hidden', 'Hidden'], array_values($masked));
        $normal = ContactGuard::maskSplitRow(
            ['a' => 'London', 'b' => 'Mango pack'],
            ['a' => 'London', 'b' => 'Mango pack']);
        $this->assertSame('London', $normal['a']);
    }

    public function test_v152_entity_symbol_at_spaced_email_caught(): void
    {
        foreach (['john&amp;#64;gmail.com',
            'john|at|example.com', 'john:at:example.com',
            'john;at;example.com', 'john~at~example.com',
            'john#at#example.com', 'john at example,com',
            'j o h n @ e x a m p l e . c o m',
            'john%252540example.com',
            '(john)@gmail.com', 'john@.gmail.com'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
        }
        foreach (['meet at Dhaka, city', 'price | mango',
            '(mango)@1200,1300', 'Mango 500 kg'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v152_payroll_month_variant_released_blocks_generate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Variant V152');
        $canonical = now('Asia/Dhaka')->subMonth()->format('Y-m');
        $variant = now('Asia/Dhaka')->subMonth()->format('Y/m');
        PayrollRun::create(['month' => $variant,
            'status' => 'released', 'total_net' => 1000]);
        try {
            app(PayrollService::class)->generateRun($om, $canonical);
            $this->fail('Variant released run thakleo generate holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already released',
                $e->getMessage());
        }
        $this->assertSame(1, PayrollRun::count());
    }

    public function test_v152_attendance_clear_check_in_clears_check_out(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Att V152');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V152');
        $session = AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(8),
            'check_out_at' => now()->subHour(),
            'status' => 'present',
        ]);
        app(AttendanceService::class)->correct(
            $session, $om, ['check_in_at' => null], 'Wrong entry V152');
        $fresh = $session->fresh();
        $this->assertSame('absent', $fresh->status);
        $this->assertNull($fresh->check_out_at);
    }

    public function test_v152_viewer_can_check_out_own_session(): void
    {
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Out V152');
        $session = AttendanceSession::create([
            'user_id' => $viewer->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(2),
            'status' => 'present',
        ]);
        $this->actingAs($viewer)
            ->post(route('attendance.check-out'))
            ->assertRedirect();
        $this->assertNotNull($session->fresh()->check_out_at);
    }

    public function test_v152_task_export_masked_and_manager_own_draft_kept(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Export V152');
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Export V152');
        Task::create([
            'title' => 'Call buyer 01712345678',
            'assigned_to' => $bd->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);
        $exports = app(ExportImportService::class);
        [, $rows] = $exports->dataset($bd, 'tasks');
        $flat = json_encode($rows);
        $this->assertStringNotContainsString('01712345678', $flat);
        $this->assertStringContainsString('Hidden', $flat);

        DailyUpdate::create(['user_id' => $om->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Own draft plan V152', 'status' => 'draft']);
        DailyUpdate::create(['user_id' => $bd->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Other draft plan V152', 'status' => 'draft']);
        [, $updateRows] = $exports->dataset($om, 'daily_updates');
        $flatUpdates = json_encode($updateRows);
        $this->assertStringContainsString('Own draft plan V152', $flatUpdates);
        $this->assertStringNotContainsString('Other draft plan V152', $flatUpdates);
    }

    public function test_v152_import_example_and_deleted_email_dry_run_error(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Import V152');
        $exports = app(ExportImportService::class);
        $result = $exports->importDryRun($om, 'employees', [[
            'name' => 'Example Person', 'email' => 'person@example.com',
            'role' => 'social', 'employee_code' => '',
            'designation' => '', 'phone' => '',
        ]]);
        $this->assertSame(0, $result['ok']);
        $this->assertNotEmpty($result['errors']);

        $gone = $this->staff(StaffRole::Social, 'Gone Import V152');
        $gone->delete();
        $result = $exports->importDryRun($om, 'employees', [[
            'name' => 'Back Again', 'email' => $gone->email,
            'role' => 'social', 'employee_code' => '',
            'designation' => '', 'phone' => '',
        ]]);
        $this->assertSame(0, $result['ok']);
        $this->assertStringContainsString('deleted employee',
            implode(' ', $result['errors']));
    }
}
