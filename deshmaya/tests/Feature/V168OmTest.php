<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Operations\Pages\Payments;
use App\Models\AttendanceBreak;
use App\Models\AttendanceSession;
use App\Models\Payment;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\PaymentService;
use App\Services\PresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** V168 OM: payment direction, inbox picker, break merge, phantom absent. */
class V168OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v168_payment_direction_normalized(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Pay V168');
        Payment::create([
            'type' => ' Buyer ', 'direction' => ' IN ',
            'party_name' => 'Buyer V168', 'amount' => 100,
            'currency' => 'USD', 'method' => ' Bank ',
            'status' => 'pending', 'created_by' => $om->id,
        ]);
        Auth::login($om);
        $page = new Payments;
        $page->mount(app(PaymentService::class));
        $this->assertSame('in', $page->rows[0]['direction']);
        $this->assertSame('buyer', $page->rows[0]['type']);
        $this->assertSame('bank', $page->rows[0]['method']);
    }

    public function test_v168_inbox_assignable_excludes_viewer_includes_self(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Inbox V168');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer V168');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Inbox V168');
        Auth::login($om);
        $page = new Inbox;
        $page->mount(app(ConversationService::class),
            app(PresenceService::class));
        $ids = array_column($page->assignableStaff, 'id');
        $this->assertContains($om->id, $ids);
        $this->assertContains($sales->id, $ids);
        $this->assertNotContains($viewer->id, $ids);
    }

    public function test_v168_live_worked_merges_overlapping_breaks(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker Break V168');
        $session = AttendanceSession::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'check_in_at' => now()->subHours(3), 'status' => 'present',
        ]);
        // Duita overlapping 60m break: kata jabe 90m, 120m na.
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => now()->subMinutes(120),
            'ended_at' => now()->subMinutes(60),
        ]);
        AttendanceBreak::create([
            'attendance_session_id' => $session->id,
            'started_at' => now()->subMinutes(90),
            'ended_at' => now()->subMinutes(30),
        ]);
        $minutes = app(AttendanceService::class)
            ->liveWorkedMinutes($session->fresh('breaks'));
        $this->assertEqualsWithDelta(90, $minutes, 1);
    }

    public function test_v168_rejected_correction_leaves_no_phantom_absent(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Phantom V168');
        $worker = $this->staff(StaffRole::Social, 'Worker Phantom V168');
        $today = now('Asia/Dhaka')->toDateString();
        // Row nai, stale stamp: correction reject, khali
        // absent row theke jabe na.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $today,
            'check_in_at' => '', 'check_out_at' => '',
            'status' => 'absent', 'reason' => 'Stale V168',
            'expected_updated_at' => now()->subDay()->toDateTimeString(),
        ])->assertSessionHas('attendance_error');
        $this->assertSame(0, AttendanceSession::where(
            'user_id', $worker->id)->count());
    }
}
