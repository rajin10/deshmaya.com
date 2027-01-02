<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\SopAssets;
use App\Models\ApprovalRequest;
use App\Models\PayrollRun;
use App\Models\Task;
use App\Models\TaskAsset;
use App\Models\TaskChecklist;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Models\UserPresence;
use App\Services\ApprovalService;
use App\Services\ExportImportService;
use App\Services\PresenceService;
use App\Services\ReportService;
use App\Services\TaskService;
use App\Support\ContactGuard;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V151 OM: quad split, big-checklist fragment, OM reactivate, SOP legacy mask, presence casing, export role, payroll twin, approval desync. */
class V151OmTest extends TestCase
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

    public function test_v151_quad_split_contact_caught_and_masked(): void
    {
        // Char field e ulta-palta order e bhag kora email.
        $this->assertTrue(ContactGuard::splitContains(
            ['.com', 'gmail', 'john', '@']));
        $masked = ContactGuard::maskSplitRow(
            ['a' => '.com', 'b' => 'gmail', 'c' => 'john', 'd' => '@'],
            ['a' => '.com', 'b' => 'gmail', 'c' => 'john', 'd' => '@']);
        $this->assertSame(
            ['a' => 'Hidden', 'b' => 'Hidden',
                'c' => 'Hidden', 'd' => 'Hidden'],
            $masked);

        // Prothom field @-wala hole setao Hidden.
        $first = ContactGuard::maskSplitRow(
            ['a' => 'john.smith@company', 'b' => '.com'],
            ['a' => 'john.smith@company', 'b' => '.com']);
        $this->assertSame('Hidden', $first['a']);
        $this->assertSame('Hidden', $first['b']);

        // Normal row jemon ache temon-i thakbe.
        $normal = ContactGuard::maskSplitRow(
            ['a' => 'London', 'b' => 'Mango pack'],
            ['a' => 'London', 'b' => 'Mango pack']);
        $this->assertSame('London', $normal['a']);
        $this->assertSame('Mango pack', $normal['b']);
    }

    public function test_v151_big_checklist_email_fragment_guard(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Big V151');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Big V151');
        $content = $this->staff(StaffRole::ContentLead, 'Content Big V151');
        $task = Task::create([
            'title' => 'john', 'brief' => 'com',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);
        TaskChecklist::create(['task_id' => $task->id,
            'label' => '@gmail.', 'sort' => 0]);
        for ($i = 1; $i <= 90; $i++) {
            TaskChecklist::create(['task_id' => $task->id,
                'label' => 'Pack mango box line '.$i, 'sort' => $i]);
        }

        $tasks = app(TaskService::class);
        $this->assertTrue($tasks->taskHasBuyerContact($task->fresh()));
        try {
            $tasks->reassign($om, $task->fresh(),
                ['assigned_to' => $content->id]);
            $this->fail('Big checklist split email Content e gelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('buyer contact',
                $e->getMessage());
        }
        $this->assertSame($sales->id, $task->fresh()->assigned_to);
    }

    public function test_v151_reactivating_om_needs_password_and_reason(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager React V151');
        $rogue = $this->staff(StaffRole::OperationManager, 'Rogue OM V151');
        $rogue->forceFill(['is_active' => false])->save();

        // Password/reason chara OM ferot asbe na.
        $this->actingAs($om)->post(route('employees.update', $rogue), [
            'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertFalse((bool) $rogue->fresh()->is_active);

        $this->post(route('employees.update', $rogue), [
            'is_active' => 1, 'reason' => 'Back after review V151',
            'password' => 'wrong-password',
        ])->assertSessionHas('control_error');
        $this->assertFalse((bool) $rogue->fresh()->is_active);

        // Password + reason dile cholbe.
        $this->post(route('employees.update', $rogue), [
            'is_active' => 1, 'reason' => 'Back after review V151',
            'password' => 'secret-password',
        ])->assertSessionHas('control_status');
        $this->assertTrue((bool) $rogue->fresh()->is_active);

        // Sadharon staff reactivate e guard lagbe na.
        $worker = $this->staff(StaffRole::Social, 'Worker React V151');
        $worker->forceFill(['is_active' => false])->save();
        $this->post(route('employees.update', $worker), [
            'is_active' => 1,
        ])->assertSessionHas('control_status');
        $this->assertTrue((bool) $worker->fresh()->is_active);
    }

    public function test_v151_sop_legacy_role_and_type_masked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Sop V151');
        $social = $this->staff(StaffRole::Social, 'Social Sop V151');
        $template = TaskTemplate::create([
            'name' => 'Legacy SOP V151', 'brief' => 'Pack mango',
            'checklist' => ['Check weight'], 'is_active' => true,
        ]);
        DB::table('task_templates')->where('id', $template->id)
            ->update(['role' => '01712345678']);
        $task = Task::create([
            'title' => 'Own task V151', 'assigned_to' => $social->id,
            'assigned_by' => $sales->id, 'status' => 'accepted',
            'priority' => 'normal',
        ]);
        $asset = TaskAsset::create(['task_id' => $task->id,
            'type' => 'brief', 'title' => 'Guide V151']);
        DB::table('task_assets')->where('id', $asset->id)
            ->update(['type' => 'john@gmail.com']);

        $this->actingAs($social);
        $page = new SopAssets;
        $page->mount();
        $row = collect($page->templates)->firstWhere('id', $template->id);
        $this->assertNotNull($row);
        $this->assertSame('Hidden', $row['role']);
        $this->assertSame('Hidden', $row['role_label']);
        $assetRow = collect($page->assets)->firstWhere('id', $asset->id);
        $this->assertNotNull($assetRow);
        $this->assertSame('Hidden', $assetRow['type']);

        // Sales raw dekhbe.
        $this->actingAs($sales);
        $salesPage = new SopAssets;
        $salesPage->mount();
        $salesRow = collect($salesPage->templates)
            ->firstWhere('id', $template->id);
        $this->assertSame('01712345678', $salesRow['role']);
    }

    public function test_v151_presence_legacy_away_casing(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Presence V151');
        UserPresence::create(['user_id' => $worker->id,
            'status' => ' Away ', 'last_heartbeat_at' => now(),
            'last_activity_at' => now()]);
        $presence = app(PresenceService::class);

        $this->assertSame('away', $presence->statusFor($worker->fresh()));
        $this->assertSame(0, $presence->onlineCount());

        // Heartbeat manual Away muche debe na.
        $presence->touch($worker->fresh(), true);
        $this->assertSame('away', $presence->statusFor($worker->fresh()));
    }

    public function test_v151_role_removed_export_blocked_viewer_ok(): void
    {
        $removed = $this->staff(StaffRole::Social, 'Removed Export V151');
        DB::table('users')->where('id', $removed->id)
            ->update(['role' => null]);
        $exports = app(ExportImportService::class);

        try {
            $exports->dataset($removed->fresh(), 'payslips');
            $this->fail('Role-sorano user export pelo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('active staff',
                $e->getMessage());
        }

        // Viewer nijer row export korte parbe.
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Export V151');
        [$headers, $rows] = $exports->dataset($viewer, 'payslips');
        $this->assertNotEmpty($headers);
        $this->assertIsArray($rows);
    }

    public function test_v151_report_payroll_twin_counted_once(): void
    {
        $month = now('Asia/Dhaka')->format('Y-m');
        PayrollRun::create(['month' => ' '.$month,
            'status' => 'draft', 'total_net' => 30000]);
        PayrollRun::create(['month' => $month,
            'status' => 'released', 'total_net' => 31000]);

        $report = app(ReportService::class)->payroll(
            Carbon::parse($month.'-01', 'Asia/Dhaka'),
            Carbon::parse($month.'-28', 'Asia/Dhaka'));
        $this->assertSame(1, $report['runs']);
        $this->assertSame('31000.00', $report['released_total']);
        $this->assertSame('0.00', $report['draft_total']);
    }

    public function test_v151_approval_desync_rejected(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Desync V151');
        $worker = $this->staff(StaffRole::Social, 'Worker Desync V151');
        $approvals = app(ApprovalService::class);
        $leave = $approvals->requestLeave($worker, [
            'type' => 'casual',
            'from_date' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'to_date' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'reason' => 'Family work V151',
        ]);
        $approval = ApprovalRequest::where('type', 'leave')
            ->where('requester_id', $worker->id)->first();
        $this->assertNotNull($approval);

        // Legacy desync: leave approved, mirror pending.
        DB::table('leave_requests')->where('id', $leave->id)
            ->update(['status' => 'approved']);
        try {
            $approvals->decide($om, $approval->fresh(),
                'rejected', 'No V151');
            $this->fail('Desync decision chupchap save holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already decided',
                $e->getMessage());
        }
        $this->assertSame('pending', $approval->fresh()->status);
        $this->assertSame('approved', $leave->fresh()->status);

        // Mirror decided, leave pending holeo ulta decision na.
        DB::table('leave_requests')->where('id', $leave->id)
            ->update(['status' => 'pending']);
        DB::table('approval_requests')->where('id', $approval->id)
            ->update(['status' => 'rejected']);
        try {
            $approvals->decideLeave($om, $leave->fresh(), 'approved');
            $this->fail('Mirror desync decision save holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already decided',
                $e->getMessage());
        }
        $this->assertSame('pending', $leave->fresh()->status);
    }
}
