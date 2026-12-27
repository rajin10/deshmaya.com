<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\IdentityBranding;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Step 2: OM first-view shell + identity branding settings. Written, not run in Step 2. */
class DashboardStep2Test extends TestCase
{
    use RefreshDatabase;

    protected function userWithRole(StaffRole $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    public function test_operation_manager_first_view_loads_with_identity_header(): void
    {
        $om = $this->userWithRole(StaffRole::OperationManager);

        $this->actingAs($om)
            ->get('/operations')
            ->assertOk()
            ->assertDontSee('100% Control')
            ->assertSee('Live team now');
    }

    public function test_identity_branding_is_operation_manager_only(): void
    {
        $om = $this->userWithRole(StaffRole::OperationManager);
        $this->actingAs($om)->get('/operations/identity-branding')->assertOk();

        $content = $this->userWithRole(StaffRole::ContentLead);
        $this->actingAs($content)->get('/operations/identity-branding')->assertForbidden();
    }

    public function test_identity_branding_save_persists_and_audits(): void
    {
        $om = $this->userWithRole(StaffRole::OperationManager);

        Livewire::actingAs($om)
            ->test(IdentityBranding::class)
            ->fillForm([
                'om_name' => 'Test Manager',
                'om_designation' => 'Operation Manager',
                'om_media_type' => 'gif',
                'om_ring_color' => '#c9a227',
                'om_glass_opacity' => '0.55',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = app(SettingService::class);
        $this->assertSame('Test Manager', $settings->get('identity.om_name'));
        $this->assertSame('gif', $settings->get('identity.om_media_type'));
        $this->assertTrue(AuditLog::query()->where('action', 'identity_branding.updated')->exists());
    }
}
