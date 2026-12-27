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

    public function test_staff_seeder_creates_the_requested_accounts_and_applies_shared_password(): void
    {
        putenv('STAFF_SHARED_PASSWORD=Deshmaya@2026');
        $_ENV['STAFF_SHARED_PASSWORD'] = 'Deshmaya@2026';
        $_SERVER['STAFF_SHARED_PASSWORD'] = 'Deshmaya@2026';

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

        $staffUser = User::query()->where('email', 'fahad@deshmaya.com')->firstOrFail();
        $staffUser->password = 'user-chosen-password';
        $staffUser->save();

        $this->seed(StaffUsersSeeder::class);

        foreach (['fahad@deshmaya.com', 'sales@deshmaya.com', 'bably@deshmaya.com'] as $email) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue(password_verify('Deshmaya@2026', $user->password));
        }
    }
}
