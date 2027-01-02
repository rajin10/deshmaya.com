<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Reports;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\Task;
use App\Models\User;
use App\Models\UserPresence;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\PresenceService;
use App\Services\QualityService;
use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V192 OM: sql variant, future presence, same-second unread, NBSP param, break seconds. */
class V192OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v192_sql_status_space_and_joiner_variants_in_qa_queue(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker QA V192');
        foreach (['qa   review', "qa\u{2003}review", "submitted\u{2060}"] as $i => $status) {
            $task = Task::create([
                'title' => 'QA V192 '.$i, 'assigned_to' => $worker->id,
                'assigned_by' => $worker->id, 'status' => 'submitted',
            ]);
            DB::table('tasks')->where('id', $task->id)
                ->update(['status' => $status]);
        }

        $this->assertSame(3, app(QualityService::class)->queueCount());
    }

    public function test_v192_future_heartbeat_not_online(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Future Presence V192');
        UserPresence::create([
            'user_id' => $worker->id, 'status' => 'online',
            'last_heartbeat_at' => now()->addHours(6),
            'last_activity_at' => now()->addHours(6),
        ]);
        $presence = app(PresenceService::class);

        $this->assertSame(PresenceService::OFFLINE,
            $presence->statusFor($worker->fresh()));
        $this->assertSame(0, $presence->onlineCount());
        $this->assertNotSame('Active now',
            $presence->lastSeenLabel($worker->fresh()));
        $team = $presence->team();
        $row = $team->firstWhere('id', $worker->id);
        $this->assertSame(PresenceService::OFFLINE, $row->presence_status);
    }

    public function test_v192_same_second_message_after_read_stays_unread(): void
    {
        $a = $this->staff(StaffRole::Social, 'Sender V192');
        $b = $this->staff(StaffRole::Creative, 'Reader V192');
        $conversations = app(ConversationService::class);
        $thread = $conversations->directBetween($a, $b);
        $first = $conversations->send($a, $thread, 'First V192');
        $second = $conversations->send($a, $thread, 'Second V192');
        // Ek-i second e duita message — timestamp diye alada hoy na.
        DB::table('messages')->where('id', $second->id)
            ->update(['created_at' => $first->created_at]);

        $conversations->markRead($b, $thread,
            $first->created_at, $first->id);

        $this->assertSame(1, $conversations->unreadFor($b, $thread->fresh()));
        $this->assertSame(1, $conversations->unreadCount($b));
        $latest = $conversations->latestUnread($b);
        $this->assertContains($thread->id,
            $latest->pluck('conversation_id')->all());
    }

    public function test_v192_nbsp_padded_report_date_param(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Report V192');
        $this->actingAs($om);
        request()->query->replace([
            'date' => "\u{00A0}2026-12-15\u{00A0}",
        ]);
        $page = new Reports;
        $page->mount(app(ReportService::class));

        $this->assertSame('2026-12-15', $page->date);
    }

    public function test_v192_break_seconds_sum_before_minute_truncate(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Break V192');
        $om = $this->staff(StaffRole::OperationManager, 'OM Break V192');
        $day = Carbon::parse('2026-12-28', 'Asia/Dhaka');
        $session = AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => '2026-12-28',
            'status' => 'present',
            'check_in_at' => $day->copy()->setTime(9, 0)->utc(),
            'check_out_at' => $day->copy()->setTime(17, 0)->utc(),
        ]);
        foreach ([10, 11] as $hour) {
            AttendanceBreak::create([
                'attendance_session_id' => $session->id,
                'started_at' => $day->copy()->setTime($hour, 0)->utc(),
                'ended_at' => $day->copy()->setTime($hour, 1, 30)->utc(),
                'minutes' => 1,
            ]);
        }

        $service = app(AttendanceService::class);
        $corrected = $service->correct(
            $session, $om,
            ['check_out_at' => $day->copy()->setTime(17, 0)],
            'Verified V192');

        $this->assertNotNull($corrected,
            (string) $service->lastCorrectionError);
        $this->assertSame(3, (int) $corrected->break_minutes);
        $this->assertSame(477, (int) $corrected->worked_minutes);
    }
}
