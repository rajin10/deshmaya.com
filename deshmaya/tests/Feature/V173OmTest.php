<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\DailyUpdate;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\DailyUpdateService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** V173 OM: attachment-to-task, QA deadlock reassign, daily stamp. */
class V173OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v173_attachment_copied_to_task_and_downloadable(): void
    {
        Storage::fake('local');
        $om = $this->staff(StaffRole::OperationManager, 'OM File V173');
        $worker = $this->staff(StaffRole::Creative, 'Worker File V173');
        $other = $this->staff(StaffRole::Creative, 'Other File V173');
        Storage::disk('local')->put('conversations/1/pack.txt', 'hello173');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($om, $worker);
        $message = $service->send($om, $direct, null, [[
            'path' => 'conversations/1/pack.txt',
            'original_name' => 'pack.txt', 'mime' => 'text/plain',
            'size' => 8,
        ]]);
        $task = $service->convertMessageToTask($om, $message, $worker->id);
        $asset = $task->assets()->whereNotNull('path')->first();
        $this->assertNotNull($asset);
        $this->assertSame('pack.txt', $asset->title);
        Storage::disk('local')->assertExists($asset->path);

        $this->actingAs($worker)->get(
            route('tasks.asset-download', [$task->id, $asset->id]))
            ->assertOk()->assertDownload('pack.txt');
        $this->actingAs($other)->get(
            route('tasks.asset-download', [$task->id, $asset->id]))
            ->assertForbidden();
    }

    public function test_v173_submitted_task_deadlock_reassign_to_rework(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Deadlock V173');
        $gone = $this->staff(StaffRole::Creative, 'Gone V173');
        $new = $this->staff(StaffRole::Creative, 'New Owner V173');
        $task = Task::create([
            'title' => 'Deadlock task V173', 'assigned_to' => $gone->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal', 'submitted_at' => now(),
            'proof_type' => 'note', 'proof_note' => 'Done maybe',
            'progress_percent' => 100,
        ]);
        $gone->forceFill(['is_active' => false])->save();

        $result = app(TaskService::class)->reassign($om, $task, [
            'assigned_to' => $new->id,
        ]);
        $this->assertSame($new->id, $result->assigned_to);
        $this->assertSame('rework', $result->status);
        $this->assertNull($result->proof_note);
        $this->assertNull($result->submitted_at);

        // Active owner hole submitted reassign ekhono bondho.
        $task2 = Task::create([
            'title' => 'Active submitted V173',
            'assigned_to' => $new->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal',
        ]);
        try {
            app(TaskService::class)->reassign($om, $task2, [
                'assigned_to' => $om->id,
            ]);
            $this->fail('Active owner submitted reassign should block.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('quality review',
                $e->getMessage());
        }
    }

    public function test_v173_daily_review_stale_stamp_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Daily V173');
        $staff = $this->staff(StaffRole::Creative, 'Staff Daily V173');
        $update = DailyUpdate::create([
            'user_id' => $staff->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Plan', 'done' => 'Version one',
            'blockers' => '', 'tomorrow' => 'Next',
            'status' => 'submitted', 'submitted_at' => now(),
        ]);
        $stampV1 = DailyUpdateService::contentStamp($update);
        // Correction er pore resubmit — lekha bodle gelo.
        $update->update(['done' => 'Version two',
            'submitted_at' => now()->addMinute()]);

        $this->actingAs($om)->post(
            route('daily-updates.review', $update->id), [
                'decision' => 'approved',
                'expected_stamp' => $stampV1,
            ])->assertSessionHas('daily_update_error');
        $this->assertSame('submitted', $update->fresh()->status);

        $this->actingAs($om)->post(
            route('daily-updates.review', $update->id), [
                'decision' => 'approved',
                'expected_stamp' => DailyUpdateService::contentStamp(
                    $update->fresh()),
            ])->assertSessionHas('daily_update_review_status');
        $this->assertSame('approved', $update->fresh()->status);
    }
}
