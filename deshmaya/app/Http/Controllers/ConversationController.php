<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Conversation endpoints (dashboard Step 6). Authorization lives in
 * ConversationService; JSON for fetch, redirect-back for Blade forms.
 */
class ConversationController extends Controller
{
    public function storeMessage(Request $request, Conversation $conversation, ConversationService $conversations): JsonResponse|RedirectResponse
    {
        if (! $conversations->available()) {
            return $this->fail($request, 'Conversation is starting; try after the next deploy.', 503);
        }

        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:5000'],
            'is_urgent' => ['nullable', 'boolean'],
            'attachments' => ['nullable', 'array', 'max:5'],
            'attachments.*' => ['file', 'max:10240',
                'mimes:jpg,jpeg,png,gif,webp,pdf,mp3,wav,ogg,m4a,webm,mp4,aac,doc,docx,xls,xlsx,txt,zip'],
        ]);

        // V97: access check er age file public disk e save hoto —
        // non-participant POST korlei orphan file jome jeto.
        if (! $conversations->canAccess($request->user(), $conversation)) {
            return $this->fail($request, 'You do not have access to this conversation.', 403);
        }

        $stored = [];
        foreach ($request->file('attachments', []) as $file) {
            $stored[] = [
                'path' => $file->store('conversations/'.$conversation->id, 'public'),
                'original_name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size' => $file->getSize(),
            ];
        }

        try {
            $message = $conversations->send($request->user(), $conversation,
                $validated['body'] ?? null, $stored,
                (bool) ($validated['is_urgent'] ?? false));
        } catch (\DomainException $e) {
            foreach ($stored as $item) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($item['path']);
            }

            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Message sent.', [
            'message_id' => $message->id, 'conversation_id' => $conversation->id,
        ]);
    }

    /** Start (or reopen) a 1:1 with an employee. */
    public function direct(Request $request, ConversationService $conversations): JsonResponse|RedirectResponse
    {
        if (! $conversations->available()) {
            return $this->fail($request, 'Conversation is starting; try after the next deploy.', 503);
        }

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $other = User::findOrFail($validated['user_id']);
        if ($other->id === $request->user()->id) {
            return $this->fail($request, 'Choose another person for a direct message.', 422);
        }

        $conversation = $conversations->directBetween($request->user(), $other);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'conversation_id' => $conversation->id]);
        }

        // V100: Sales/BD inbox lives in their own panel; sending
        // them to /operations was a 403 dead-end after tapping a
        // colleague's name.
        $base = match ($request->user()->role?->panelId()) {
            'sales-manager' => '/sales',
            'business-development' => '/business-development',
            'quality-export' => '/quality-export',
            default => '/operations',
        };

        return redirect(url($base.'/inbox?conversation='.$conversation->id));
    }

    /** OM broadcast to all / one role / selected people. */
    public function broadcast(Request $request, ConversationService $conversations): JsonResponse|RedirectResponse
    {
        if (! $conversations->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can broadcast.', 403);
        }

        $validated = $request->validate([
            'audience' => ['required', 'string', 'max:40'],
            'user_ids' => ['nullable', 'array', 'max:500'],
            'user_ids.*' => ['integer', 'exists:users,id'],
            'title' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:5000'],
            'is_urgent' => ['nullable', 'boolean'],
            'pin' => ['nullable', 'boolean'],
        ]);

        try {
            $conversation = $conversations->broadcast(
                $request->user(), $validated['audience'],
                $validated['user_ids'] ?? null, $validated['body'],
                $validated['title'] ?? null, (bool) ($validated['is_urgent'] ?? false));
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        if (! empty($validated['pin'])) {
            $conversation->messages()->latest()->first()?->update(['is_pinned' => true]);
        }

        return $this->ok($request, 'Broadcast sent.', ['conversation_id' => $conversation->id]);
    }

    public function pin(Request $request, Message $message, ConversationService $conversations): JsonResponse|RedirectResponse
    {
        try {
            $message = $conversations->togglePin($request->user(), $message);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 403);
        }

        return $this->ok($request, $message->is_pinned ? 'Message pinned.' : 'Message unpinned.',
            ['message_id' => $message->id, 'is_pinned' => $message->is_pinned]);
    }

    public function convertToTask(Request $request, Message $message, ConversationService $conversations): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
            'due_at' => ['nullable', DateInput::moment()],
            'title' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $task = $conversations->convertMessageToTask($request->user(), $message,
                $validated['assigned_to'], $validated['due_at'] ?? null,
                $validated['title'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Message converted to task.', ['task_id' => $task->id]);
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        }

        return back()->with('conversation_status', $message);
    }

    protected function fail(Request $request, string $message, int $code): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->isMethod('GET')) {
            return response()->json(['ok' => false, 'message' => $message], $code);
        }

        return back()->withInput()->with('conversation_error', $message);
    }
}
