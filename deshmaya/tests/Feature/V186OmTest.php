<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Broadcast;
use App\Filament\Operations\Pages\TaskBoard;
use App\Filament\Operations\Pages\WorkIntake;
use App\Models\Conversation;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ConversationService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V186 OM: TaskBoard/WorkIntake priority legacy, Broadcast/TaskBoard cap notice. */
class V186OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v186_task_board_legacy_priority_and_hash(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Board V186');
        $worker = $this->staff(StaffRole::Social, 'Worker Board V186');
        $ids = [];
        foreach (['high', 'urgent', 'normal'] as $i => $priority) {
            $ids[] = Task::create([
                'title' => 'Board V186 '.$i, 'assigned_to' => $worker->id,
                'assigned_by' => $om->id, 'status' => 'new',
                'priority' => $priority,
            ])->id;
        }
        DB::table('tasks')->where('id', $ids[0])
            ->update(['priority' => ' High ']);
        DB::table('tasks')->where('id', $ids[1])
            ->update(['priority' => 'URGENT']);
        DB::table('tasks')->where('id', $ids[2])
            ->update(['priority' => ' Critical ']);

        $this->actingAs($om);
        $page = new TaskBoard;
        $page->mount(app(TaskService::class));
        $byId = collect($page->columns)
            ->flatMap(fn ($c) => $c['tasks'])->keyBy('id');
        $this->assertSame('high', $byId[$ids[0]]['priority']);
        $this->assertSame('urgent', $byId[$ids[1]]['priority']);
        // Unknown legacy jemon ache temon-i (coerce na).
        $this->assertSame('critical', $byId[$ids[2]]['priority']);
        // Raw alada thake — server DB raw diye hash milay, tai
        // blade er hash o raw diyei hote hobe, na hole protita
        // save e bhul "changed in another tab" ashto.
        $this->assertSame(' High ', $byId[$ids[0]]['priority_raw']);
        $this->assertSame(
            TaskService::expectedStateHash($worker->id, null, ' High '),
            TaskService::expectedStateHash(
                $byId[$ids[0]]['assigned_to'],
                $byId[$ids[0]]['due_value'],
                $byId[$ids[0]]['priority_raw']));
        $this->assertNotSame(
            TaskService::expectedStateHash($worker->id, null, ' High '),
            TaskService::expectedStateHash($worker->id, null, 'high'));

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/task-board.blade.php'));
        $this->assertStringContainsString(
            "expectedStateHash(\$task['assigned_to'], \$task['due_value'], \$task['priority_raw']",
            $blade);
    }

    public function test_v186_work_intake_legacy_priority(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Intake V186');
        $ids = [];
        foreach (['urgent', 'high', 'normal'] as $i => $priority) {
            $ids[] = WorkIntakeItem::create([
                'source' => 'manual', 'title' => 'Intake V186 '.$i,
                'status' => 'new', 'priority' => $priority,
                'created_by' => $om->id,
            ])->id;
        }
        DB::table('work_intake_items')->where('id', $ids[0])
            ->update(['priority' => ' Urgent ']);
        DB::table('work_intake_items')->where('id', $ids[1])
            ->update(['priority' => 'HIGH']);
        DB::table('work_intake_items')->where('id', $ids[2])
            ->update(['priority' => ' Critical ']);

        $this->actingAs($om);
        $page = new WorkIntake;
        $page->mount(app(TaskService::class));
        $byId = collect($page->groups)
            ->flatMap(fn ($g) => $g['items'])->keyBy('id');
        $this->assertSame('urgent', $byId[$ids[0]]['priority']);
        $this->assertSame('high', $byId[$ids[1]]['priority']);
        $this->assertSame('critical', $byId[$ids[2]]['priority']);

        // Unknown legacy assign select e "(current)" option —
        // na hole Normal auto-select hoye chupchap bodle jeto.
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/work-intake.blade.php'));
        $this->assertStringContainsString(
            "in_array(\$item['priority'], ['low','normal','high','urgent'], true)",
            $blade);
    }

    public function test_v186_broadcast_recent_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Broadcast V186');
        for ($i = 1; $i <= 11; $i++) {
            Conversation::create([
                'type' => 'broadcast',
                'title' => sprintf('Broadcast V186 %02d', $i),
                'created_by' => $om->id,
                'last_message_at' => now()->subMinutes(11 - $i),
            ]);
        }

        $this->actingAs($om);
        $page = new Broadcast;
        $page->mount(app(ConversationService::class));
        $this->assertSame(11, $page->recentTotal);
        $this->assertCount(10, $page->recent);
        $this->assertNotContains('Broadcast V186 01',
            array_column($page->recent, 'title'));

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/broadcast.blade.php'));
        $this->assertStringContainsString(
            'of {{ $recentTotal }} broadcasts', $blade);
    }

    public function test_v186_task_board_people_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Aaa OM V186');
        for ($i = 1; $i <= 200; $i++) {
            $this->staff(StaffRole::Social,
                sprintf('Staff V186 %03d', $i));
        }

        $this->actingAs($om);
        $page = new TaskBoard;
        $page->mount(app(TaskService::class));
        $this->assertSame(201, $page->peopleTotal);
        $this->assertCount(200, $page->people);
        $this->assertNotContains('Staff V186 200',
            array_column($page->people, 'name'));

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/task-board.blade.php'));
        $this->assertStringContainsString(
            'of {{ $peopleTotal }} people (A–Z)', $blade);
    }
}
