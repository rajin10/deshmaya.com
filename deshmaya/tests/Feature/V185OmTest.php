<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Attendance;
use App\Filament\Operations\Pages\DashboardOptions;
use App\Filament\Operations\Pages\MyTasks;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ConversationService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V185 OM: MyTasks priority legacy, Attendance/Dashboard cap notice. */
class V185OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v185_my_tasks_legacy_priority_labels(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Tasks V185');
        $worker = $this->staff(StaffRole::Social, 'Worker Tasks V185');
        $ids = [];
        foreach (['high', 'urgent', 'normal'] as $i => $priority) {
            $ids[] = Task::create([
                'title' => 'Task V185 '.$i, 'assigned_to' => $worker->id,
                'assigned_by' => $om->id, 'status' => 'assigned',
                'priority' => $priority,
            ])->id;
        }
        DB::table('tasks')->where('id', $ids[0])
            ->update(['priority' => ' High ']);
        DB::table('tasks')->where('id', $ids[1])
            ->update(['priority' => 'URGENT']);
        DB::table('tasks')->where('id', $ids[2])
            ->update(['priority' => ' Critical ']);

        $this->actingAs($worker);
        $page = new MyTasks;
        $page->mount(app(TaskService::class),
            app(ConversationService::class));
        $byId = collect($page->tasks)->keyBy('id');
        $this->assertSame('high', $byId[$ids[0]]['priority']);
        $this->assertSame('urgent', $byId[$ids[1]]['priority']);
        // Unknown legacy jemon ache temon-i (coerce na).
        $this->assertSame('critical', $byId[$ids[2]]['priority']);
    }

    public function test_v185_attendance_team_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Aaa OM V185');
        for ($i = 1; $i <= 200; $i++) {
            $this->staff(StaffRole::Social,
                sprintf('Staff V185 %03d', $i));
        }

        $this->actingAs($om);
        $page = new Attendance;
        $page->mount(app(AttendanceService::class));
        $this->assertSame(201, $page->teamTotal);
        $this->assertCount(200, $page->rows);
        $this->assertCount(200, $page->monthSummary);
        $this->assertNotContains('Staff V185 200',
            array_column($page->rows, 'name'));
        $this->assertNotContains('Staff V185 200',
            array_column($page->monthSummary, 'name'));

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/attendance.blade.php'));
        $this->assertStringContainsString(
            'of {{ $teamTotal }} people (A–Z)', $blade);
    }

    public function test_v185_dashboard_options_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Options V185');
        $last = null;
        for ($i = 1; $i <= 101; $i++) {
            $last = $this->staff(StaffRole::Social,
                sprintf('Person V185 %03d', $i));
        }

        $this->actingAs($om);
        $page = new DashboardOptions;
        $page->mount();
        $this->assertSame(101, $page->usersTotal);
        $this->assertCount(100, $page->users);
        $this->assertNotContains('Person V185 101',
            array_column($page->users, 'name'));

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/dashboard-options.blade.php'));
        $this->assertStringContainsString(
            'of {{ $usersTotal }} people (A–Z)', $blade);

        // Cap er baire manush ?user=ID diye ekhono load hoy.
        request()->query->set('user', (string) $last->id);
        $page = new DashboardOptions;
        $page->mount();
        request()->query->remove('user');
        $this->assertSame($last->id, $page->selectedUserId);
        $this->assertCount(101, $page->users);
    }
}
