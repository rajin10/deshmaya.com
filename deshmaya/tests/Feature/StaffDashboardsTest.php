<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\User;
use Database\Seeders\StaffUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffDashboardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_staff_role_can_access_only_its_own_dashboard(): void
    {
        $panels = [
            StaffRole::OperationManager->value => '/operations',
            StaffRole::SalesManager->value => '/sales',
            StaffRole::BusinessDevelopment->value => '/business-development',
        ];

        foreach ($panels as $roleValue => $ownPath) {
            $user = User::factory()->create();
            $user->forceFill(['role' => StaffRole::from($roleValue)])->save();

            $this->actingAs($user)->get($ownPath)->assertOk();

            foreach (array_diff($panels, [$roleValue => $ownPath]) as $otherPath) {
                $this->get($otherPath)->assertForbidden();
            }

            $this->get('/admin')->assertForbidden();
        }
    }

    public function test_admin_panel_remains_exclusive_to_admins(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->get('/operations')->assertForbidden();
        $this->get('/sales')->assertForbidden();
        $this->get('/business-development')->assertForbidden();
    }

    public function test_staff_panels_provide_login_and_password_reset_pages(): void
    {
        foreach (['/operations', '/sales', '/business-development'] as $path) {
            $this->get("{$path}/login")->assertOk();
            $this->get("{$path}/password-reset/request")->assertOk();
        }
    }

    public function test_staff_seeder_applies_each_role_specific_password(): void
    {
        config()->set('staff.passwords', [
            'operation_manager' => 'Operation!Pass2026',
            'sales_manager' => 'Sales!Pass2026',
            'business_development' => 'Business!Pass2026',
        ]);

        $this->seed(StaffUsersSeeder::class);

        $staff = [
            'fahad@deshmaya.com' => ['Fahad Khan Rajin', StaffRole::OperationManager],
            'sales@deshmaya.com' => ['Rawnak', StaffRole::SalesManager],
            'bably@deshmaya.com' => ['Bably', StaffRole::BusinessDevelopment],
        ];

        foreach ($staff as $email => [$name, $role]) {
            $user = User::query()->where('email', $email)->firstOrFail();

            $this->assertSame($name, $user->name);
            $this->assertSame($role, $user->role);
            $this->assertFalse($user->is_admin);
        }

        $this->seed(StaffUsersSeeder::class);

        $passwords = [
            'fahad@deshmaya.com' => 'Operation!Pass2026',
            'sales@deshmaya.com' => 'Sales!Pass2026',
            'bably@deshmaya.com' => 'Business!Pass2026',
        ];

        foreach ($passwords as $email => $password) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue(password_verify($password, $user->password));
        }
    }
}
