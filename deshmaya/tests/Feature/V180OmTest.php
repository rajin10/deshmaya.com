<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Announcements;
use App\Filament\Operations\Pages\SopAssets;
use App\Models\Message;
use App\Models\Task;
use App\Models\TaskAsset;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V180 OM: announcement attachment, SOP showing+note, resubmit old gate. */
class V180OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v180_announcement_attachment_visible(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ann V180');
        $worker = $this->staff(StaffRole::Social, 'Worker Ann V180');
        $service = app(ConversationService::class);
        $broadcast = $service->broadcast($om, 'users',
            [$worker->id], 'Notice body V180', 'Notice V180');
        $message = Message::where('conversation_id', $broadcast->id)
            ->orderBy('id')->firstOrFail();
        $message->attachments()->create([
            'path' => 'conversations/v180.pdf',
            'original_name' => 'v180-notice.pdf',
            'mime' => 'application/pdf', 'size' => 9,
        ]);
        $service->togglePin($om, $message, true);

        $this->actingAs($worker);
        $page = new Announcements;
        $page->mount($service);
        $this->assertCount(1, $page->items);
        $this->assertSame('v180-notice.pdf',
            $page->items[0]['attachments'][0]['name']);
        $this->assertNotEmpty($page->items[0]['attachments'][0]['url']);
    }

    public function test_v180_sop_assets_total_and_note(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Sop V180');
        $task = Task::create([
            'title' => 'SOP task V180', 'assigned_to' => $om->id,
            'assigned_by' => $om->id, 'status' => 'open',
            'priority' => 'normal',
        ]);
        for ($i = 1; $i <= 51; $i++) {
            TaskAsset::create([
                'task_id' => $task->id, 'type' => 'sop',
                'title' => 'Asset V180 '.$i,
                'note' => $i === 51 ? 'Latest note V180' : null,
            ]);
        }

        $this->actingAs($om);
        $page = new SopAssets;
        $page->mount();
        $this->assertSame(51, $page->assetsTotal);
        $this->assertCount(50, $page->assets);
        $this->assertSame('Latest note V180', $page->assets[0]['note']);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/sop-assets.blade.php'));
        $this->assertStringContainsString(
            'Showing {{ count($assets) }} of {{ $assetsTotal }}', $blade);
        $this->assertStringContainsString('data-label="Note"', $blade);
    }

    public function test_v180_resubmit_old_gate(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/daily-updates.blade.php'));
        $this->assertStringContainsString(
            "old('_form') === 'resubmit-'.\$row['work_date']", $blade);
        $this->assertStringContainsString(
            'name="_form" value="today"', $blade);
        $this->assertStringContainsString('$dmOldToday', $blade);
    }
}
