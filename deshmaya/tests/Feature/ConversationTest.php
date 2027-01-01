<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Message;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Step 6: conversation. Written in Step 6, not run locally. */
class ConversationTest extends TestCase
{
    use RefreshDatabase;

    protected function staffUser(StaffRole $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_direct_conversation_is_idempotent(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);
        $service = app(ConversationService::class);

        $first = $service->directBetween($om, $worker);
        $second = $service->directBetween($worker, $om);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('conversations', 1);
    }

    public function test_non_participant_blocked_but_om_sees_work_channels(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $one = $this->staffUser(StaffRole::ContentLead);
        $two = $this->staffUser(StaffRole::Creative);
        $outsider = $this->staffUser(StaffRole::Social);
        $service = app(ConversationService::class);

        $direct = $service->directBetween($one, $two);
        $this->assertFalse($service->canAccess($outsider, $direct));
        // Direct 1:1 stays private even for the OM.
        $this->assertFalse($service->canAccess($om, $direct));

        $task = app(TaskService::class)->assign($om, [
            'title' => 'Caption', 'assigned_to' => $one->id,
        ], [['type' => 'source_link', 'title' => 'Brief',
            'url' => 'https://example.com', 'is_required' => true]]);
        $thread = $service->ensureTaskThread($task);

        $this->assertTrue($service->canAccess($om, $thread));
        $this->assertTrue($service->canAccess($one, $thread));
        $this->assertFalse($service->canAccess($outsider, $thread));

        try {
            $service->send($outsider, $thread, 'I should not be here');
            $this->fail('Outsider send should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('access', $e->getMessage());
        }
    }

    public function test_broadcast_om_only_with_read_receipt_and_urgent_flag(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::SalesManager);
        $service = app(ConversationService::class);

        try {
            $service->broadcast($worker, 'all', null, 'Not allowed');
            $this->fail('Worker broadcast should fail');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Operation Manager', $e->getMessage());
        }

        $broadcast = $service->broadcast($om, 'all', null,
            'Shipment packing starts tomorrow', 'Announcement', urgent: true);

        $message = Message::where('conversation_id', $broadcast->id)->first();
        $this->assertTrue((bool) $message->is_urgent);
        $this->assertSame(1, $service->unreadCount($worker));

        $receipts = $service->readReceipts($broadcast);
        $workerReceipt = $receipts->first(fn ($r) => $r['user']->id === $worker->id);
        $this->assertFalse($workerReceipt['has_read']);

        $service->markRead($worker, $broadcast);
        $this->assertSame(0, $service->unreadCount($worker));
        $receipts = $service->readReceipts($broadcast);
        $workerReceipt = $receipts->first(fn ($r) => $r['user']->id === $worker->id);
        $this->assertTrue($workerReceipt['has_read']);
    }

    public function test_message_to_task_and_unread_mark_read(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::Creative);
        $service = app(ConversationService::class);

        $direct = $service->directBetween($om, $worker);
        $message = $service->send($worker, $direct, 'Buyer photo pack ready for review');
        $this->assertSame(1, $service->unreadCount($om));

        $task = $service->convertMessageToTask($om, $message, $worker->id);
        $this->assertInstanceOf(Task::class, $task);
        $this->assertSame($worker->id, $task->assigned_to);
        $this->assertDatabaseHas('audit_logs', ['action' => 'message.converted_to_task']);

        $service->markRead($om, $direct);
        $this->assertSame(0, $service->unreadFor($om, $direct));
    }

    public function test_task_thread_auto_system_message_on_transition(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);
        $tasks = app(TaskService::class);
        $service = app(ConversationService::class);

        $task = $tasks->assign($om, [
            'title' => 'Post caption', 'assigned_to' => $worker->id,
        ], [['type' => 'source_link', 'title' => 'Brief',
            'url' => 'https://example.com', 'is_required' => true]]);

        $thread = $service->ensureTaskThread($task);
        $this->assertNotNull($thread);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $thread->id, 'type' => 'system',
        ]);

        $tasks->transition($worker, $task, 'accepted');
        $bodies = Message::where('conversation_id', $thread->id)
            ->where('type', 'system')->pluck('body')->implode(' ');
        $this->assertStringContainsString('Accepted', $bodies);
    }

    public function test_v118_attachment_private_route_and_delete_removes_file(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake('public');
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);
        $outsider = $this->staffUser(StaffRole::Social);
        $service = app(ConversationService::class);
        $direct = $service->directBetween($om, $worker);

        $this->actingAs($worker)->post(
            route('conversations.messages.store', $direct->id), [
                'body' => 'Private file',
                'attachments' => [\Illuminate\Http\UploadedFile::fake()
                    ->create('note.pdf', 10, 'application/pdf')],
            ])->assertSessionHas('conversation_status');

        // Notun file private local disk e, public e na.
        $this->assertCount(1, \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('public')->allFiles());

        $attachment = \App\Models\MessageAttachment::firstOrFail();
        $this->assertStringContainsString('/messages/attachments/', $attachment->url());

        // Participant route diye pabe (pdf inline), outsider 403.
        $this->actingAs($om)->get($attachment->url())->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($outsider)->get($attachment->url())->assertForbidden();

        // Legacy public file o auth-gated route diyei asbe.
        \Illuminate\Support\Facades\Storage::disk('public')
            ->put('conversations/legacy.pdf', 'legacy');
        $legacyMessage = $service->send($worker, $direct, 'Legacy');
        $legacy = $legacyMessage->attachments()->create([
            'path' => 'conversations/legacy.pdf',
            'original_name' => 'legacy.pdf',
            'mime' => 'application/pdf', 'size' => 6,
        ]);
        $this->actingAs($om)->get($legacy->url())->assertOk();
        $this->actingAs($outsider)->get($legacy->url())->assertForbidden();

        // Delete hole row + file duitai jabe, route 404.
        $message = $attachment->message;
        $service->deleteMessage($worker, $message);
        $this->assertDatabaseMissing('message_attachments', ['id' => $attachment->id]);
        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
        $this->actingAs($om)->get($attachment->url())->assertNotFound();
    }

    public function test_v140_any_file_type_can_be_attached_and_downloaded_privately(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $om = $this->staffUser(StaffRole::OperationManager);
        $worker = $this->staffUser(StaffRole::ContentLead);
        $conversation = app(ConversationService::class)->directBetween($om, $worker);

        $this->actingAs($worker)->post(
            route('conversations.messages.store', $conversation->id), [
                'body' => 'Project archive',
                'attachments' => [\Illuminate\Http\UploadedFile::fake()
                    ->createWithContent('source.7z', 'private archive bytes')],
            ])->assertSessionHas('conversation_status');

        $attachment = \App\Models\MessageAttachment::firstOrFail();
        $this->assertSame('source.7z', $attachment->original_name);
        $this->assertCount(1, \Illuminate\Support\Facades\Storage::disk('local')->allFiles());

        $response = $this->actingAs($worker)->get($attachment->url())->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', 'sandbox');
        $this->assertStringContainsString(
            'attachment',
            strtolower((string) $response->headers->get('Content-Disposition'))
        );
    }
}
