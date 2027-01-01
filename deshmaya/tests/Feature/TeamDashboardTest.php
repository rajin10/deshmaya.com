<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\TeamDashboard;
use App\Models\Task;
use App\Models\TaskAsset;
use App\Models\TaskChecklist;
use App\Models\User;
use App\Services\ConversationService;
use Carbon\Carbon;
use Database\Seeders\StaffUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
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
        $user->forceFill(['role' => StaffRole::TeamMember, 'designation' => 'Software Engineer'])->save();
        $task = Task::create([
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
            ->assertSee('body:has([data-team-dashboard]) .fi-main{max-width:none!important;width:100%!important;margin:0!important;padding:0!important;transform:none!important;animation:none!important}', false)
            ->assertSee('<strong class="tm-employee-name"><span class="tm-employee-name-text">Bably</span><span class="tm-name-badge" aria-hidden="true">', false)
            ->assertSee('id="tm-verified-badge"', false)
            ->assertSee('href="#tm-verified-badge"', false)
            ->assertSee('Software Engineer')
            ->assertSee('at DeshMaya')
            ->assertSee('href="https://deshmaya.com"', false)
            ->assertSee('aria-label="Visit DeshMaya website (opens in new tab)"', false)
            ->assertSee('tm-designation-icon', false)
            ->assertSee('tm-avatar-ring-spin', false)
            ->assertDontSee('<small>Team Member</small>', false)
            ->assertSee('value="Software Engineer"', false)
            ->assertSee("What's on your mind today?", false)
            ->assertSee('Weekly goal')
            ->assertSee('Update product photos')
            ->assertSee('Assigned: '.$task->assigned_at->copy()->setTimezone('Asia/Dhaka')->format('d M, h:i A'), false)
            ->assertSee('class="tm-task-assigned"', false)
            ->assertDontSee('Update progress')
            ->assertSee('Submit for review')
            ->assertDontSee('name="progress"', false)
            ->assertDontSee('Save progress')
            ->assertSee('name="proof_attachment"', false)
            ->assertSee("Today's update", false)
            ->assertSee('M6 9a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8M10 21h4', false)
            ->assertSee('Inbox')
            ->assertSee('Profile')
            ->assertSee('Sign out')
            ->assertSee('tm-signout-card', false)
            ->assertDontSee('tm-shortcuts', false);
    }

    public function test_assignment_timestamp_updates_when_task_is_reassigned(): void
    {
        $firstAssignment = Carbon::parse('2027-01-01 03:00:00', 'UTC');
        Carbon::setTestNow($firstAssignment);

        try {
            $firstAssignee = User::factory()->create();
            $nextAssignee = User::factory()->create();
            $task = Task::create([
                'title' => 'Reassigned task',
                'assigned_to' => $firstAssignee->id,
            ]);

            $this->assertSame($firstAssignment->timestamp, $task->assigned_at->timestamp);

            $reassignment = $firstAssignment->copy()->addHour();
            Carbon::setTestNow($reassignment);
            $task->update(['assigned_to' => $nextAssignee->id]);

            $this->assertSame($reassignment->timestamp, $task->fresh()->assigned_at->timestamp);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_weekly_progress_includes_all_seven_days_through_friday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-31 10:00:00', 'Asia/Dhaka'));

        try {
            $user = User::factory()->create(['name' => 'Bably']);
            $user->forceFill(['role' => StaffRole::TeamMember])->save();
            Task::create([
                'title' => 'Friday work',
                'assigned_to' => $user->id,
                'status' => 'submitted',
                'priority' => 'normal',
                'due_at' => Carbon::parse('2027-01-01 12:00:00', 'Asia/Dhaka')->utc(),
            ]);

            Auth::login($user);
            $page = new TeamDashboard;
            $page->mount();

            $this->assertSame(
                ['Sat', 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
                array_column($page->week, 'label'),
            );
            $this->assertSame(1, $page->week[6]['assigned']);
            $this->assertSame(1, $page->week[6]['done']);
        } finally {
            Carbon::setTestNow();
            Auth::logout();
        }
    }

    public function test_task_details_are_expandable_and_review_requires_proof(): void
    {
        $user = User::factory()->create(['name' => 'Bably']);
        $user->forceFill(['role' => StaffRole::TeamMember])->save();
        $manager = User::factory()->create(['name' => 'Operations Manager']);
        $task = Task::create([
            'title' => 'Update product photos',
            'brief' => 'Replace the old catalog photos with the approved product images.',
            'assigned_to' => $user->id,
            'assigned_by' => $manager->id,
            'status' => 'in_progress',
            'priority' => 'high',
            'planned_start_at' => Carbon::parse('2027-01-10 03:00:00', 'UTC'),
            'due_at' => Carbon::parse('2027-01-10 12:00:00', 'UTC'),
        ]);
        TaskAsset::create([
            'task_id' => $task->id,
            'type' => 'source_link',
            'title' => 'Approved image references',
            'url' => 'https://example.com/image-references',
            'note' => 'Use the approved product shots.',
        ]);
        TaskChecklist::create([
            'task_id' => $task->id,
            'label' => 'Replace outdated images',
        ]);

        $response = $this->actingAs($user)->get('/team?date=2027-01-10')->assertOk()
            ->assertSee('class="tm-task-title"', false)
            ->assertSee('class="tm-task-brief"', false)
            ->assertSee('aria-label="View task: Update product photos"', false)
            ->assertSee('role="dialog"', false)
            ->assertSee('Replace the old catalog photos with the approved product images.')
            ->assertSee('class="tm-status-trigger"', false)
            ->assertSee('name="proof_url"', false)
            ->assertSee('name="proof_note"', false)
            ->assertSee('name="status" value="submitted"', false);
        $response->assertSee('Assigned by')
            ->assertSee('Operations Manager')
            ->assertSee('Planned start')
            ->assertSee('Due date')
            ->assertSee('10 Jan, 09:00 AM')
            ->assertSee('10 Jan, 06:00 PM')
            ->assertSee('Approved image references')
            ->assertSee('Use the approved product shots.')
            ->assertSee('Replace outdated images');
        $body = $response->getContent();
        $taskPosition = strpos($body, 'aria-labelledby="tm-tasks-title"');
        $statsPosition = strpos($body, 'aria-label="Task summary"');
        $this->assertNotFalse($taskPosition);
        $this->assertNotFalse($statsPosition);
        $this->assertLessThan($statsPosition, $taskPosition);

        $this->post(route('tasks.transition', $task), [
            'task_id' => $task->id,
            'status' => 'submitted',
        ])->assertRedirect()->assertSessionHas('task_error', 'Submitted needs proof (link, note or attachment).');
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

    public function test_team_member_can_submit_task_attachment_with_explanation(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::TeamMember])->save();
        $task = Task::create([
            'title' => 'Deliver design files',
            'assigned_to' => $user->id,
            'status' => 'in_progress',
        ]);

        $this->actingAs($user)->post(route('tasks.transition', $task), [
            'status' => 'submitted',
            'proof_note' => 'The final design files are ready.',
            'proof_attachment' => UploadedFile::fake()->create('design-delivery.pdf', 128, 'application/pdf'),
        ])->assertRedirect()->assertSessionHas('task_status');

        $submittedTask = $task->fresh();
        $this->assertSame('attachment', $submittedTask->proof_type);
        $this->assertSame('The final design files are ready.', $submittedTask->proof_note);
        $this->assertStringStartsWith('task-proofs/'.$task->id.'/', $submittedTask->proof_path);
        Storage::disk('local')->assertExists($submittedTask->proof_path);

        $attachmentResponse = $this->get($submittedTask->proof_url)->assertOk();
        $this->assertStringContainsString(
            'attachment',
            (string) $attachmentResponse->headers->get('Content-Disposition'));
    }

    public function test_team_member_can_update_progress_on_an_in_progress_task(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::TeamMember])->save();
        $task = Task::create([
            'title' => 'Update product photos',
            'assigned_to' => $user->id,
            'status' => 'in_progress',
            'progress_percent' => 10,
        ]);

        $this->actingAs($user)->post(route('tasks.transition', $task), [
            'task_id' => $task->id,
            'status' => 'in_progress',
            'progress' => 65,
        ])->assertRedirect()->assertSessionHas('task_status');

        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => 'in_progress',
            'progress_percent' => 65,
        ]);
    }

    public function test_team_inbox_message_preview_and_open_message_are_readable(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::TeamMember])->save();
        $sender = User::factory()->create(['name' => 'Fahad Khan Rajin']);
        $sender->forceFill(['role' => StaffRole::TeamMember])->save();
        $conversations = app(ConversationService::class);
        $conversation = $conversations->directBetween($user, $sender);
        $earlierMessage = 'Please share the updated product details.';
        $messageText = 'Please review the updated product details and confirm whether the shipment can proceed today.';
        $conversations->send($user, $conversation, $earlierMessage);
        $conversations->send($sender, $conversation, $messageText);

        $response = $this->actingAs($user)->get('/team');
        $response
            ->assertOk()
            ->assertSee($messageText)
            ->assertSee('/team/inbox?conversation='.$conversation->id, false)
            ->assertSee('<span class="tm-employee-name-text">Fahad Khan Rajin</span>', false)
            ->assertSee('class="tm-message-copy"', false);
        $this->assertSame(1, substr_count($response->getContent(),
            '<span class="tm-employee-name-text">Fahad Khan Rajin</span>'));
        $this->assertSame(2, substr_count($response->getContent(), 'class="tm-name-badge"'));

        $this->actingAs($user)->get('/team/inbox?conversation='.$conversation->id)
            ->assertOk()
            ->assertSee($earlierMessage)
            ->assertSee($messageText)
            ->assertSee('id="dm-thread"', false)
            ->assertSee('class="dm-team-inbox-nav"', false)
            ->assertSee('body:has(.dm-team-inbox) .fi-sidebar', false)
            ->assertSee('Attach any file type', false)
            ->assertSee('type="file" name="attachments[]"', false);
    }

    public function test_other_staff_cannot_open_team_panel(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => StaffRole::SalesManager])->save();
        $this->actingAs($user)->get('/team')->assertForbidden();
    }
}
