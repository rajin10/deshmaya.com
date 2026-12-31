<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\StaffUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_bably_seeded_as_team_member_and_sync_redirects_to_team(): void
    {
        $this->seed(StaffUsersSeeder::class);
        $bably = User::where('email', 'bably@deshmaya.com')->firstOrFail();
        $this->assertSame(StaffRole::TeamMember, $bably->role);
        $this->assertSame('/team', $bably->dashboardPath());
        $this->assertTrue($bably->is_active);
    }

    public function test_team_dashboard_shows_design_features_with_real_task(): void
    {
        $user = User::factory()->create(['name' => 'Bably']);
        $user->forceFill(['role' => StaffRole::TeamMember, 'designation' => 'Test Designation'])->save();
        Task::create([
            'title' => 'Update product photos',
            'assigned_to' => $user->id,
            'status' => 'in_progress',
            'priority' => 'high',
            'due_at' => now('Asia/Dhaka')->setTime(18, 0)->setTimezone('UTC'),
        ]);

        $this->actingAs($user)->get('/team')
            ->assertOk()
            ->assertSee('data-team-dashboard', false)
            ->assertSee('body:has([data-team-dashboard]) .dm-global-header', false)
            ->assertSee('<strong>Bably</strong>', false)
            ->assertSee('<small>Team Member</small>', false)
            ->assertSee('value="Team Member"', false)
            ->assertSee("What's on your mind today?", false)
            ->assertSee('Weekly goal')
            ->assertSee('Update product photos')
            ->assertSee("Today's update", false)
            ->assertSee('M6 9a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8M10 21h4', false)
            ->assertSee('Inbox')
            ->assertSee('Profile')
            ->assertSee('Sign out')
            ->assertSee('tm-signout-card', false)
            ->assertDontSee('tm-shortcuts', false);
    }

    public function test_other_staff_cannot_open_team_panel(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::SalesManager])->save();
        $this->actingAs($user)->get('/team')->assertForbidden();
    }
}
