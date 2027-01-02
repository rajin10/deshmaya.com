<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Attendance;
use App\Filament\Operations\Pages\AuditLogs;
use App\Filament\Operations\Pages\Overview;
use App\Filament\Operations\Pages\Reports;
use App\Filament\Operations\Pages\RolesControl;
use App\Models\AttendanceSession;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Models\UserPresence;
use App\Services\ActionCentreService;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\PaymentService;
use App\Services\PayrollService;
use App\Services\PresenceService;
use App\Services\QualityService;
use App\Services\ReportService;
use App\Services\SettingService;
use App\Services\TaskService;
use App\Support\QueryParam;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V189 OM: cap totals, legacy role, unread query, future cap, params. */
class V189OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function bulkStaff(int $count, string $prefix): void
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = [
                'name' => sprintf('%s %03d', $prefix, $i),
                'email' => strtolower(str_replace(' ', '-', $prefix))
                    .'-'.$i.'@v189.test',
                'password' => 'x', 'role' => 'team_member',
                'is_active' => 1, 'is_admin' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('users')->insert($rows);
    }

    protected function overview(): Overview
    {
        $page = new Overview;
        $page->mount(
            app(SettingService::class), app(PresenceService::class),
            app(AttendanceService::class), app(TaskService::class),
            app(ConversationService::class),
            app(ActionCentreService::class), app(PaymentService::class),
            app(PayrollService::class));

        return $page;
    }

    public function test_v189_overview_team_cap_exact_totals_and_label(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Team V189');
        $this->bulkStaff(203, 'Bulk V189');
        // Name order e sobar seshe — teamToday() cap-200 er baire,
        // kintu online bole presence list e age.
        $last = $this->staff(StaffRole::TeamMember, 'ZZZ Last V189');
        UserPresence::create([
            'user_id' => $last->id, 'status' => 'online',
            'last_heartbeat_at' => now(), 'last_activity_at' => now(),
        ]);
        $today = app(AttendanceService::class)->workDate();
        AttendanceSession::create([
            'user_id' => $last->id, 'work_date' => $today,
            'check_in_at' => now()->subHour(), 'status' => 'present',
            'worked_minutes' => 60,
        ]);

        $this->actingAs($om);
        $page = $this->overview();
        $this->assertSame(205, $page->teamTotal);
        $this->assertCount(200, $page->team);
        $this->assertSame(1, $page->checkedInCount);
        $member = collect($page->team)->firstWhere('name', 'ZZZ Last V189');
        $this->assertNotNull($member);
        $this->assertStringStartsWith('In ', $member['check_in_label']);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/overview.blade.php'));
        $this->assertStringContainsString(
            'Showing first 200 of {{ $teamTotal }}', $blade);
        $this->assertStringContainsString('$teamDenominator', $blade);
    }

    public function test_v189_reports_scorecard_total_no_leak(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Score V189');
        $this->bulkStaff(104, 'Score V189');

        $this->actingAs($om);
        request()->query->replace([]);
        $page = new Reports;
        $page->mount(app(ReportService::class));
        $this->assertSame(105, $page->summary['scorecard_total']);
        $this->assertCount(100, $page->summary['scorecard']);

        $worker = User::where('name', 'Score V189 001')->first();
        $summary = app(ReportService::class)
            ->summary($worker, 'monthly', now('Asia/Dhaka')->toDateString());
        $this->assertSame(1, $summary['scorecard_total']);
        $this->assertCount(1, $summary['scorecard']);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/reports.blade.php'));
        $this->assertStringContainsString(
            'Showing first 100 of {{ $summary[\'scorecard_total\'] }}',
            $blade);
    }

    public function test_v189_quality_manager_and_roles_legacy_variants(): void
    {
        $legacy = $this->staff(StaffRole::TeamMember, 'Legacy OM V189');
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => ' Operation Manager ']);
        $quality = app(QualityService::class);
        $this->assertTrue($quality->isManager($legacy->fresh()));

        DB::table('users')->where('id', $legacy->id)
            ->update(['is_active' => 0]);
        $this->assertFalse($quality->isManager($legacy->fresh()));
        DB::table('users')->where('id', $legacy->id)
            ->update(['is_active' => 1]);

        $second = $this->staff(StaffRole::OperationManager, 'OM Two V189');
        $third = $this->staff(StaffRole::TeamMember, 'OM Three V189');
        DB::table('users')->where('id', $third->id)
            ->update(['role' => 'operation-manager']);

        $this->actingAs($second);
        $page = new RolesControl;
        $page->mount();
        $row = collect($page->roles)
            ->firstWhere('value', 'operation_manager');
        $this->assertSame(3, $row['members']);
    }

    public function test_v189_latest_unread_beyond_inbox_cap(): void
    {
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Chat V189');
        $sender = $this->staff(StaffRole::TeamMember, 'Sender Chat V189');
        // 101 ta read chat age (last_message_at notun), unread ta
        // sobar seshe — inbox cap-100 er baire pore.
        for ($i = 1; $i <= 101; $i++) {
            $chat = Conversation::create([
                'type' => 'direct', 'title' => 'Read V189 '.$i,
                'created_by' => $sender->id,
                'last_message_at' => now()->subMinutes($i),
            ]);
            ConversationParticipant::create([
                'conversation_id' => $chat->id, 'user_id' => $worker->id,
                'role' => 'member', 'last_read_at' => now()->addMinute(),
            ]);
            Message::create([
                'conversation_id' => $chat->id, 'sender_id' => $sender->id,
                'body' => 'old '.$i, 'type' => 'text',
            ]);
        }
        $unread = Conversation::create([
            'type' => 'direct', 'title' => 'Unread V189',
            'created_by' => $sender->id,
            'last_message_at' => now()->subDays(2),
        ]);
        ConversationParticipant::create([
            'conversation_id' => $unread->id, 'user_id' => $worker->id,
            'role' => 'member', 'last_read_at' => null,
        ]);
        Message::create([
            'conversation_id' => $unread->id, 'sender_id' => $sender->id,
            'body' => 'unread body', 'type' => 'text',
        ]);

        $latest = app(ConversationService::class)->latestUnread($worker);
        $this->assertCount(1, $latest);
        $this->assertSame($unread->id, $latest[0]['conversation_id']);
        $this->assertSame(1, $latest[0]['unread']);
        $this->assertSame('unread body', $latest[0]['last_body']);
    }

    public function test_v189_attendance_month_future_session_excluded(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-15 10:00:00', 'Asia/Dhaka'));
        try {
            $om = $this->staff(StaffRole::OperationManager, 'OM Month V189');
            $worker = $this->staff(StaffRole::SalesManager, 'Worker Month V189');
            AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => '2027-01-14',
                'check_in_at' => '2027-01-14 03:00:00',
                'status' => 'present', 'worked_minutes' => 480,
            ]);
            AttendanceSession::create([
                'user_id' => $worker->id, 'work_date' => '2027-01-20',
                'check_in_at' => '2027-01-20 03:00:00',
                'status' => 'present', 'worked_minutes' => 480,
            ]);

            $this->actingAs($om);
            request()->query->replace([]);
            $page = new Attendance;
            $page->mount(app(AttendanceService::class));
            $row = collect($page->monthSummary)
                ->firstWhere('name', 'Worker Month V189');
            $this->assertSame(1, $row['present_days']);

            $this->actingAs($worker);
            $own = new Attendance;
            $own->mount(app(AttendanceService::class));
            $this->assertCount(1, $own->ownHistory);
            $this->assertSame('14 Jan 2027', $own->ownHistory[0]['date']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_v189_query_param_and_date_trim(): void
    {
        $this->assertSame(2, QueryParam::int(' 2 ', 1));
        $this->assertSame(-3, QueryParam::int(" -3\t", 1));
        $this->assertSame(1, QueryParam::int(' 2x ', 1));

        $om = $this->staff(StaffRole::OperationManager, 'OM Param V189');
        $this->actingAs($om);
        $date = now('Asia/Dhaka')->subDay()->toDateString();

        request()->query->replace(['date' => ' '.$date.' ']);
        $reports = new Reports;
        $reports->mount(app(ReportService::class));
        $this->assertSame($date, $reports->date);

        request()->query->replace(['date' => ' '.$date.' ']);
        $attendance = new Attendance;
        $attendance->mount(app(AttendanceService::class));
        $this->assertSame($date, $attendance->selectedDate);

        request()->query->replace(['date' => ' '.$date.' ', 'page' => ' 1 ']);
        $audit = new AuditLogs;
        $audit->mount();
        $this->assertSame($date, $audit->dateFilter);
        $this->assertSame(1, $audit->page);
    }

    public function test_v189_overview_nbsp_identity_and_money_strip(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM NBSP V189');
        $settings = app(SettingService::class);
        $settings->set('identity.om_name', "\u{00A0}\u{00A0}");
        $settings->set('identity.om_designation', " \u{00A0} ");
        $settings->flush();

        $month = now('Asia/Dhaka');
        $run = PayrollRun::create([
            'month' => $month->format('Y-n'), 'status' => ' Released ',
            'generated_by' => $om->id, 'total_net' => 1000,
        ]);
        Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $om->id,
            'basic' => 1000, 'net' => 1000, 'status' => ' Released ',
        ]);

        $this->actingAs($om);
        $page = $this->overview();
        $this->assertSame('OM NBSP V189', $page->identity['name']);
        $this->assertSame('Operation Manager', $page->identity['designation']);
        $this->assertSame('Released · '.$month->format('Y-m'),
            $page->moneyStrip['payroll_status']);
        $this->assertStringStartsWith('Released · ',
            $page->moneyStrip['own_payslip']);
    }
}
