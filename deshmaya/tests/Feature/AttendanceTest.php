<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\User;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 4: attendance check-in/out, breaks, hours. Written, not run in Step 4. */
class AttendanceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function staffUser(StaffRole $role = StaffRole::ContentLead): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function setDhakaTime(string $time): void
    {
        // 28 Dec 2026 is a Monday (not the default Friday weekly off).
        Carbon::setTestNow(Carbon::parse('2026-12-28 '.$time, 'Asia/Dhaka'));
    }

    public function test_check_in_is_idempotent_and_marks_late(): void
    {
        $this->setDhakaTime('09:30:00'); // shift 09:00 + 15m grace
        $user = $this->staffUser();

        $this->actingAs($user)->postJson(route('attendance.check-in'))
            ->assertOk()
            ->assertJsonPath('status', 'late')
            ->assertJsonPath('late_minutes', 30)
            ->assertJsonPath('work_date', '2026-12-28');

        $this->setDhakaTime('10:00:00');
        $this->actingAs($user)->postJson(route('attendance.check-in'))->assertOk();

        $this->assertDatabaseCount('attendance_sessions', 1);
        $session = AttendanceSession::first();
        $this->assertSame(30, $session->late_minutes);
    }

    public function test_team_dashboard_attendance_forms_update_state_and_show_feedback(): void
    {
        $this->setDhakaTime('09:00:00');
        $user = $this->staffUser(StaffRole::TeamMember);

        $this->actingAs($user)->get('/team')
            ->assertOk()
            ->assertSee('aria-label="Check in"', false);

        $this->actingAs($user)->from('/team')->post(route('attendance.check-in'))
            ->assertRedirect('/team')
            ->assertSessionHas('attendance_status');

        $this->actingAs($user)->get('/team')
            ->assertOk()
            ->assertSee('Checked in', false)
            ->assertSee('aria-label="Check out"', false);

        $this->setDhakaTime('18:00:00');
        $this->actingAs($user)->from('/team')->post(route('attendance.check-out'))
            ->assertRedirect('/team')
            ->assertSessionHas('attendance_status');

        $this->actingAs($user)->get('/team')
            ->assertOk()
            ->assertSee('Checked out', false)
            ->assertSee('aria-label="Check in"', false)
            ->assertDontSee('aria-label="Checked out"', false);

        $session = AttendanceSession::where('user_id', $user->id)->firstOrFail();
        $this->assertNotNull($session->check_out_at);
    }

    public function test_multiple_daily_intervals_aggregate_and_appear_in_manager_report(): void
    {
        $user = $this->staffUser(StaffRole::TeamMember);
        $om = $this->staffUser(StaffRole::OperationManager);

        $this->setDhakaTime('09:00:00');
        $this->actingAs($user)->postJson(route('attendance.check-in'))->assertOk();

        $this->setDhakaTime('12:00:00');
        $this->actingAs($user)->postJson(route('attendance.check-out'))->assertOk();
        $this->actingAs($user)->get('/team')->assertOk()
            ->assertSee('aria-label="Check in"', false)
            ->assertDontSee('aria-label="Checked out"', false);

        $this->setDhakaTime('13:00:00');
        $this->actingAs($user)->postJson(route('attendance.check-in'))->assertOk();
        $this->setDhakaTime('14:00:00');
        $this->actingAs($user)->postJson(route('attendance.break.start'))->assertOk();
        $this->setDhakaTime('14:30:00');
        $this->actingAs($user)->postJson(route('attendance.break.end'))->assertOk();
        $this->setDhakaTime('18:00:00');
        $this->actingAs($user)->postJson(route('attendance.check-out'))->assertOk();

        $session = AttendanceSession::with('intervals')
            ->where('user_id', $user->id)->firstOrFail();
        $this->assertCount(2, $session->intervals);
        $this->assertSame(450, (int) $session->worked_minutes);
        $this->assertSame(30, (int) $session->break_minutes);
        $this->assertSame('09:00', $session->check_in_at->copy()
            ->setTimezone('Asia/Dhaka')->format('H:i'));
        $this->assertSame('18:00', $session->check_out_at->copy()
            ->setTimezone('Asia/Dhaka')->format('H:i'));
        $this->assertDatabaseCount('attendance_intervals', 2);

        $this->actingAs($om)->get('/operations/attendance?date=2026-12-28')
            ->assertOk()
            ->assertSee('2 sessions')
            ->assertSee('9:00 AM')
            ->assertSee('12:00 PM')
            ->assertSee('1:00 PM')
            ->assertSee('6:00 PM');
    }

    public function test_check_out_worked_minutes_minus_break_and_overtime(): void
    {
        $user = $this->staffUser();
        $attendance = app(AttendanceService::class);

        $this->setDhakaTime('09:30:00');
        $attendance->checkIn($user);

        $this->setDhakaTime('13:00:00');
        $attendance->startBreak($user);

        $this->setDhakaTime('14:00:00');
        $attendance->endBreak($user);

        $this->setDhakaTime('18:30:00');
        $session = $attendance->checkOut($user);

        // 9h span - 1h break = 480 worked; 30m past 18:00 shift end.
        $this->assertSame(480, $session->worked_minutes);
        $this->assertSame(60, $session->break_minutes);
        $this->assertSame(30, $session->overtime_minutes);
    }

    public function test_on_time_check_in_is_present(): void
    {
        $this->setDhakaTime('09:10:00'); // inside grace
        $user = $this->staffUser();

        $session = app(AttendanceService::class)->checkIn($user);

        $this->assertSame('present', $session->status);
        $this->assertSame(0, $session->late_minutes);
    }

    public function test_om_correction_requires_reason_and_writes_audit(): void
    {
        $this->setDhakaTime('09:30:00');
        $user = $this->staffUser();
        $om = $this->staffUser(StaffRole::OperationManager);
        $attendance = app(AttendanceService::class);
        $session = $attendance->checkIn($user);

        $this->assertNull($attendance->correct($session, $om, ['status' => 'present'], ''));

        $corrected = $attendance->correct($session, $om,
            ['check_in_at' => Carbon::parse('2026-12-28 09:05:00', 'Asia/Dhaka')],
            'Verified arrival time');

        $this->assertSame('present', $corrected->status);
        $this->assertSame(0, $corrected->late_minutes);
        $this->assertSame($om->id, $corrected->corrected_by);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'attendance.corrected',
            'actor_id' => $om->id,
            'reason' => 'Verified arrival time',
        ]);
    }

    public function test_unauthenticated_attendance_is_blocked(): void
    {
        $this->postJson(route('attendance.check-in'))->assertUnauthorized();
        $this->assertDatabaseCount('attendance_sessions', 0);
    }

    public function test_hours_totals_over_range(): void
    {
        $user = $this->staffUser();
        AttendanceSession::create([
            'user_id' => $user->id, 'work_date' => '2026-12-27',
            'status' => 'present', 'worked_minutes' => 480,
            'break_minutes' => 60, 'overtime_minutes' => 0, 'late_minutes' => 0,
        ]);
        AttendanceSession::create([
            'user_id' => $user->id, 'work_date' => '2026-12-28',
            'status' => 'late', 'worked_minutes' => 510,
            'break_minutes' => 30, 'overtime_minutes' => 30, 'late_minutes' => 20,
        ]);
        AttendanceSession::create([
            'user_id' => $user->id, 'work_date' => '2026-12-29',
            'status' => 'leave', 'worked_minutes' => 0,
            'break_minutes' => 0, 'overtime_minutes' => 0, 'late_minutes' => 0,
        ]);

        $totals = app(AttendanceService::class)
            ->hoursFor($user, '2026-12-27', '2026-12-29');

        $this->assertSame(990, $totals['worked_minutes']);
        $this->assertSame(90, $totals['break_minutes']);
        $this->assertSame(30, $totals['overtime_minutes']);
        $this->assertSame(1, $totals['late_days']);
        $this->assertSame(2, $totals['present_days']);
        $this->assertSame(1, $totals['leave_days']);
    }

    public function test_v118_correction_checkout_closes_open_break(): void
    {
        $this->setDhakaTime('09:00:00');
        $user = $this->staffUser();
        $om = $this->staffUser(StaffRole::OperationManager);
        $attendance = app(AttendanceService::class);
        $session = $attendance->checkIn($user);

        $this->setDhakaTime('13:00:00');
        $attendance->startBreak($user);
        $this->assertNotNull($session->fresh()->openBreak());

        $corrected = $attendance->correct($session->fresh(), $om,
            ['check_out_at' => Carbon::parse('2026-12-28 18:00:00', 'Asia/Dhaka')],
            'Forgot checkout');

        $break = $corrected->breaks->first();
        $this->assertNotNull($break->ended_at);
        $this->assertSame('18:00', $break->ended_at->copy()
            ->setTimezone('Asia/Dhaka')->format('H:i'));
        $this->assertSame(300, (int) $break->minutes);
        // 09:00-18:00 = 540, break 300, worked 240.
        $this->assertSame(240, (int) $corrected->worked_minutes);
    }

    public function test_v118_past_date_no_checkout_worked_zero_today_live(): void
    {
        $this->setDhakaTime('12:00:00');
        $user = $this->staffUser();
        $om = $this->staffUser(StaffRole::OperationManager);
        $attendance = app(AttendanceService::class);

        // Gotokal check-in, check-out nai: correction e aj
        // porjonto live span save hobe na.
        $past = AttendanceSession::create([
            'user_id' => $user->id, 'work_date' => '2026-12-27',
            'check_in_at' => Carbon::parse('2026-12-27 09:00:00', 'Asia/Dhaka')
                ->utc()->format('Y-m-d H:i:s'),
            'status' => 'present', 'worked_minutes' => 0,
        ]);
        $correctedPast = $attendance->correct($past, $om,
            ['note' => 'Checked'], 'Review');
        $this->assertSame(0, (int) $correctedPast->worked_minutes);

        // Ajker khola session e live worked thakbe (onno
        // user, karon gotokal er khola session check-in atkay).
        $todayUser = $this->staffUser(StaffRole::Creative);
        $this->setDhakaTime('09:00:00');
        $today = $attendance->checkIn($todayUser);
        $this->setDhakaTime('12:00:00');
        $correctedToday = $attendance->correct($today->fresh(), $om,
            ['note' => 'Checked'], 'Review');
        $this->assertSame(180, (int) $correctedToday->worked_minutes);
    }
}
