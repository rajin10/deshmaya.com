<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\AuditLogs;
use App\Filament\Operations\Pages\Inbox;
use App\Filament\Operations\Pages\QualityReview;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\QaReview;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\PresenceService;
use App\Services\QualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V184 OM: inbox legacy types, audit actor cap, QA legacy labels. */
class V184OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v184_inbox_legacy_type_and_message(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Inbox V184');
        $worker = $this->staff(StaffRole::Social, 'Worker Inbox V184');
        $chat = Conversation::create([
            'type' => 'direct', 'created_by' => $worker->id,
        ]);
        $chat->participants()->attach([$om->id, $worker->id]);
        $note = Message::create([
            'conversation_id' => $chat->id, 'sender_id' => $worker->id,
            'body' => 'Joined', 'type' => 'system',
        ]);
        DB::table('conversations')->where('id', $chat->id)
            ->update(['type' => ' Direct ']);
        DB::table('messages')->where('id', $note->id)
            ->update(['type' => ' System ']);

        $this->actingAs($om);
        request()->query->set('type', ' Direct ');
        request()->query->set('conversation', (string) $chat->id);
        $page = new Inbox;
        $page->mount(app(ConversationService::class),
            app(PresenceService::class));
        request()->query->remove('type');
        request()->query->remove('conversation');

        $this->assertSame('direct', $page->typeFilter);
        $row = collect($page->conversations)
            ->firstWhere('id', $chat->id);
        $this->assertSame('direct', $row['type']);
        $this->assertSame('Worker Inbox V184', $row['title']);
        $this->assertSame('direct', $page->open['type']);
        $this->assertSame('system', $page->open['messages'][0]['type']);
    }

    public function test_v184_audit_actor_cap_total_and_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Audit V184');
        for ($i = 1; $i <= 101; $i++) {
            $actor = $this->staff(StaffRole::Social,
                sprintf('Actor V184 %03d', $i));
            AuditLog::create([
                'actor_id' => $actor->id, 'action' => 'did.thing',
            ]);
        }

        $this->actingAs($om);
        $page = new AuditLogs;
        $page->mount();
        $this->assertSame(101, $page->actorsTotal);
        $this->assertCount(100, $page->actors);
        $this->assertNotContains('Actor V184 101',
            array_column($page->actors, 'name'));

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/audit-log.blade.php'));
        $this->assertStringContainsString(
            'of {{ $actorsTotal }} actors (A–Z)', $blade);
    }

    public function test_v184_quality_legacy_status_priority_decision(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V184');
        $worker = $this->staff(StaffRole::Social, 'Worker QA V184');
        $task = Task::create([
            'title' => 'QA task V184', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'high',
        ]);
        $review = QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $om->id,
            'decision' => 'rework', 'score' => 3,
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => ' Submitted ', 'priority' => ' High ']);
        DB::table('qa_reviews')->where('id', $review->id)
            ->update(['decision' => ' Rework ']);

        $this->actingAs($om);
        $page = new QualityReview;
        $page->mount(app(QualityService::class));
        $this->assertSame('submitted', $page->queue[0]['status']);
        $this->assertSame('high', $page->queue[0]['priority']);
        $this->assertSame('rework',
            $page->queue[0]['past_reviews'][0]['decision']);
    }
}
