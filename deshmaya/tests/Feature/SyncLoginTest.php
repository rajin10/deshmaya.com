<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_page_shows_desh_maya_login(): void
    {
        $this->get('/sync')
            ->assertOk()
            ->assertSee('Desh Maya')
            ->assertSee('Welcome back')
            ->assertSee('Enter your email address')
            ->assertSee('Enter your password')
            ->assertSee('Continue with Google')
            ->assertSee('font-family:Arial,"Segoe UI",Roboto,Helvetica,sans-serif', false)
            ->assertDontSee('font-family:Inter', false)
            ->assertDontSee('Inspireca');
    }

    public function test_each_role_is_redirected_to_own_dashboard(): void
    {
        $map = [
            StaffRole::OperationManager->value => '/operations',
            StaffRole::SalesManager->value => '/sales',
            StaffRole::BusinessDevelopment->value => '/business-development',
            StaffRole::QualityExport->value => '/quality-export',
            StaffRole::TeamMember->value => '/team',
            StaffRole::ContentLead->value => '/operations',
        ];

        foreach ($map as $role => $path) {
            $user = User::factory()->create(['password' => 'Sync!Pass2026']);
            $user->forceFill(['role' => StaffRole::from($role)])->save();

            $this->post('/sync', ['email' => $user->email, 'password' => 'Sync!Pass2026'])
                ->assertRedirect($path);
            $this->assertAuthenticatedAs($user);
            auth()->logout();
        }
    }

    public function test_admin_without_role_goes_to_admin_panel(): void
    {
        $admin = User::factory()->create(['password' => 'Sync!Pass2026']);
        $admin->forceFill(['is_admin' => true, 'role' => null])->save();

        $this->post('/sync', ['email' => $admin->email, 'password' => 'Sync!Pass2026'])
            ->assertRedirect('/admin');
    }

    public function test_wrong_password_and_inactive_account_are_rejected(): void
    {
        $user = User::factory()->create(['password' => 'Sync!Pass2026']);

        $this->post('/sync', ['email' => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();

        $user->forceFill(['is_active' => false])->save();
        $this->post('/sync', ['email' => $user->email, 'password' => 'Sync!Pass2026'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_old_panel_logins_redirect_to_sync(): void
    {
        foreach (['/operations/login', '/sales/login', '/business-development/login', '/quality-export/login', '/team/login', '/admin/login'] as $path) {
            $this->get($path)->assertRedirect('/sync');
        }
    }

    public function test_authenticated_user_visiting_sync_goes_to_own_dashboard(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::QualityExport])->save();

        $this->actingAs($user)->get('/sync')->assertRedirect('/quality-export');
    }
}
