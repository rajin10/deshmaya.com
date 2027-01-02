<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\LeaveRequest;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V174 OM: check-in atomic, leave marking lock, SOP stamp/toggle/dedupe. */
class V174OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v174_checkin_twice_on_absent_row_keeps_first_and_one_audit(): void
    {
        $worker = $this->staff(StaffRole::Creative, 'Worker Checkin V174');
        $today = now('Asia/Dhaka')->toDateString();
        AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => AttendanceSession::ABSENT,
        ]);
        $this->travelTo(Carbon::parse($today.' 09:05', 'Asia/Dhaka'));
        $first = app(AttendanceService::class)->checkIn($worker);
        $this->assertNotNull($first?->check_in_at);

        // Pore abar check-in: prothom time-i thakbe, audit ekta.
        $this->travel(10)->minutes();
        $second = app(AttendanceService::class)->checkIn($worker);
        $this->assertSame(
            $first->check_in_at->toDateTimeString(),
            $second->check_in_at->toDateTimeString());
        $this->assertSame(1, AttendanceSession::where(
            'user_id', $worker->id)->count());
        $this->assertSame(1, AuditLog::where(
            'action', 'attendance.checked_in')->count());
    }

    public function test_v174_leave_approve_after_checkin_keeps_present_and_note(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Leave V174');
        $worker = $this->staff(StaffRole::Creative, 'Worker Leave V174');
        $today = now('Asia/Dhaka')->toDateString();
        $this->travelTo(Carbon::parse($today.' 09:05', 'Asia/Dhaka'));
        $session = app(AttendanceService::class)->checkIn($worker);
        $this->assertNotNull($session?->check_in_at);
        $statusBefore = $session->status;

        $leave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $today, 'to_date' => $today,
            'reason' => 'Family V174', 'status' => 'pending',
        ]);
        app(ApprovalService::class)->decideLeave($om, $leave, 'approved');

        $fresh = $session->fresh();
        $this->assertSame($statusBefore, $fresh->status);
        $this->assertSame(
            $session->check_in_at->toDateTimeString(),
            $fresh->check_in_at->toDateTimeString());
        $this->assertStringContainsString(
            'Leave approved #'.$leave->id.' (checked in)',
            (string) $fresh->note);
    }

    public function test_v174_sop_stale_edit_rejected_fresh_edit_works(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM SOP Stamp V174');
        $template = TaskTemplate::create([
            'name' => 'SOP Stamp V174', 'brief' => 'Brief',
            'checklist' => ['One'], 'assets' => [], 'is_active' => true,
        ]);
        $oldStamp = $template->updated_at->toDateTimeString();
        // Onno OM edit kore fello — updated_at sore gelo.
        $template->forceFill([
            'name' => 'Other OM edit V174',
            'updated_at' => $template->updated_at->copy()->addMinutes(2),
        ])->saveQuietly();

        $this->actingAs($om)->post(
            route('sop.templates.update', $template->id), [
                'name' => 'Stale overwrite V174',
                'expected_updated_at' => $oldStamp,
            ])->assertSessionHas('control_error');
        $this->assertSame('Other OM edit V174', $template->fresh()->name);

        // Fresh stamp diye edit cholbe.
        $this->post(route('sop.templates.update', $template->id), [
            'name' => 'Fresh edit V174',
            'expected_updated_at' => $template->fresh()
                ->updated_at->toDateTimeString(),
        ])->assertSessionHas('control_status');
        $this->assertSame('Fresh edit V174', $template->fresh()->name);

        // Stamp chara purono form ager motoi cholbe.
        $this->post(route('sop.templates.update', $template->id), [
            'name' => 'No stamp edit V174',
        ])->assertSessionHas('control_status');
        $this->assertSame('No stamp edit V174', $template->fresh()->name);
    }

    public function test_v174_sop_toggle_malformed_rejected_zero_works(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM SOP Toggle V174');
        $template = TaskTemplate::create([
            'name' => 'SOP Toggle V174', 'checklist' => [],
            'assets' => [], 'is_active' => true,
        ]);

        $this->actingAs($om)->post(
            route('sop.templates.toggle', $template->id),
            ['is_active' => 'banana'])
            ->assertSessionHasErrors('is_active');
        $this->assertTrue((bool) $template->fresh()->is_active);

        $this->post(route('sop.templates.toggle', $template->id),
            ['is_active' => ['x']])
            ->assertSessionHasErrors('is_active');
        $this->assertTrue((bool) $template->fresh()->is_active);

        // '0' diye off, na pathale toggle diye on.
        $this->post(route('sop.templates.toggle', $template->id),
            ['is_active' => '0'])->assertSessionHas('control_status');
        $this->assertFalse((bool) $template->fresh()->is_active);
        $this->post(route('sop.templates.toggle', $template->id))
            ->assertSessionHas('control_status');
        $this->assertTrue((bool) $template->fresh()->is_active);
    }

    public function test_v174_sop_template_double_submit_one_row(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM SOP Dedupe V174');
        $payload = [
            'name' => 'SOP Dedupe V174', 'brief' => 'Brief',
            'checklist' => "One\nTwo", 'assets' => 'Logo',
        ];
        $this->actingAs($om)->post(route('sop.templates.store'), $payload)
            ->assertSessionHas('control_status');
        $this->post(route('sop.templates.store'), $payload)
            ->assertSessionHas('control_status');

        $this->assertSame(1, TaskTemplate::where(
            'name', 'SOP Dedupe V174')->count());
        $this->assertSame(1, AuditLog::where(
            'action', 'sop_template.created')->count());
    }
}
