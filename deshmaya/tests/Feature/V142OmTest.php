<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\DailyUpdate;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V142 OM/shared: viewer read-only, invalid role, safe confirms. */
class V142OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name = 'Staff V142'): User
    {
        static $passwordHash = null;
        $passwordHash ??= Hash::make('secret-password');
        $user = User::factory()->create([
            'name' => $name, 'password' => $passwordHash,
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v142_viewer_direct_write_blocked_profile_allowed(): void
    {
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer V142');

        $this->actingAs($viewer)->post(route('attendance.check-in'))
            ->assertSessionHas('attendance_error', 'Viewer account is read-only.');
        $this->assertSame(0, AttendanceSession::count());

        $this->post(route('daily-updates.store'), [
            'plan' => 'Plan', 'done' => 'Done',
            'blockers' => 'None', 'tomorrow' => 'Next',
        ])->assertSessionHas('daily_error', 'Viewer account is read-only.');
        $this->assertSame(0, DailyUpdate::count());

        // Nijer profile ekhono bodlano jabe.
        $this->post(route('profile.update'), [
            'name' => 'Viewer Renamed V142',
            'phone' => '01712345678',
        ]);
        $this->assertSame('Viewer Renamed V142', $viewer->fresh()->name);
    }

    public function test_v142_invalid_role_inbox_and_staff_list_safe(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V142');
        $legacy = $this->staff(StaffRole::Social, 'Legacy V142');
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => 'legacy_role']);

        $ids = app(ConversationService::class)->staffUsers()
            ->pluck('id')->all();
        $this->assertContains($om->id, $ids);
        $this->assertNotContains($legacy->id, $ids);
        $this->assertFalse(app(ConversationService::class)
            ->isActiveStaff($legacy->fresh()));

        $this->actingAs($om)->get('/operations/inbox')->assertOk()
            ->assertDontSee('Legacy V142');
    }

    public function test_v142_broadcast_and_dashboard_options_need_choice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Choice V142');
        $worker = $this->staff(StaffRole::Social, 'Worker Choice V142');

        $this->actingAs($om)->get('/operations/broadcast')->assertOk()
            ->assertSee('Choose audience…')
            ->assertSee('Send broadcast to ALL staff?', false)
            ->assertDontSee("Send broadcast to selected people?'", false);

        $this->get('/operations/dashboard-options')->assertOk()
            ->assertSee('Choose person…')
            ->assertDontSee('Editing:');
        $this->get('/operations/dashboard-options?user='.$worker->id)
            ->assertOk()->assertSee('Editing: Worker Choice V142')
            ->assertSee('Save menu options for Worker Choice V142?', false);
    }

    public function test_v142_salary_form_prefills_and_confirms(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Salary V142');
        $worker = $this->staff(StaffRole::Social, 'Worker Salary V142');
        app(PayrollService::class)->saveStructure($om, $worker, [
            'basic' => 30000, 'allowances_total' => 5000,
            'mode' => 'fixed',
        ]);

        $this->actingAs($om)->get('/operations/salary-payroll')->assertOk()
            ->assertSee('data-basic="30000.00"', false)
            ->assertSee('data-allowances="5000.00"', false)
            ->assertSee('Save salary for ', false);
    }

    public function test_v142_role_removed_sync_login_and_old_session_clear(): void
    {
        $user = $this->staff(StaffRole::Social, 'Removed V142');
        $user->forceFill(['role' => null])->save();

        $this->post('/sync', [
            'email' => $user->email, 'password' => 'secret-password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->actingAs($user)->get('/sync')->assertRedirect('/sync')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
