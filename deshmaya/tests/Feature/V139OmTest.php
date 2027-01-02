<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V139: OM/shared A-Z recheck. */
class V139OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role): User
    {
        // One shared hash, OmSharedImprovementsTest pattern.
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create(['password' => $passwordHash]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function om(): User
    {
        return $this->staff(StaffRole::OperationManager);
    }

    public function test_v139_employee_edit_bangla_digit_phone_saves_ascii(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Create/profile e normalize hoto, edit e reject hoto.
        $this->actingAs($om)->post(route('employees.update', $worker), [
            'phone' => '০১৭১২৩৪৫৬৭৮',
        ])->assertSessionHas('control_status');
        $this->assertSame('01712345678', $worker->fresh()->phone);
    }

    public function test_v139_non_admin_om_cannot_reactivate_admin_or_change_admin_sidebar(): void
    {
        $om = $this->om();
        $admin = $this->staff(StaffRole::OperationManager);
        $admin->forceFill(['is_admin' => true, 'is_active' => false])->save();

        // Admin bondho thakle non-admin OM abar active na.
        $this->actingAs($om)->post(route('employees.update', $admin), [
            'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertFalse((bool) $admin->fresh()->is_active);

        // Admin er sidebar o non-admin OM lukate parbe na.
        $this->actingAs($om)->post(route('dashboard-options.update', $admin), [
            'sidebar' => ['money' => []],
        ])->assertSessionHas('control_error');
        $this->assertEmpty($admin->fresh()->dashboard_options);

        // V146/V147: OM/admin sob menu dekhe — admin nijeo
        // dormant sidebar override save korte parbe na
        // (demote hole hothat lagto). Reset cholbe.
        $adminTwo = $this->staff(StaffRole::OperationManager);
        $adminTwo->forceFill(['is_admin' => true])->save();
        $this->actingAs($adminTwo)->post(route('dashboard-options.update', $admin), [
            'sidebar' => ['money' => []],
        ])->assertSessionHas('control_error');
        $this->assertEmpty($admin->fresh()->dashboard_options);
        $this->post(route('dashboard-options.update', $admin), [
            'reset' => 1,
        ])->assertSessionHas('control_status');
    }

    public function test_v139_attendance_deleted_user_correction_and_role_removed_check_in_blocked(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $worker->delete();

        // Soft-deleted id te correction row banbe na.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'status' => 'present',
            'reason' => 'Fix attendance',
        ])->assertSessionHasErrors('user_id');
        $this->assertDatabaseMissing('attendance_sessions', [
            'user_id' => $worker->id,
        ]);

        // Role sorano user check-in korte parbe na.
        $gone = $this->staff(StaffRole::Social);
        $gone->forceFill(['role' => null])->save();
        $this->actingAs($gone)->post(route('attendance.check-in'))
            ->assertSessionHas('attendance_error',
                'Your role was removed. Ask Operation Manager.');
        $this->assertDatabaseMissing('attendance_sessions', [
            'user_id' => $gone->id,
        ]);
    }

    public function test_v139_invisible_only_titles_and_reasons_rejected(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        // U+202E TrimStrings kate na, TextGuard visible dhore.
        $invisible = "\u{202E}";

        $this->actingAs($om)->post(route('conversations.broadcast'), [
            'audience' => 'all', 'title' => $invisible,
            'body' => 'Hello team',
        ])->assertSessionHasErrors('title');
        $this->assertSame(0, Conversation::count());

        $conversation = Conversation::create([
            'type' => 'team', 'created_by' => $om->id,
        ]);
        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $om->id, 'body' => 'Do this', 'type' => 'text',
        ]);
        $this->actingAs($om)->post(route('messages.convert-to-task', $message), [
            'assigned_to' => $worker->id, 'title' => $invisible,
        ])->assertSessionHasErrors('title');

        $this->actingAs($worker)->post(route('leave-requests.store'), [
            'from_date' => now('Asia/Dhaka')->addDay()->toDateString(),
            'reason' => $invisible,
        ])->assertSessionHasErrors('reason');
        $this->assertDatabaseCount('leave_requests', 0);

        $this->actingAs($worker)->post(route('approvals.store'), [
            'type' => 'other', 'title' => 'Need decision',
            'details' => $invisible,
        ])->assertSessionHasErrors('details');

        $this->actingAs($om)->post(route('payments.store'), [
            'type' => 'expense', 'direction' => 'out',
            'party_name' => 'Shop', 'amount' => 10,
            'reference' => $invisible,
        ])->assertSessionHasErrors('reference');
        $this->assertDatabaseCount('payments', 0);
    }
}
