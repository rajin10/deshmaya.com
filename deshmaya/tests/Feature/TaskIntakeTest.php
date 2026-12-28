<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 5: intake, assign-with-assets, task flow. Written, not run in Step 5. */
class TaskIntakeTest extends TestCase
{
    use RefreshDatabase;

    protected function staffUser(StaffRole $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function asset(): array
    {
        return [[
            'type' => 'source_link', 'title' => 'Buyer brief',
            'url' => 'https://example.com/brief', 'is_required' => true,
        ]];
    }

    public function test_assign_blocked_when_required_asset_missing(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);

        $this->expectException(\DomainException::class);
        app(TaskService::class)->assign($om, [
            'title' => 'Caption draft', 'assigned_to' => $worker->id,
        ], [[
            'type' => 'photo', 'title' => 'Product photo',
            'url' => null, 'note' => null, 'is_required' => true,
        ]]);
    }

    public function test_om_override_assigns_and_audits_reason(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);

        $task = app(TaskService::class)->assign($om, [
            'title' => 'Urgent caption', 'assigned_to' => $worker->id,
        ], [], [], 'Photo arriving from team, start text first');

        $this->assertSame('new', $task->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'task.assigned',
            'reason' => 'Photo arriving from team, start text first',
        ]);
        $this->assertInstanceOf(AuditLog::class, AuditLog::latest()->first());
    }

    public function test_status_rules_blocked_reason_and_proof_required(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::Creative);
        $tasks = app(TaskService::class);

        $task = $tasks->assign($om, [
            'title' => 'Carousel visual', 'assigned_to' => $worker->id,
        ], $this->asset());

        $tasks->transition($worker, $task, 'accepted');
        $tasks->transition($worker, $task, 'in_progress');

        try {
            $tasks->transition($worker, $task, 'blocked');
            $this->fail('Blocked without reason should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('reason', $e->getMessage());
        }

        try {
            $tasks->transition($worker, $task, 'submitted');
            $this->fail('Submitted without proof should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('proof', $e->getMessage());
        }

        $task = $tasks->transition($worker, $task, 'submitted', [
            'proof_url' => 'https://example.com/proof',
        ]);
        $this->assertSame('submitted', $task->status);
        $this->assertNotNull($task->submitted_at);

        // Worker cannot approve own work; OM can.
        try {
            $tasks->transition($worker, $task, 'approved');
            $this->fail('Worker approval should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Operation Manager', $e->getMessage());
        }

        $task = $tasks->transition($om, $task, 'approved');
        $this->assertSame('approved', $task->status);
        $this->assertNotNull($task->completed_at);
    }

    public function test_website_intake_sync_is_idempotent(): void
    {
        QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg',
            'status' => QuoteRequest::STATUS_NEW,
        ]);

        $tasks = app(TaskService::class);
        $this->assertSame(1, $tasks->syncWebsiteIntake());
        $this->assertSame(0, $tasks->syncWebsiteIntake());
        $this->assertDatabaseCount('work_intake_items', 1);
        $this->assertSame('quote', WorkIntakeItem::first()->source);
    }

    public function test_my_tasks_isolation(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $one = $this->staffUser(StaffRole::ContentLead);
        $two = $this->staffUser(StaffRole::Social);
        $tasks = app(TaskService::class);

        $tasks->assign($om, ['title' => 'For one', 'assigned_to' => $one->id], $this->asset());
        $tasks->assign($om, ['title' => 'For two', 'assigned_to' => $two->id], $this->asset());

        $this->assertSame(['For one'], $tasks->myTasks($one)->pluck('title')->all());
        $this->assertSame(['For two'], $tasks->myTasks($two)->pluck('title')->all());

        // Another person cannot transition someone else's task.
        $othersTask = Task::where('assigned_to', $two->id)->first();
        $this->expectException(\DomainException::class);
        $tasks->transition($one, $othersTask, 'accepted');
    }

    public function test_simple_assign_only_person_works(): void
    {
        // Regression: assign form sends no title/extra fields, and the
        // intake item may have no description. Assign must still work.
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::SalesManager);
        $item = WorkIntakeItem::create([
            'title' => 'Call buyer', 'source' => 'manual',
            'description' => null, 'priority' => 'normal',
            'status' => 'new', 'created_by' => $om->id,
        ]);

        $this->actingAs($om)
            ->post(route('intake.assign', $item->id), ['assigned_to' => $worker->id])
            ->assertRedirect()
            ->assertSessionHas('task_status', 'Task assigned.');

        $this->assertDatabaseHas('tasks', [
            'title' => 'Call buyer', 'assigned_to' => $worker->id,
            'intake_item_id' => $item->id,
        ]);
        $this->assertSame('assigned', $item->fresh()->status);
    }

    public function test_direct_create_and_reassign_simple(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $one = $this->staffUser(StaffRole::SalesManager);
        $two = $this->staffUser(StaffRole::BusinessDevelopment);

        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Call buyer', 'assigned_to' => $one->id,
        ])->assertRedirect()->assertSessionHas('task_status', 'Task assigned.');

        $task = Task::where('title', 'Call buyer')->firstOrFail();
        $this->actingAs($om)->post(route('tasks.reassign', $task->id), [
            'assigned_to' => $two->id, 'priority' => 'urgent',
        ])->assertRedirect()->assertSessionHas('task_status', 'Task updated.');

        $this->assertSame($two->id, $task->fresh()->assigned_to);
        $this->assertSame('urgent', $task->fresh()->priority);
    }
}
