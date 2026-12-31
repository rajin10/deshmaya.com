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

    public function test_task_details_are_expandable_and_review_requires_proof(): void
    {
        $user = User::factory()->create(['name' => 'Bably']);
        $user->forceFill(['role' => StaffRole::TeamMember])->save();
        $task = Task::create([
            'title' => 'Update product photos',
            'brief' => 'Replace the old catalog photos with the approved product images.',
            'assigned_to' => $user->id,
            'status' => 'in_progress',
            'priority' => 'high',
        ]);

        $response = $this->actingAs($user)->get('/team')->assertOk()
            ->assertSee('class="tm-task-title"', false)
            ->assertSee('class="tm-task-brief"', false)
            ->assertSee('aria-label="View task: Update product photos"', false)
            ->assertSee('role="dialog"', false)
            ->assertSee('Replace the old catalog photos with the approved product images.')
            ->assertSee('class="tm-status-trigger"', false)
            ->assertSee('name="proof_url"', false)
            ->assertSee('name="proof_note"', false)
            ->assertSee('name="status" value="submitted"', false);
        $body = $response->getContent();
        $taskPosition = strpos($body, 'aria-labelledby="tm-tasks-title"');
        $statsPosition = strpos($body, 'aria-label="Task summary"');
        $this->assertNotFalse($taskPosition);
        $this->assertNotFalse($statsPosition);
        $this->assertLessThan($statsPosition, $taskPosition);

        $this->post(route('tasks.transition', $task), [
            'task_id' => $task->id,
            'status' => 'submitted',
        ])->assertRedirect()->assertSessionHas('task_error', 'Submitted needs proof (link or note).');
        $this->assertSame('in_progress', $task->fresh()->status);

        $this->post(route('tasks.transition', $task), [
            'task_id' => $task->id,
            'status' => 'submitted',
            'proof_note' => 'Updated the catalog photos as requested.',
        ])->assertRedirect()->assertSessionHas('task_status');
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'submitted',
            'proof_note' => 'Updated the catalog photos as requested.',
        ]);
    }

    public function test_other_staff_cannot_open_team_panel(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::SalesManager])->save();
        $this->actingAs($user)->get('/team')->assertForbidden();
    }
}
