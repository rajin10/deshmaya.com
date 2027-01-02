<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Advances;
use App\Filament\Operations\Pages\Broadcast;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Filament\Operations\Pages\DashboardOptions;
use App\Filament\Operations\Pages\MyTasks;
use App\Filament\Operations\Pages\Payments;
use App\Filament\Operations\Pages\SalaryPayroll;
use App\Filament\Operations\Pages\TaskBoard;
use App\Models\ApprovalRequest;
use App\Models\AttendanceSession;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\DailyUpdate;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\QuoteRequest;
use App\Models\SalaryAdvance;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ActionCentreService;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\DailyUpdateService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use App\Services\ReportService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V147 OM: legacy status UI/queue/report, picker, thread, attendance admin, options. */
class V147OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function admin(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => null, 'is_admin' => true,
            'is_active' => true])->save();

        return $user;
    }

    public function test_v147_money_ui_legacy_status_actions(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Money V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Money V147');
        $payment = Payment::create([
            'type' => 'other', 'direction' => 'out',
            'party_name' => 'Party V147', 'amount' => 1000,
            'currency' => 'BDT', 'method' => 'cash',
            'status' => 'pending', 'created_by' => $om->id,
        ]);
        DB::table('payments')->where('id', $payment->id)
            ->update(['status' => ' Pending ']);
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'approved', 'total_net' => 30000,
        ]);
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['status' => ' Approved ']);
        $slip = Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $worker->id,
            'basic' => 30000, 'net' => 30000, 'status' => 'held',
        ]);
        DB::table('payslips')->where('id', $slip->id)
            ->update(['status' => ' Held ']);
        $advance = SalaryAdvance::create([
            'user_id' => $worker->id, 'amount' => 2000,
            'given_at' => now(), 'status' => 'outstanding',
            'created_by' => $om->id,
        ]);
        DB::table('salary_advances')->where('id', $advance->id)
            ->update(['status' => ' Outstanding ']);

        $this->actingAs($om);
        $payments = new Payments;
        $payments->mount(app(PaymentService::class));
        $this->assertSame('pending', $payments->rows[0]['status']);

        $salary = new SalaryPayroll;
        $salary->mount(app(PayrollService::class));
        $this->assertSame('approved', $salary->runs[0]['status']);
        $this->assertSame('held', $salary->runs[0]['payslips'][0]['status']);
        $this->assertSame('approved',
            $salary->runs[0]['payslips'][0]['run_status']);

        $advances = new Advances;
        $advances->mount(app(PayrollService::class));
        $row = collect($advances->rows)->firstWhere('id', $advance->id);
        $this->assertTrue($row['can_act']);
        $this->assertSame('outstanding', $row['status']);
    }

    public function test_v147_action_centre_legacy_queues(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Action V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Action V147');
        $approval = ApprovalRequest::create([
            'type' => 'leave', 'title' => 'Leave V147',
            'requester_id' => $worker->id, 'status' => 'pending',
        ]);
        DB::table('approval_requests')->where('id', $approval->id)
            ->update(['status' => ' Pending ']);
        $intake = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'Intake V147',
            'status' => 'new', 'priority' => 'normal',
            'created_by' => $om->id,
        ]);
        DB::table('work_intake_items')->where('id', $intake->id)
            ->update(['status' => ' Organised ']);
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'draft', 'total_net' => 1000,
        ]);
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['status' => ' Draft ']);

        $result = app(ActionCentreService::class)->forUser($om);
        $types = $result['items']->pluck('type')->all();
        $this->assertContains('approval', $types);
        $this->assertContains('intake', $types);
        $this->assertContains('payroll_draft', $types);
        $intakeItem = $result['items']->firstWhere('type', 'intake');
        $this->assertStringStartsWith('Assign intake:', $intakeItem['title']);

        $own = app(ActionCentreService::class)->forUser($worker);
        $this->assertSame(1, $own['counts']['approval'] ?? 0);
    }

    public function test_v147_legacy_team_task_broadcast_thread_not_duplicated(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Thread V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Thread V147');
        $team = Conversation::create(['type' => 'team',
            'title' => 'Team Channel', 'created_by' => $om->id]);
        DB::table('conversations')->where('id', $team->id)
            ->update(['type' => ' Team ']);
        $task = Task::create([
            'title' => 'Thread task V147', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new',
            'priority' => 'normal',
        ]);
        $taskThread = Conversation::create(['type' => 'task',
            'task_id' => $task->id, 'created_by' => $om->id]);
        DB::table('conversations')->where('id', $taskThread->id)
            ->update(['type' => ' Task ']);
        $broadcast = Conversation::create(['type' => 'broadcast',
            'title' => 'News V147', 'created_by' => $om->id]);
        DB::table('conversations')->where('id', $broadcast->id)
            ->update(['type' => ' Broadcast ']);
        foreach ([$om, $worker] as $person) {
            ConversationParticipant::create([
                'conversation_id' => $broadcast->id,
                'user_id' => $person->id, 'role' => 'member',
            ]);
        }
        $observer = $this->staff(StaffRole::Creative, 'Observer V147');
        $obsRow = ConversationParticipant::create([
            'conversation_id' => $broadcast->id,
            'user_id' => $observer->id, 'role' => 'observer',
        ]);
        DB::table('conversation_participants')->where('id', $obsRow->id)
            ->update(['role' => ' Observer ']);

        $conversations = app(ConversationService::class);
        $this->assertSame($team->id, $conversations->teamChannel($om)->id);
        $this->assertSame($taskThread->id,
            $conversations->ensureTaskThread($task)->id);
        $this->assertSame(1, Conversation::whereRaw(
            "LOWER(TRIM(type)) = 'team'")->count());

        $this->actingAs($om);
        $page = new Broadcast;
        $page->mount($conversations);
        $this->assertContains($broadcast->id,
            array_column($page->recent, 'id'));
        $recent = collect($page->recent)->firstWhere('id', $broadcast->id);
        // Sudhu worker recipient; observer receipt e na.
        $this->assertSame(1, $recent['total']);
    }

    public function test_v147_report_legacy_status_totals(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Report V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Report V147');
        $today = now('Asia/Dhaka')->toDateString();
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'present',
        ]);
        DB::table('attendance_sessions')->where('id', $session->id)
            ->update(['status' => ' Present ']);
        $task = Task::create([
            'title' => 'Report task V147', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'approved',
            'priority' => 'normal', 'completed_at' => now(),
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => ' Approved ']);
        $update = DailyUpdate::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'submitted', 'plan' => 'Plan V147',
        ]);
        DB::table('daily_updates')->where('id', $update->id)
            ->update(['status' => ' Submitted ']);
        $intake = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'Report intake V147',
            'status' => 'new', 'priority' => 'normal',
            'created_by' => $om->id,
        ]);
        DB::table('work_intake_items')->where('id', $intake->id)
            ->update(['status' => ' New ']);
        $quote = QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Report Co V147',
            'email' => 'report147@example.com', 'country' => 'Canada',
            'product_name' => 'Mango', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new',
        ]);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => ' New ']);
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'released', 'total_net' => 12345,
        ]);
        DB::table('payroll_runs')->where('id', $run->id)->update([
            'status' => ' Released ',
            'month' => ' '.now('Asia/Dhaka')->format('Y-m'),
        ]);

        $report = app(ReportService::class)->summary($om, 'monthly');
        $this->assertSame(1, $report['attendance']['present_days']);
        $this->assertSame(1, $report['tasks']['done']);
        $this->assertSame(1, $report['daily_updates']['submitted']);
        $this->assertSame(1, $report['intake']['intake_open']);
        $this->assertSame(1, $report['intake']['quotes_new']);
        $this->assertSame('12345.00', $report['payroll']['released_total']);
    }

    public function test_v147_task_board_picker_and_legacy_column(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Board V147');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Board V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Board V147');
        $invalid = $this->staff(StaffRole::Creative, 'Invalid Board V147');
        DB::table('users')->where('id', $invalid->id)
            ->update(['role' => 'legacy_x']);
        $admin = $this->admin('Admin Board V147');
        $task = Task::create([
            'title' => 'Legacy board V147', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => ' In_Progress ']);
        $cancelled = Task::create([
            'title' => 'Cancelled V147', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'cancelled',
            'priority' => 'normal',
        ]);
        DB::table('tasks')->where('id', $cancelled->id)
            ->update(['status' => ' Cancelled ']);

        $this->actingAs($om);
        $page = new TaskBoard;
        $page->mount(app(TaskService::class));
        $people = collect($page->people)->keyBy('id');
        $this->assertTrue($people[$worker->id]['assignable']);
        $this->assertTrue($people[$admin->id]['assignable']);
        $this->assertFalse($people[$viewer->id]['assignable']);
        $this->assertFalse($people[$invalid->id]['assignable']);
        $this->assertSame(1, $page->taskTotal);
        $column = collect($page->columns)
            ->firstWhere('status', 'in_progress');
        $this->assertCount(1, $column['tasks']);
        $this->assertSame('in_progress', $column['tasks'][0]['status']);
    }

    public function test_v147_my_tasks_and_daily_legacy_status(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Daily V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Daily V147');
        $task = Task::create([
            'title' => 'Legacy my task V147',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'new', 'priority' => 'normal',
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => ' New ']);
        $today = now('Asia/Dhaka')->toDateString();
        $update = DailyUpdate::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'submitted', 'plan' => 'Plan V147',
            'done' => 'Done V147',
        ]);
        DB::table('daily_updates')->where('id', $update->id)
            ->update(['status' => ' Submitted ']);

        $this->actingAs($worker);
        $myTasks = new MyTasks;
        $myTasks->mount(app(TaskService::class),
            app(ConversationService::class));
        $row = collect($myTasks->tasks)->firstWhere('id', $task->id);
        $this->assertSame('new', $row['status']);
        $this->assertSame('New', $row['status_label']);

        $this->actingAs($om);
        $daily = new DailyUpdates;
        $daily->mount(app(DailyUpdateService::class));
        $teamRow = collect($daily->team)
            ->firstWhere('name', 'Worker Daily V147');
        $this->assertNotNull($teamRow);
        $this->assertSame('submitted', $teamRow['update']['status']);
    }

    public function test_v147_attendance_admin_and_legacy_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'Asia/Dhaka'));
        $om = $this->staff(StaffRole::OperationManager, 'Manager Att V147');
        $admin = $this->admin('Admin Att V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V147');
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'status' => 'present',
        ]);
        DB::table('attendance_sessions')->where('id', $session->id)
            ->update(['status' => ' Present ']);

        $attendance = app(AttendanceService::class);
        $teamIds = $attendance->teamToday()->pluck('id')->all();
        $this->assertContains($admin->id, $teamIds);
        // OM + admin missing (worker present session, check-in
        // chara seo missing count e — session ache kintu
        // check_in_at nai, tai worker o missing).
        $this->assertGreaterThanOrEqual(2,
            $attendance->missingCheckInCount());
        $hours = $attendance->hoursFor($worker, '2026-12-01', '2026-12-31');
        $this->assertSame(1, $hours['present_days']);
    }

    public function test_v147_dashboard_options_admin_dormant_override(): void
    {
        $admin = $this->admin('Admin Options V147');
        $worker = $this->staff(StaffRole::Social, 'Worker Options V147');
        $adminWithRole = $this->staff(StaffRole::Social, 'Admin Role V147');
        $adminWithRole->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->post(
            route('dashboard-options.update', $adminWithRole), [
                'sidebar' => ['money' => []],
            ])->assertSessionHas('control_error');
        $this->assertEmpty($adminWithRole->fresh()->dashboard_options);

        $this->post(route('dashboard-options.update', $adminWithRole),
            ['reset' => 1])->assertSessionHas('control_status');
        $this->post(route('dashboard-options.update', $worker), [
            'sidebar' => ['money' => []],
        ])->assertSessionHas('control_status');

        $page = new DashboardOptions;
        $page->mount();
        $ids = array_column($page->users, 'id');
        $this->assertContains($worker->id, $ids);
        $this->assertNotContains($adminWithRole->id, $ids);
    }
}
