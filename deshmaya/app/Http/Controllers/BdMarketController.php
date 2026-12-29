<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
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
        // V94: deactivated account panel e dhukte pare na, kintu
        // purono session theke direct POST e write hoto. Null-safe:
        // is_active null (purono row) hole badha na.
        if ($user && $user->is_active === false) {
            return back()->with('bd_error', 'Your account is inactive. Ask OM.');
        }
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
    private function contactDetailError(?string ...$texts): ?string
    {
        // V100: shared ContactGuard — bullet/en-dash/star/pipe
        // phone, zero-width split, Devanagari digit ar
        // "john at gmail dot com" age bypass korto.
        foreach ($texts as $text) {
            if (\App\Support\ContactGuard::contains($text)) {
                return 'No phone or email here. Sales keeps buyer contact details.';
            }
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
            'event_date' => ['nullable', DateInput::day()],
            'status' => ['nullable', Rule::in(BdNote::STATUSES)],
        ]);
        // V90: title/country teo contact rakha jeto, ekhon sob field.
        if ($error = $this->contactDetailError(
            $validated['title'], $validated['body'] ?? null,
            $validated['country'] ?? null)) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V93: double submit e ek-i note duibar save hoto.
        // V97: country alada hole same title/date legit (UK sample
        // ar Malaysia sample) — age reject hoto.
        $titleKey = mb_strtolower(preg_replace('/\s+/', ' ', trim($validated['title'])));
        $countryKey = mb_strtolower(preg_replace('/\s+/', ' ',
            trim((string) ($validated['country'] ?? ''))));
        $duplicate = BdNote::where('created_by', $request->user()->id)
            ->where('type', $validated['type'])
            ->when($validated['event_date'] ?? null,
                fn ($q, $d) => $q->whereDate('event_date', $d),
                fn ($q) => $q->whereNull('event_date'))
            ->get()
            ->contains(fn ($n) => mb_strtolower(
                preg_replace('/\s+/', ' ', trim($n->title))) === $titleKey
                && mb_strtolower(preg_replace('/\s+/', ' ',
                    trim((string) $n->country))) === $countryKey);
        if ($duplicate) {
            return back()->withInput()
                ->with('bd_error', 'This note is already saved.');
        }
        $note = BdNote::create([
            ...$validated,
            'status' => $validated['status'] ?? 'open',
            'created_by' => $request->user()->id,
        ]);
        Audit::log('bd.note_created', $note, after: ['type' => $note->type], actor: $request->user());

        return back()->with('bd_status', $note->typeLabel().' saved.');
    }

    // V99: note status (sample planned->sent->received) bodlanor
    // kono path chilo na; duplicate guard e re-save o badha dito,
    // delete+recreate chara tracker egoto na. Owner/OM sudhu.
    public function updateNoteStatus(Request $request, BdNote $note): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        if (! $this->canDelete($request, $note->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this note.');
        }
        $validated = $request->validate([
            'status' => ['required', Rule::in(BdNote::STATUSES)],
        ]);
        $before = $note->status;
        $note->update(['status' => $validated['status']]);
        Audit::log('bd.note_status', $note,
            before: ['status' => $before], after: ['status' => $note->status],
            actor: $request->user());

        return back()->with('bd_status', 'Note: '.ucfirst($note->status).'.');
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
        if ($error = $this->contactDetailError(
            $validated['name'], $validated['country'] ?? null,
            $validated['contact_note'] ?? null)) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V93: double submit e ek-i partner duibar save hoto,
        // list/status split hoto.
        // V102: closed lead abar add kora jabe (notun kore
        // jogajog hole); active duplicate ekhono badha.
        $key = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));
        $duplicate = BdPartner::all()
            ->reject(fn ($p) => $p->status === 'closed')
            ->contains(fn ($p) => $key($p->name) === $key($validated['name'])
                && $key($p->country) === $key($validated['country'] ?? ''));
        if ($duplicate) {
            return back()->withInput()
                ->with('bd_error', 'This partner is already saved.');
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
        // V100: note status/delete e owner rule chilo, partner
        // status e chilo na — jekono BD onner partner close/
        // reopen korte parto.
        if (! $this->canDelete($request, $partner->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this partner.');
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
        if ($error = $this->contactDetailError($validated['country'])) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V101: onek ager month er target save hole list e
        // dekhai jeto na (last month theke show), delete o
        // unreachable. Last month er age na.
        if ($validated['month'] < now('Asia/Dhaka')->subMonth()->format('Y-m')) {
            return back()->withInput()
                ->with('bd_error', 'Target month is too old. Choose last month or later.');
        }
        // V102: onek durer month (typo te 2099) target list er
        // 30 slot kheye cholti month lukiye dito. 12 month cap.
        if ($validated['month'] > now('Asia/Dhaka')->startOfMonth()
            ->addMonths(12)->format('Y-m')) {
            return back()->withInput()
                ->with('bd_error', 'Target month is too far. Choose within 12 months.');
        }
        // V92: "United Kingdom" ar " united  kingdom " alada row
        // hoto — target split, actual count o ek row tei asto.
        // Space trim kore case-insensitive khuje ek-i row update.
        $country = preg_replace('/\s+/', ' ', trim($validated['country']));
        $target = BdTarget::where('month', $validated['month'])
            ->whereRaw('LOWER(country) = ?', [mb_strtolower($country)])
            ->first() ?? new BdTarget([
                'country' => $country, 'month' => $validated['month'],
            ]);
        // V94: onno jon er target row overwrite kora jeto (delete
        // e owner rule chilo, save e chilo na). Owner/OM/admin sudhu.
        if ($target->exists
            && ! $this->canDelete($request, $target->created_by)) {
            return back()->withInput()
                ->with('bd_error', 'Only the owner or OM can change this target.');
        }
        $before = $target->exists ? (int) $target->target_enquiries : null;
        $target->target_enquiries = $validated['target_enquiries'];
        $target->created_by ??= $request->user()->id;
        $target->save();
        Audit::log('bd.target_saved', $target,
            before: ['target_enquiries' => $before],
            after: ['country' => $target->country, 'month' => $target->month,
                'target_enquiries' => (int) $target->target_enquiries],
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
        // V94: closed enquiry BD bodlate parbe na, OM/admin parbe.
        $user = $request->user();
        if ($quote->status === QuoteRequest::STATUS_CLOSED
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager) {
            return back()->withInput()
                ->with('bd_error', 'Closed quote is locked; ask OM.');
        }
        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'follow_up_at' => ['nullable', DateInput::day()],
            'buyer_type' => ['nullable', Rule::in(BdPartner::TYPES)],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        // V99: stale page theke save korle Sales er notun assign/
        // follow-up chupchap muche jeto. Form render er por
        // enquiry bodle gele refresh korte bolbe, write hobe na.
        if (! empty($validated['expected_updated_at'])
            && $validated['expected_updated_at']
                !== $quote->updated_at?->toDateTimeString()) {
            return back()->withInput()
                ->with('bd_error', 'This enquiry changed. Refresh the page, then save again.');
        }
        // V102: past follow-up mane sathe sathe overdue — typo
        // te purono date boshto. Aj (Dhaka) ba pore hote hobe;
        // clear (empty) cholbe.
        // V103: overdue follow-up unchanged rekhe owner assign kora
        // jeto na — ager date-i hole cholbe, notun past date na.
        if (! empty($validated['follow_up_at'])
            && $validated['follow_up_at'] < now('Asia/Dhaka')->toDateString()
            && $validated['follow_up_at'] !== $quote->follow_up_at?->toDateString()) {
            return back()->withInput()
                ->with('bd_error', 'Follow-up date must be today or later.');
        }
        // V102: owner lock — assigned enquiry BD onno jon ke
        // dite ba unassign korte parbe na, OM/admin parbe.
        // Unassigned BD assign korte parbe; same owner pathano
        // ba assigned_to na pathano (follow-up clear) cholbe.
        if (! empty($quote->assigned_to)
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager
            && array_key_exists('assigned_to', $validated)
            && (empty($validated['assigned_to'])
                || (int) $validated['assigned_to'] !== (int) $quote->assigned_to)) {
            return back()->withInput()
                ->with('bd_error', 'Already assigned. Ask OM to change owner.');
        }
        if (! empty($validated['assigned_to'])) {
            $assignee = User::find($validated['assigned_to']);
            if (! $assignee || $assignee->is_active === false
                || (! $assignee->is_admin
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
        // V94: field na pathale ager value thakbe (absent mane
        // clear na); empty string pathale clear hobe.
        $changes = [];
        foreach (['assigned_to', 'follow_up_at', 'buyer_type'] as $field) {
            if (array_key_exists($field, $validated)) {
                $changes[$field] = $validated[$field];
            }
        }
        $quote->update($changes);
        Audit::log('bd.quote_assigned', $quote, before: $before,
            after: [
                'assigned_to' => $quote->assigned_to,
                'follow_up_at' => $quote->follow_up_at?->toDateString(),
                'buyer_type' => $quote->buyer_type,
            ], actor: $request->user());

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
            'due_at' => ['nullable', DateInput::day()],
        ]);
        if ($error = $this->contactDetailError($validated['title'])) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V102: past due date e task banei "Late" dekhaito.
        if (! empty($validated['due_at'])
            && $validated['due_at'] < now('Asia/Dhaka')->toDateString()) {
            return back()->withInput()
                ->with('bd_error', 'Task due date must be today or later.');
        }
        // V90: inactive / non-staff ke task na (Sales quick task e
        // guard chilo, BD te chilo na).
        if (! empty($validated['assigned_to'])) {
            $assignee = User::find($validated['assigned_to']);
            if (! $assignee || $assignee->is_active === false
                || ($assignee->role === null && ! $assignee->is_admin)) {
                return back()->withInput()
                    ->with('bd_error', 'Choose an active staff member.');
            }
        }
        // V97: double submit e ek-i task duibar banto (Sales quick
        // task eo same fix). Open task same title+person+due hole
        // badha; done hole abar deya jabe.
        $assigneeId = $validated['assigned_to'] ?? $request->user()->id;
        $titleKey = mb_strtolower(preg_replace('/\s+/', ' ', trim($validated['title'])));
        $duplicate = Task::where('assigned_to', $assigneeId)
            ->where('assigned_by', $request->user()->id)
            ->whereIn('status', array_merge(Task::OPEN_STATUSES,
                ['submitted', 'qa_review']))
            ->get()
            ->contains(fn ($t) => mb_strtolower(
                preg_replace('/\s+/', ' ', trim($t->title))) === $titleKey
                && ($t->due_at?->copy()->setTimezone('Asia/Dhaka')->toDateString() ?? '') === ($validated['due_at'] ?? ''));
        if ($duplicate) {
            return back()->withInput()
                ->with('bd_error', 'This open task is already saved for this person.');
        }
        // V101: direct Task::create e task thread/brief asset
        // banto na (Sales quick task e bane). TaskService diye.
        // Due date-only mane oi diner sesh — age midnight e
        // save hoye sokal thekei "Late" dekhaito.
        try {
            $task = app(TaskService::class)->assign($request->user(), [
                'title' => $validated['title'],
                'assigned_to' => $assigneeId,
                'priority' => 'normal',
                // V103: Dhaka diner sesh UTC te — age 23:59 UTC
                // (porer din sokal Dhaka) save hoto, Late deri hoto.
                'due_at' => ! empty($validated['due_at'])
                    ? \Illuminate\Support\Carbon::parse($validated['due_at'].' 23:59:59', 'Asia/Dhaka')->utc()->toDateTimeString()
                    : null,
            ], [[
                'type' => 'brief',
                'title' => $validated['title'],
                'note' => $validated['title'],
                'is_required' => true,
            ]]);
        } catch (\DomainException $e) {
            return back()->withInput()->with('bd_error', $e->getMessage());
        }
        Audit::log('bd.task_created', $task, after: ['assigned_to' => $task->assigned_to], actor: $request->user());

        return back()->with('bd_status', 'Task created.');
    }
}
