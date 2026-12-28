<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\Message;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\SalesTarget;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\TaskService;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Sales dashboard tools (points 58/59/62/67/85/87/88/94/98/99/100).
 * Short actions, real data only, every change audit-logged.
 */
class SalesToolsController extends Controller
{
    protected function isSalesOrManager($user): bool
    {
        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::SalesManager
            || $user->role === StaffRole::OperationManager);
    }

    protected function isManager($user): bool
    {
        return (bool) $user && ($user->is_admin
            || $user->role === StaffRole::OperationManager);
    }

    protected function isStaff($user): bool
    {
        return (bool) $user && ($user->is_admin || $user->role !== null);
    }

    /** 58: assign a quote owner (Sales/OM). */
    public function assignQuote(Request $request, QuoteRequest $quote): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('quote_error', 'Only Sales can assign quotes.');
        }

        try {
            $validated = $request->validate([
                'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()
                ->with('quote_form_id', $quote->id);
        }

        $owner = ! empty($validated['assigned_to'])
            ? User::find($validated['assigned_to']) : null;
        if ($owner && $owner->role === null && ! $owner->is_admin) {
            return back()->withInput()->with('quote_form_id', $quote->id)
                ->with('quote_error', 'Choose a staff member as owner.');
        }

        $before = ['assigned_to' => $quote->assigned_to];
        $quote->update(['assigned_to' => $owner?->id]);
        Audit::log('quote.assigned', $quote, before: $before,
            after: ['assigned_to' => $quote->assigned_to], actor: $user);

        return back()->with('quote_status', $owner
            ? 'Owner set: '.$owner->name.'.' : 'Owner cleared.');
    }

    /** 59 + 85: quote note, amount (user-given only), follow-up date. */
    public function quoteDetails(Request $request, QuoteRequest $quote): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('quote_error', 'Only Sales can edit quotes.');
        }

        try {
            $validated = $request->validate([
                'note' => ['nullable', 'string', 'max:2000'],
                'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
                'currency' => ['required', 'in:BDT,USD'],
                'follow_up_at' => ['nullable', 'date'],
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()
                ->with('quote_form_id', $quote->id);
        }

        $before = $quote->only(['note', 'amount', 'currency', 'follow_up_at']);
        $quote->update([
            'note' => $validated['note'] ?? null,
            'amount' => $validated['amount'] ?? null,
            'currency' => $validated['currency'],
            'follow_up_at' => $validated['follow_up_at'] ?? null,
        ]);
        Audit::log('quote.details_updated', $quote, before: $before,
            after: $quote->only(['note', 'amount', 'currency', 'follow_up_at']),
            actor: $user);

        return back()->with('quote_status', 'Quote note saved.');
    }

    /** 62: simple task create — title + person, via TaskService. */
    public function quickTask(Request $request, TaskService $tasks): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isStaff($user)) {
            return back()->with('task_error', 'Only staff can create a task.');
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
        ]);

        $assignee = User::find($validated['assigned_to']);
        if (! $assignee || ($assignee->role === null && ! $assignee->is_admin)
            || $assignee->is_active === false) {
            return back()->withInput()
                ->with('task_error', 'Choose an active staff member.');
        }

        try {
            $tasks->assign($user, [
                'title' => $validated['title'],
                'assigned_to' => $assignee->id,
                'priority' => 'normal',
            ], [[
                'type' => 'brief',
                'title' => $validated['title'],
                'note' => $validated['title'],
                'is_required' => true,
            ]]);
        } catch (\DomainException $e) {
            return back()->withInput()->with('task_error', $e->getMessage());
        }

        return back()->with('task_status', 'Task created for '.$assignee->name.'.');
    }

    /** 94: submit task with optional photo proof (image, max 5 MB). */
    public function submitProof(Request $request, Task $task, TaskService $tasks): RedirectResponse
    {
        $user = $request->user();
        if ($task->assigned_to !== $user->id && ! $this->isManager($user)) {
            return back()->with('task_error', 'You can only submit your own tasks.');
        }
        if (! in_array($task->status, ['accepted', 'in_progress'], true)) {
            return back()->with('task_error', 'Start the task first, then submit proof.');
        }

        $validated = $request->validate([
            'proof_photo' => ['nullable', 'image', 'max:5120'],
            'proof_url' => ['nullable', 'url', 'max:1000'],
            'proof_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $proofUrl = $validated['proof_url'] ?? null;
        $proofType = $proofUrl ? 'link' : null;
        if ($request->hasFile('proof_photo')) {
            $path = $request->file('proof_photo')
                ->store('task-proofs/'.$task->id, 'public');
            $proofUrl = asset('storage/'.$path);
            $proofType = 'photo';
        }

        if (! $proofUrl && ! filled($validated['proof_note'] ?? null)) {
            return back()->withInput()
                ->with('task_error', 'Give a proof photo, link or note.');
        }

        try {
            $tasks->transition($user, $task, 'submitted', [
                'proof_url' => $proofUrl,
                'proof_note' => $validated['proof_note'] ?? null,
                'proof_type' => $proofType,
            ]);
        } catch (\DomainException $e) {
            return back()->withInput()->with('task_error', $e->getMessage());
        }

        return back()->with('task_status', 'Task submitted with proof.');
    }

    /** 67: edit own message only. OM cannot edit another person's. */
    public function updateMessage(Request $request, Message $message, ConversationService $conversations): RedirectResponse
    {
        $user = $request->user();
        if ($message->sender_id !== $user->id) {
            return back()->with('conversation_error', 'You can only edit your own messages.');
        }
        if (! $conversations->canAccess($user, $message->conversation)) {
            return back()->with('conversation_error', 'You do not have access to this conversation.');
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
        ]);

        $conversations->editMessage($user, $message, $validated['body']);

        return back()->with('conversation_status', 'Message updated.');
    }

    /** 67: soft-delete own message only. */
    public function deleteMessage(Request $request, Message $message, ConversationService $conversations): RedirectResponse
    {
        $user = $request->user();
        if ($message->sender_id !== $user->id) {
            return back()->with('conversation_error', 'You can only delete your own messages.');
        }
        if (! $conversations->canAccess($user, $message->conversation)) {
            return back()->with('conversation_error', 'You do not have access to this conversation.');
        }

        $conversations->deleteMessage($user, $message);

        return back()->with('conversation_status', 'Message deleted.');
    }

    /** 88: set own monthly closed-quote target. */
    public function saveTarget(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('sales_error', 'Only Sales can set a sales target.');
        }

        $validated = $request->validate([
            'target_quotes' => ['required', 'integer', 'min:0', 'max:10000'],
        ]);

        $month = now('Asia/Dhaka')->format('Y-m');
        $target = SalesTarget::updateOrCreate(
            ['user_id' => $user->id, 'month' => $month],
            ['target_quotes' => $validated['target_quotes']]);
        Audit::log('sales_target.saved', $target,
            after: ['month' => $month, 'target_quotes' => $target->target_quotes],
            actor: $user);

        return back()->with('sales_status', 'Target saved for this month.');
    }

    /** 87: OM creates a shipment row (no create form on the Sales page). */
    public function storeShipment(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isManager($user)) {
            return back()->with('sales_error', 'Only the Operation Manager can add shipments.');
        }

        $validated = $request->validate([
            'product' => ['required', 'string', 'max:180'],
            'country' => ['nullable', 'string', 'max:100'],
            'status' => ['required', 'in:'.implode(',', Shipment::STATUSES)],
            'eta' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $shipment = Shipment::create($validated + ['created_by' => $user->id]);
        Audit::log('shipment.created', $shipment,
            after: $shipment->only(['product', 'country', 'status', 'eta']),
            actor: $user);

        return back()->with('sales_status', 'Shipment added.');
    }

    /** 98: add own buyer greeting reminder. */
    public function storeGreeting(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isStaff($user)) {
            return back()->with('sales_error', 'Only staff can add reminders.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'remind_on' => ['required', 'date'],
            'type' => ['required', 'in:'.implode(',', GreetingReminder::TYPES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $reminder = GreetingReminder::create($validated + ['user_id' => $user->id]);
        Audit::log('greeting_reminder.created', $reminder,
            after: $reminder->only(['name', 'remind_on', 'type']), actor: $user);

        return back()->with('sales_status', 'Reminder saved.');
    }

    /** 98: delete own greeting reminder only. */
    public function deleteGreeting(Request $request, GreetingReminder $reminder): RedirectResponse
    {
        $user = $request->user();
        if ($reminder->user_id !== $user->id) {
            return back()->with('sales_error', 'You can only delete your own reminders.');
        }

        Audit::log('greeting_reminder.deleted', $reminder,
            before: $reminder->only(['name', 'remind_on', 'type']), actor: $user);
        $reminder->delete();

        return back()->with('sales_status', 'Reminder deleted.');
    }

    /** 99: add a price change note (text a person wrote, never auto). */
    public function storePriceNote(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('sales_error', 'Only Sales can add price notes.');
        }

        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'note' => ['required', 'string', 'max:1000'],
        ]);

        $note = PriceNote::create($validated + ['created_by' => $user->id]);
        Audit::log('price_note.created', $note,
            after: ['product_id' => $note->product_id, 'note' => $note->note],
            actor: $user);

        return back()->with('sales_status', 'Price note added.');
    }

    /** 100: set a real stock status (Sales/OM). Unknown stays honest. */
    public function updateStock(Request $request, Product $product): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('sales_error', 'Only Sales can update stock status.');
        }

        $validated = $request->validate([
            'stock_status' => ['required', 'in:'.implode(',', Product::STOCK_STATUSES)],
        ]);

        $before = ['stock_status' => $product->stock_status];
        $product->update(['stock_status' => $validated['stock_status']]);
        Audit::log('product.stock_status_updated', $product, before: $before,
            after: ['stock_status' => $product->stock_status], actor: $user);

        return back()->with('sales_status', 'Stock status saved: '.$product->name.'.');
    }
}
