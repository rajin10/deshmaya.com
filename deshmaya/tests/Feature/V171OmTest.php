<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\SalaryAdvance;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ActionCentreService;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V171 OM: action dedupe, deleted name, SOP desired, mention edit. */
class V171OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v171_blocked_overdue_task_counted_once(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Action V171');
        $worker = $this->staff(StaffRole::Social, 'Worker Action V171');
        $task = Task::create([
            'title' => 'Blocked overdue V171', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'blocked',
            'due_at' => now()->subDay(),
        ]);
        $task->forceFill(['updated_at' => now()->subHours(6)])->save();

        $result = app(ActionCentreService::class)->forUser($om);
        $cards = collect($result['items'])
            ->where('entity', 'task-'.$task->id);
        $this->assertCount(1, $cards);
        $this->assertSame(1, $result['counts']['overdue'] ?? 0);
        $this->assertSame(0, $result['counts']['blocked'] ?? 0);
    }

    public function test_v171_deleted_employee_name_kept(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Gone Worker V171');
        $advance = SalaryAdvance::create([
            'user_id' => $worker->id, 'amount' => 5000,
            'status' => 'outstanding',
        ]);
        $worker->delete();
        $this->assertSame('Gone Worker V171',
            $advance->fresh()->user?->name);
    }

    public function test_v171_sop_desired_state_and_mention_edit(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM SOP V171');
        $template = TaskTemplate::create([
            'name' => 'SOP V171', 'brief' => 'Brief', 'checklist' => [],
            'assets' => [], 'is_active' => true,
        ]);
        // Double "turn off" — dwitiyo te abar on hobe na.
        $this->actingAs($om)->post(
            route('sop.templates.toggle', $template->id),
            ['is_active' => '0'])->assertSessionHas('control_status');
        $this->post(route('sop.templates.toggle', $template->id),
            ['is_active' => '0'])->assertSessionHas('control_status');
        $this->assertFalse((bool) $template->fresh()->is_active);

        $worker = $this->staff(StaffRole::Social, 'Rahim V171');
        $conversations = app(ConversationService::class);
        $direct = $conversations->directBetween($om, $worker);
        $message = $conversations->send($om, $direct, 'Hello team');
        $this->assertCount(0, $message->mentions);
        $edited = $conversations->editMessage($om, $message,
            'Hello @Rahim please check');
        $this->assertTrue($edited->fresh()->mentions
            ->contains('id', $worker->id));
        $edited = $conversations->editMessage($om, $edited, 'Hello team');
        $this->assertCount(0, $edited->fresh()->mentions);
    }
}
