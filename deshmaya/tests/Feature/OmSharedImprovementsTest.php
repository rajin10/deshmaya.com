<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\ActionCentre;
use App\Filament\Operations\Pages\Approvals;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Operations\Pages\Overview;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\NotificationState;
use App\Models\SalaryAdvance;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V50-V52: OM75/76/78/79/80/84/86/87/91/95/99 + shared chrome. */
class OmSharedImprovementsTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role): User
    {
        // One shared hash: a fresh Hash::make per user makes the session
        // password-hash check log the next actingAs user out (302 to login).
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

    public function test_sidebar_toggle_controls_menu_and_config_is_real_pages(): void
    {
        // OM76: 26 real pages, no fictional items.
        $items = collect(config('dashboard.sidebar'))->flatMap(fn ($g) => array_keys($g['items']));
        $this->assertCount(26, $items);
        $this->assertContains('my_tasks', $items);
        $this->assertNotContains('buyers_leads', $items);

        $sales = $this->staff(StaffRole::SalesManager);
        $sales->forceFill(['dashboard_options' => ['sidebar' => [
            'command' => [], 'conversation' => [],
        ]]])->save();

        Auth::login($sales);
        $this->assertFalse(Inbox::shouldRegisterNavigation());
        // Overview + Action Centre never hide.
        $this->assertTrue(Overview::shouldRegisterNavigation());
        $this->assertTrue(ActionCentre::shouldRegisterNavigation());

        // OM always sees all.
        Auth::login($this->om());
        $this->assertTrue(Inbox::shouldRegisterNavigation());
    }

    public function test_sidebar_badges_show_real_counts(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        ApprovalRequest::create(['type' => 'other', 'title' => 'Need decision',
            'requester_id' => $worker->id, 'status' => 'pending']);

        Auth::login($om);
        $this->assertSame('1', Approvals::getNavigationBadge());

        $conversation = Conversation::create(['type' => 'direct', 'created_by' => $worker->id]);
        $conversation->participants()->attach($om->id);
        $conversation->participants()->attach($worker->id);
        Message::create(['conversation_id' => $conversation->id,
            'sender_id' => $worker->id, 'body' => 'Hello', 'type' => 'text']);
        $this->assertSame('1', Inbox::getNavigationBadge());
    }

    public function test_role_change_needs_password_and_reason(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        $this->actingAs($om)->post(route('employees.update', $worker), [
            'role' => 'creative', 'is_active' => 1,
        ])->assertSessionHas('control_error');
        $this->assertSame(StaffRole::Social, $worker->fresh()->role);

        $this->actingAs($om)->post(route('employees.update', $worker), [
            'role' => 'creative', 'is_active' => 1,
            'reason' => 'Team change', 'password' => 'wrong',
        ])->assertSessionHas('control_error');
        $this->assertSame(StaffRole::Social, $worker->fresh()->role);
    }

    public function test_advance_adjust_and_cancel_with_reason_and_audit(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);
        $advance = SalaryAdvance::create(['user_id' => $worker->id, 'amount' => 1000,
            'given_at' => now(), 'reason' => 'Advance', 'status' => 'outstanding',
            'adjusted_amount' => 0, 'created_by' => $om->id]);

        // Staff cannot touch advances.
        $this->actingAs($worker)->post(route('salary.advances.transition', $advance), [
            'action' => 'cancel', 'reason' => 'No',
        ])->assertSessionHas('money_error');
        $this->assertSame('outstanding', $advance->fresh()->status);

        $this->actingAs($om)->post(route('salary.advances.transition', $advance), [
            'action' => 'adjust', 'amount' => 400, 'reason' => 'Cash returned',
        ])->assertSessionHas('money_status');
        $this->assertSame('partially', $advance->fresh()->status);
        $this->assertSame('600.00', $advance->fresh()->outstanding());
        $this->assertDatabaseHas('audit_logs', ['action' => 'salary_advance.adjusted', 'reason' => 'Cash returned']);

        $this->actingAs($om)->post(route('salary.advances.transition', $advance), [
            'action' => 'cancel', 'reason' => 'Waived',
        ])->assertSessionHas('money_status');
        $this->assertSame('cancelled', $advance->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'salary_advance.cancelled', 'reason' => 'Waived']);
    }

    public function test_sop_template_fills_assign_form_task(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Creative);
        $template = TaskTemplate::create(['name' => 'Daily post', 'brief' => 'Make post',
            'checklist' => ['Write', 'Design'], 'assets' => ['Brand file link'],
            'is_active' => true]);

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Post today', 'assigned_to' => $worker->id,
            'template_id' => $template->id,
        ])->assertSessionHas('task_status');

        $task = Task::where('title', 'Post today')->firstOrFail();
        $this->assertSame('Make post', $task->brief);
        $this->assertSame(['Write', 'Design'], $task->checklist->pluck('label')->all());
        $this->assertTrue($task->assets->contains(fn ($a) => $a->type === 'sop'));
    }

    public function test_import_confirm_blocked_without_dry_run_same_file(): void
    {
        $om = $this->om();
        $csv = "name,email,role,employee_code,designation,phone\n"
            ."New Person,new.person@example.com,creative,DM-010,Creative,01\n";
        $file = fn () => UploadedFile::fake()->createWithContent('employees.csv', $csv);

        // Confirm with no dry run: blocked, nothing created.
        $this->actingAs($om)->post(route('imports.store', 'employees'), [
            'file' => $file(), 'confirm' => 1,
        ])->assertSessionHas('control_error');
        $this->assertDatabaseMissing('users', ['email' => 'new.person@example.com']);

        // Dry run stores the file hash in session.
        $this->actingAs($om)->post(route('imports.store', 'employees'), [
            'file' => $file(),
        ])->assertSessionHas('import_status')
            ->assertSessionHas('import_dry_run.employees', hash('sha256', $csv));

        // Confirm with matching dry-run hash works.
        $this->actingAs($om)->withSession(['import_dry_run.employees' => hash('sha256', $csv)])
            ->post(route('imports.store', 'employees'), [
                'file' => $file(), 'confirm' => 1,
            ])->assertSessionHas('import_status');
        $this->assertDatabaseHas('users', ['email' => 'new.person@example.com']);
    }

    public function test_attendance_manager_correction_and_progress_control(): void
    {
        $om = $this->om();
        $worker = $this->staff(StaffRole::Social);

        // Staff cannot correct attendance.
        $this->actingAs($worker)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'check_in_at' => '2026-12-28T09:00', 'reason' => 'Fix',
        ])->assertSessionHas('attendance_error');

        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => '2026-12-28',
            'check_in_at' => '2026-12-28T09:00', 'check_out_at' => '2026-12-28T18:00',
            'status' => 'present', 'reason' => 'Forgot check-in',
        ])->assertSessionHas('attendance_status');
        $this->assertDatabaseHas('attendance_sessions', [
            'user_id' => $worker->id, 'worked_minutes' => 540,
            'correction_reason' => 'Forgot check-in',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.corrected']);

        // OM91: progress control on My Tasks.
        $task = Task::create(['title' => 'Work', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'in_progress', 'priority' => 'normal']);
        $this->actingAs($worker)->post(route('tasks.transition', $task), [
            'status' => 'in_progress', 'progress' => 60,
        ])->assertSessionHas('task_status');
        $this->assertSame(60, $task->fresh()->progress_percent);
    }

    public function test_notification_state_saved_on_server_and_chrome(): void
    {
        $sales = $this->staff(StaffRole::SalesManager);
        Task::create(['title' => 'Late work', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'high', 'due_at' => now()->subDay()]);

        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'key' => 'overdue-test', 'state' => 'working',
        ])->assertOk()->assertJson(['ok' => true]);
        $this->assertDatabaseHas('notification_states', [
            'user_id' => $sales->id, 'notification_key' => 'overdue-test', 'state' => 'working',
        ]);

        // Mark all read stores every current item for this user.
        $this->actingAs($sales)->postJson(route('notifications.state'), [
            'all' => true, 'state' => 'read',
        ])->assertOk();
        $this->assertGreaterThan(0, NotificationState::where('user_id', $sales->id)
            ->where('state', 'read')->count());

        // Shared chrome: Bangla toggle, keyboard help, small FAB.
        $this->actingAs($sales)->get('/sales')
            ->assertOk()
            ->assertSee('dm-lang-toggle', false)
            ->assertSee('data-bn="হোম"', false)
            ->assertSee('dm-shortcut-help', false)
            ->assertSee('Daily update')
            ->assertDontSee('Create task');

        // OM99: Overview live refresh.
        $this->actingAs($this->om())->get('/operations')
            ->assertOk()
            ->assertSee('wire:poll.30s="refreshOverview"', false)
            ->assertSee('Create task');
    }
}
