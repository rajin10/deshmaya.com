<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Announcements;
use App\Filament\Operations\Pages\SopAssets;
use App\Filament\Operations\Pages\WorkIntake;
use App\Models\ApprovalRequest;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ActionCentreService;
use App\Services\ConversationService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V187 OM: ActionCentre legacy, cap totals, SOP role. */
class V187OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v187_action_centre_intake_legacy_priority(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Centre V187');
        $item = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'Intake V187',
            'status' => 'new', 'priority' => 'urgent',
            'created_by' => $om->id,
        ]);
        DB::table('work_intake_items')->where('id', $item->id)
            ->update(['priority' => ' Urgent ', 'source' => ' Website_Quote ']);

        $items = app(ActionCentreService::class)->forUser($om)['items'];
        $intake = $items->firstWhere('type', 'intake');
        $this->assertNotNull($intake);
        $this->assertSame(1, $intake['severity']);
        $this->assertSame('danger', $intake['tone']);
        $this->assertStringContainsString('Website Quote', $intake['meta']);
        $this->assertStringContainsString('Urgent priority', $intake['meta']);
    }

    public function test_v187_action_centre_approval_legacy_type(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Approve V187');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker V187');
        $approval = ApprovalRequest::create([
            'type' => 'salary', 'title' => 'Salary V187',
            'requester_id' => $worker->id, 'status' => 'pending',
        ]);
        DB::table('approval_requests')->where('id', $approval->id)
            ->update(['type' => ' Salary ']);

        $items = app(ActionCentreService::class)->forUser($om)['items'];
        $row = $items->firstWhere('type', 'approval');
        $this->assertNotNull($row);
        $this->assertSame(1, $row['severity']);
        $this->assertStringStartsWith('Salary ·', $row['meta']);
        $this->assertSame('Salary', $approval->fresh()->typeLabel());
    }

    public function test_v187_work_intake_people_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Aaa OM V187');
        for ($i = 1; $i <= 200; $i++) {
            $this->staff(StaffRole::Social,
                sprintf('Staff V187 %03d', $i));
        }

        $this->actingAs($om);
        $page = new WorkIntake;
        $page->mount(app(TaskService::class));
        $this->assertSame(201, $page->peopleTotal);
        $this->assertCount(200, $page->people);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/work-intake.blade.php'));
        $this->assertStringContainsString(
            'of {{ $peopleTotal }} people (A–Z)', $blade);
    }

    public function test_v187_sop_template_legacy_role_canonical(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM SOP V187');
        $template = TaskTemplate::create([
            'name' => 'SOP V187', 'brief' => 'Brief',
            'role' => 'creative', 'is_active' => true,
        ]);
        DB::table('task_templates')->where('id', $template->id)
            ->update(['role' => ' Creative ']);
        $unknown = TaskTemplate::create([
            'name' => 'SOP Unknown V187', 'brief' => 'Brief',
            'role' => 'legacy_role', 'is_active' => true,
        ]);

        $this->actingAs($om);
        $page = new SopAssets;
        $page->mount();
        $byName = collect($page->templates)->keyBy('name');
        $this->assertSame('creative', $byName['SOP V187']['role']);
        $this->assertSame(StaffRole::Creative->label(),
            $byName['SOP V187']['role_label']);
        // Unknown legacy jemon ache temon-i.
        $this->assertSame('legacy_role',
            $byName['SOP Unknown V187']['role']);
    }

    public function test_v187_announcements_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Announce V187');
        $chat = Conversation::create([
            'type' => 'broadcast', 'title' => 'Broadcast V187',
            'created_by' => $om->id,
        ]);
        for ($i = 1; $i <= 51; $i++) {
            Message::create([
                'conversation_id' => $chat->id, 'sender_id' => $om->id,
                'body' => 'Notice V187 '.$i, 'is_pinned' => true,
            ]);
        }

        $this->actingAs($om);
        $page = new Announcements;
        $page->mount(app(ConversationService::class));
        $this->assertSame(51, $page->itemsTotal);
        $this->assertCount(50, $page->items);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/announcements.blade.php'));
        $this->assertStringContainsString(
            'of {{ $itemsTotal }} announcements', $blade);
    }
}
