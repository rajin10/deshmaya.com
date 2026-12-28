<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Business Development market workspace writes.
 * BD / OM / admin only. Delete: own row or OM/admin.
 * No buyer contact details are accepted or stored here.
 */
class BdMarketController extends Controller
{
    private function guard(Request $request): ?RedirectResponse
    {
        $user = $request->user();
        if (! $user || (! $user->is_admin
            && $user->role !== StaffRole::BusinessDevelopment
            && $user->role !== StaffRole::OperationManager)) {
            return back()->with('bd_error', 'Only Business Development can use the market workspace.');
        }

        return null;
    }

    private function canDelete(Request $request, ?int $createdBy): bool
    {
        $user = $request->user();

        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::OperationManager
            || $createdBy === $user->id);
    }

    /** Reject phone/email looking text: contact details stay with Sales. */
    private function contactDetailError(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }
        if (preg_match('/[\w.+-]+@[\w-]+\.[\w.]+/', $text)
            || preg_match('/\+?\d[\d\s-]{7,}\d/', $text)) {
            return 'No phone or email here. Sales keeps buyer contact details.';
        }

        return null;
    }

    public function storeNote(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(BdNote::TYPES))],
            'title' => ['required', 'string', 'max:180'],
            'body' => ['nullable', 'string', 'max:3000'],
            'country' => ['nullable', 'string', 'max:100'],
            'event_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(BdNote::STATUSES)],
        ]);
        if ($error = $this->contactDetailError($validated['body'] ?? null)) {
            return back()->withInput()->with('bd_error', $error);
        }
        $note = BdNote::create([
            ...$validated,
            'status' => $validated['status'] ?? 'open',
            'created_by' => $request->user()->id,
        ]);
        Audit::log('bd.note_created', $note, after: ['type' => $note->type], actor: $request->user());

        return back()->with('bd_status', $note->typeLabel().' saved.');
    }

    public function deleteNote(Request $request, BdNote $note): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        if (! $this->canDelete($request, $note->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
        }
        Audit::log('bd.note_deleted', $note, before: ['type' => $note->type], actor: $request->user());
        $note->delete();

        return back()->with('bd_status', 'Deleted.');
    }

    public function storePartner(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'country' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(BdPartner::TYPES)],
            'status' => ['nullable', Rule::in(BdPartner::STATUSES)],
            'contact_note' => ['nullable', 'string', 'max:500'],
        ]);
        if ($error = $this->contactDetailError($validated['contact_note'] ?? null)) {
            return back()->withInput()->with('bd_error', $error);
        }
        $partner = BdPartner::create([
            ...$validated,
            'status' => $validated['status'] ?? 'lead',
            'created_by' => $request->user()->id,
        ]);
        Audit::log('bd.partner_created', $partner, after: ['status' => $partner->status], actor: $request->user());

        return back()->with('bd_status', 'Partner saved.');
    }

    public function updatePartnerStatus(Request $request, BdPartner $partner): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'status' => ['required', Rule::in(BdPartner::STATUSES)],
        ]);
        $before = $partner->status;
        $partner->update(['status' => $validated['status']]);
        Audit::log('bd.partner_status', $partner,
            before: ['status' => $before], after: ['status' => $partner->status],
            actor: $request->user());

        return back()->with('bd_status', 'Partner: '.ucfirst($partner->status).'.');
    }

    public function deletePartner(Request $request, BdPartner $partner): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        if (! $this->canDelete($request, $partner->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
        }
        Audit::log('bd.partner_deleted', $partner, actor: $request->user());
        $partner->delete();

        return back()->with('bd_status', 'Partner deleted.');
    }

    public function storeTarget(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'country' => ['required', 'string', 'max:100'],
            'month' => ['required', 'date_format:Y-m'],
            'target_enquiries' => ['required', 'integer', 'min:0', 'max:100000'],
        ]);
        $target = BdTarget::firstOrNew([
            'country' => $validated['country'], 'month' => $validated['month'],
        ]);
        $target->target_enquiries = $validated['target_enquiries'];
        $target->created_by ??= $request->user()->id;
        $target->save();
        Audit::log('bd.target_saved', $target,
            after: ['country' => $target->country, 'month' => $target->month],
            actor: $request->user());

        return back()->with('bd_status', 'Target saved.');
    }

    public function deleteTarget(Request $request, BdTarget $target): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        if (! $this->canDelete($request, $target->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
        }
        Audit::log('bd.target_deleted', $target, actor: $request->user());
        $target->delete();

        return back()->with('bd_status', 'Target deleted.');
    }

    /** Assign an enquiry to Sales + follow-up date + buyer type. */
    public function assignQuote(Request $request, QuoteRequest $quote): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        if (! Schema::hasColumn('quote_requests', 'assigned_to')) {
            return back()->with('bd_error', 'Assignment is not ready yet. Ask OM to run updates.');
        }
        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'follow_up_at' => ['nullable', 'date'],
            'buyer_type' => ['nullable', Rule::in(BdPartner::TYPES)],
        ]);
        if (! empty($validated['assigned_to'])) {
            $assignee = User::find($validated['assigned_to']);
            if (! $assignee || (! $assignee->is_admin
                && $assignee->role !== StaffRole::SalesManager
                && $assignee->role !== StaffRole::OperationManager)) {
                return back()->withInput()->with('bd_error', 'Assign to Sales or OM only.');
            }
        }
        $before = [
            'assigned_to' => $quote->assigned_to,
            'follow_up_at' => $quote->follow_up_at?->toDateString(),
            'buyer_type' => $quote->buyer_type,
        ];
        $quote->update([
            'assigned_to' => $validated['assigned_to'] ?? null,
            'follow_up_at' => $validated['follow_up_at'] ?? null,
            'buyer_type' => $validated['buyer_type'] ?? null,
        ]);
        Audit::log('bd.quote_assigned', $quote, before: $before,
            after: ['assigned_to' => $quote->assigned_to], actor: $request->user());

        return back()->with('bd_status', 'Enquiry updated.');
    }

    /** Simple task create from the BD market page (title + person). */
    public function storeTask(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'due_at' => ['nullable', 'date'],
        ]);
        $task = Task::create([
            'title' => $validated['title'],
            'assigned_to' => $validated['assigned_to'] ?? $request->user()->id,
            'assigned_by' => $request->user()->id,
            'status' => 'new',
            'priority' => 'normal',
            'due_at' => $validated['due_at'] ?? null,
        ]);
        Audit::log('bd.task_created', $task, after: ['assigned_to' => $task->assigned_to], actor: $request->user());

        return back()->with('bd_status', 'Task created.');
    }
}
