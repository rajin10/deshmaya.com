<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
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
            // V134: store() false hole file hariye faka
            // message "sent" hoto — agei fail, baki cleanup.
            $path = $file->store('conversations/'.$conversation->id, 'local');
            if (! is_string($path) || $path === '') {
                foreach ($stored as $item) {
                    \Illuminate\Support\Facades\Storage::disk('local')->delete($item['path']);
                }

                return $this->fail($request, 'File could not be saved. Try again.', 500);
            }
            $stored[] = [
                // V118: private local disk, public link na.
                'path' => $path,
                'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255), // V108: lomba naam varchar(255) overflow 500 + orphan file
                'mime' => mb_substr((string) $file->getMimeType(), 0, 100),
                'size' => $file->getSize(),
            ];
        }

        try {
            $message = $conversations->send($request->user(), $conversation,
                $validated['body'] ?? null, $stored,
                (bool) ($validated['is_urgent'] ?? false));
        } catch (\Throwable $e) {
            // V118: sudhu DomainException na, jekono fail ei
            // stored file muche dao — orphan jombe na.
            foreach ($stored as $item) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($item['path']);
            }
            if ($e instanceof \DomainException) {
                return $this->fail($request, $e->getMessage(), 422);
            }
            report($e);

            return $this->fail($request, 'Message could not be sent. Try again.', 500);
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
            // V154: JSON true/1.0 integer rule e 1 hoye jeto.
            'user_id' => ['required', 'integer', \App\Support\TextGuard::integerValue(), \Illuminate\Validation\Rule::exists('users', 'id')->whereNull('deleted_at')], // V134: soft-deleted id raw 404 na
        ]);

        // V120: role soriye neya / non-staff actor nijeo
        // direct thread khulte parbe na.
        if (! $conversations->isActiveStaff($request->user())) {
            return $this->fail($request, 'You do not have access to direct messages.', 403);
        }
        // V155: Viewer read-only — notun direct thread o khulbe
        // na (admin exempt, V144 pattern).
        if ($request->user()->isReadOnlyViewer()) {
            return $this->fail($request, 'Viewer account is read-only.', 403);
        }
        $other = User::findOrFail($validated['user_id']);
        if ($other->id === $request->user()->id) {
            return $this->fail($request, 'Choose another person for a direct message.', 422);
        }
        // V119: picker active staff sudhu dekhay, kintu direct
        // POST e inactive/non-staff id dileo thread banto.
        if (! $conversations->isActiveStaff($other)) {
            return $this->fail($request, 'Choose an active staff member for a direct message.', 422);
        }

        $conversation = $conversations->directBetween($request->user(), $other);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'conversation_id' => $conversation->id]);
        }

        // V100: Sales/BD inbox lives in their own panel; sending
        // them to /operations was a 403 dead-end after tapping a
        // colleague's name.
        $base = match ($request->user()->staffRole()?->panelId()) {
            'sales-manager' => '/sales',
            'business-development' => '/business-development',
            'quality-export' => '/quality-export',
            // V136: team panel-o nijer inbox, /operations 403.
            'team' => '/team',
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
            'user_ids.*' => ['integer', \App\Support\TextGuard::integerValue(), 'exists:users,id'],
            // V139: ZWSP-only title blank announcement hoto.
            'title' => ['nullable', 'string', 'max:255', \App\Support\TextGuard::visible()],
            'body' => ['required', 'string', 'max:5000', \App\Support\TextGuard::visible()],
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
            // V110: broadcast er nijer message pin hobe,
            // latest reply na.
            $pinId = $conversation->broadcastMessageId;
            $conversation->messages()
                ->when($pinId, fn ($q) => $q->whereKey($pinId))
                ->latest()->first()?->update(['is_pinned' => true]);
        }

        return $this->ok($request, 'Broadcast sent.', ['conversation_id' => $conversation->id]);
    }

    /**
     * V118: private attachment — conversation access thaklei
     * file pabe. Notun file local disk e, purono public file
     * o ei route diyei (auth chara na). Image/audio/pdf
     * inline (inbox e dekhabe/shunbe), baki download.
     */
    public function attachment(Request $request, MessageAttachment $attachment, ConversationService $conversations): \Symfony\Component\HttpFoundation\Response
    {
        $message = $attachment->message;
        if (! $message || ! $message->conversation) {
            return response()->json(['ok' => false, 'message' => 'File not found.'], 404);
        }
        if (! $conversations->canAccess($request->user(), $message->conversation)) {
            return response()->json(['ok' => false, 'message' => 'You do not have access to this conversation.'], 403);
        }

        $disk = null;
        foreach (['local', 'public'] as $name) {
            $candidate = \Illuminate\Support\Facades\Storage::disk($name);
            if ($candidate->exists($attachment->path)) {
                $disk = $candidate;
                break;
            }
        }
        if (! $disk) {
            return response()->json(['ok' => false, 'message' => 'File not found.'], 404);
        }

        $mime = (string) ($attachment->mime ?: $disk->mimeType($attachment->path) ?: 'application/octet-stream');
        $inline = str_starts_with($mime, 'image/')
            || str_starts_with($mime, 'audio/')
            || $mime === 'application/pdf';

        // V128: polyglot file (image header + HTML) browser
        // sniff kore dashboard origin e HTML chalate parto.
        return $disk->response($attachment->path,
            $attachment->original_name ?: basename($attachment->path),
            ['Content-Type' => $mime,
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => 'sandbox'],
            $inline ? 'inline' : 'attachment');
    }

    public function pin(Request $request, Message $message, ConversationService $conversations): JsonResponse|RedirectResponse
    {
        // V121: form desired is_pinned pathale double-submit
        // abar ulta toggle korbe na; na pathale purono toggle.
        $request->validate(['is_pinned' => ['nullable', 'boolean']]);
        try {
            $message = $conversations->togglePin(
                $request->user(),
                $message,
                $request->has('is_pinned') && $request->input('is_pinned') !== null
                    ? $request->boolean('is_pinned')
                    : null
            );
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 403);
        }

        return $this->ok($request, $message->is_pinned ? 'Message pinned.' : 'Message unpinned.',
            ['message_id' => $message->id, 'is_pinned' => $message->is_pinned]);
    }

    public function convertToTask(Request $request, Message $message, ConversationService $conversations): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'assigned_to' => ['required', 'integer', \App\Support\TextGuard::integerValue(), 'exists:users,id'],
            'due_at' => ['nullable', DateInput::moment()],
            // V139: ZWSP-only title blank task title hoto.
            'title' => ['nullable', 'string', 'max:255', \App\Support\TextGuard::visible()],
        ]);

        try {
            // V105: due_at Dhaka wall-clock — UTC te convert na
            // korle task 6 ghonta late store hoto.
            $task = $conversations->convertMessageToTask($request->user(), $message,
                $validated['assigned_to'], DateInput::dueAtUtc($validated['due_at'] ?? null),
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
