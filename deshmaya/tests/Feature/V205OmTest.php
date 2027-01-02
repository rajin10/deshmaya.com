<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V205 OM: SQL ;:!? status, repeat check-in live gap. */
class V205OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v205_semicolon_question_task_status_sql(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM V205');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker V205');
        $blocked = Task::create([
            'title' => 'Blocked V205', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'blocked',
        ]);
        $submitted = Task::create([
            'title' => 'Submitted V205', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
        ]);
        DB::table('tasks')->where('id', $blocked->id)
            ->update(['status' => 'blocked;']);
        DB::table('tasks')->where('id', $submitted->id)
            ->update(['status' => 'submitted?']);

        $service = app(TaskService::class);
        $this->assertSame(1, $service->counts()['blocked'] ?? null);
        $this->assertSame(1, $service->counts()['submitted'] ?? null);
        $this->assertSame(1, (int) ($service->openLoadByUser()[$worker->id] ?? 0));
    }

    public function test_v205_repeat_checkin_live_minutes_skip_gap(): void
    {
        $user = $this->staff(StaffRole::SalesManager, 'Gap V205');
        Carbon::setTestNow(Carbon::parse('2027-01-02 17:30:00'));
        try {
            $session = AttendanceSession::create([
                'user_id' => $user->id,
                'work_date' => '2027-01-02',
                'check_in_at' => Carbon::parse('2027-01-02 09:00:00'),
                'check_out_at' => null,
                'status' => 'present',
            ]);
            $session->intervals()->create([
                'check_in_at' => Carbon::parse('2027-01-02 09:00:00'),
                'check_out_at' => Carbon::parse('2027-01-02 10:00:00'),
                'worked_minutes' => 60,
            ]);
            $session->intervals()->create([
                'check_in_at' => Carbon::parse('2027-01-02 17:00:00'),
            ]);

            // 09-10 (60) + 17:00-17:30 (30); majher gap kaj na.
            $this->assertSame(90,
                app(AttendanceService::class)->liveWorkedMinutes($session->fresh()));
        } finally {
            Carbon::setTestNow();
        }
    }
}
