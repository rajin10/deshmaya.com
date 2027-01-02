<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\QaReview;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\QualityService;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V161 OM: stale employee/attendance/QA form guard. */
class V161OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v161_stale_employee_form_cannot_reactivate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Emp V161');
        $worker = $this->staff(StaffRole::Social, 'Worker Emp V161');
        $stamp = StaleStamp::make($worker->fresh(), StaleStamp::EMPLOYEE);
        $worker->forceFill(['is_active' => false])->save();

        $this->actingAs($om)->post(route('employees.update', $worker->id), [
            'designation' => 'New title V161', 'is_active' => '1',
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('control_error');
        $this->assertFalse((bool) $worker->fresh()->is_active);
    }

    public function test_v161_stale_attendance_correction_keeps_checkout(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Att V161');
        $worker = $this->staff(StaffRole::Social, 'Worker Att V161');
        $session = AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(3), 'status' => 'present',
        ]);
        $stamp = StaleStamp::make($session->fresh(), StaleStamp::ATTENDANCE);
        $session->forceFill(['check_out_at' => now()->subHour()])->save();

        $result = app(AttendanceService::class)->correct(
            $session->fresh(), $om,
            ['check_in_at' => now()->subHours(4), 'check_out_at' => null],
            'Fix check-in V161', $stamp);
        $this->assertNull($result);
        $this->assertNotNull($session->fresh()->check_out_at);
    }

    public function test_v161_qa_stale_proof_stamp_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V161');
        $worker = $this->staff(StaffRole::Social, 'Worker QA V161');
        $task = Task::create(['title' => 'V161 qa task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal',
            'submitted_at' => now()]);
        try {
            app(QualityService::class)->review($om, $task, 'approved', 5,
                [], null, 'Ok V161', now()->subHour()->toDateTimeString());
            $this->fail('Stale proof review should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Proof changed', $e->getMessage());
        }
        $this->assertSame(0, QaReview::count());
    }
}
