<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\RoleOverview;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V204 OM: people label nameKey count, SQL comma task status. */
class V204OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name, 'password' => Hash::make('secret-password'),
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v204_people_label_punctuation_twin_gets_id(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Label V204');
        $a = $this->staff(StaffRole::SalesManager, 'Md. Karim V204');
        $b = $this->staff(StaffRole::SalesManager, 'Md Karim V204');

        $this->actingAs($om);
        request()->query->replace([]);
        $page = new RoleOverview;
        $page->mount();
        $names = array_column($page->people, 'name', 'id');
        $this->assertSame('Md. Karim V204 #'.$a->id, $names[$a->id] ?? null);
        $this->assertSame('Md Karim V204 #'.$b->id, $names[$b->id] ?? null);
    }

    public function test_v204_blocked_comma_task_is_current_in_sql(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Comma V204');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Comma V204');
        $task = Task::create([
            'title' => 'Blocked Comma V204', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'blocked',
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => 'blocked,']);

        // 'blocked,' current task eo blocked-i.
        $service = app(TaskService::class);
        $current = $service->currentTaskByUser();
        $this->assertSame($task->id,
            $current[$worker->id]->id ?? null);
        // Open load + badge blocked count eo thakbe.
        $this->assertSame(1,
            (int) ($service->openLoadByUser()[$worker->id] ?? 0));
        $this->assertSame(1, $service->counts()['blocked'] ?? null);
    }
}
