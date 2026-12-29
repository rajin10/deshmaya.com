<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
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
use App\Support\ContactGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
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

    /** V94: closed quote Sales bodlate parbe na, OM/admin parbe. */
    protected function closedQuoteLocked($user, QuoteRequest $quote): bool
    {
        return $quote->status === QuoteRequest::STATUS_CLOSED
            && ! $this->isManager($user);
    }

    /**
     * V100: owned quote sudhu owner/OM bodlate parbe. Age jekono
     * Sales onner quoted quote nijer name e niye close kore
     * target barate parto. Owner na thakle claim khola.
     */
    protected function otherOwnersQuote($user, QuoteRequest $quote): bool
    {
        return $quote->assigned_to !== null
            && (int) $quote->assigned_to !== (int) $user->id
            && ! $this->isManager($user);
    }

    /**
     * V102: stale page theke save korle onner notun change
     * chupchap muche jeto (BD V99 guard er moto). Field na
     * pathale purono form/test ager motoi cholbe; blade
     * sobsomoy pathay.
     */
    protected function staleQuote(array $validated, QuoteRequest $quote): bool
    {
        return ! empty($validated['expected_updated_at'])
            && $validated['expected_updated_at']
                !== $quote->updated_at?->toDateTimeString();
    }

    protected function staleQuoteResponse(QuoteRequest $quote): RedirectResponse
    {
        $message = 'This quote changed. Refresh the page, then save again.';

        return back()->withInput()->with('quote_form_id', $quote->id)
            ->with('quote_error', $message)
            ->with('sales_error', $message);
    }

    /** 58: assign a quote owner (Sales/OM). */
    public function assignQuote(Request $request, QuoteRequest $quote): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('quote_error', 'Only Sales can assign quotes.');
        }
        if ($this->closedQuoteLocked($user, $quote)) {
            return back()->withInput()->with('quote_form_id', $quote->id)
                ->with('quote_error', 'Closed quote is locked; ask OM.');
        }
        if ($this->otherOwnersQuote($user, $quote)) {
            return back()->withInput()->with('quote_form_id', $quote->id)
                ->with('quote_error', 'This quote has another owner. Ask OM to reassign.');
        }

        try {
            $validated = $request->validate([
                'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
                'expected_updated_at' => ['nullable', 'string', 'max:30'],
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()
                ->with('quote_form_id', $quote->id);
        }
        if ($this->staleQuote($validated, $quote)) {
            return $this->staleQuoteResponse($quote);
        }

        // V96: assigned_to field na pathale owner clear hoye jeto
        // (absent mane clear na; empty string pathale clear hobe).
        if (! array_key_exists('assigned_to', $validated)) {
            return back()->withInput()->with('quote_form_id', $quote->id)
                ->with('quote_error', 'Owner not changed. Choose an owner first.');
        }

        $owner = ! empty($validated['assigned_to'])
            ? User::find($validated['assigned_to']) : null;
        // V97: BD/Content ke owner dile tara Sales page khulte
        // pare na — quote atke jeto. BD assign e ei rule chilo,
        // Sales e chilo na. Owner sudhu Sales/OM/admin.
        if ($owner && ($owner->is_active === false
            || (! $owner->is_admin
            && $owner->role !== StaffRole::SalesManager
            && $owner->role !== StaffRole::OperationManager))) {
            return back()->withInput()->with('quote_form_id', $quote->id)
                ->with('quote_error', 'Choose Sales or OM as owner.');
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
        if ($this->closedQuoteLocked($user, $quote)) {
            return back()->withInput()->with('quote_form_id', $quote->id)
                ->with('quote_error', 'Closed quote is locked; ask OM.');
        }
        if ($this->otherOwnersQuote($user, $quote)) {
            return back()->withInput()->with('quote_form_id', $quote->id)
                ->with('quote_error', 'This quote has another owner. Ask OM to reassign.');
        }

        try {
            $validated = $request->validate([
                'note' => ['nullable', 'string', 'max:2000'],
                // V102: 0 / negative / 3-decimal amount save
                // hoto. Empty pathale amount clear hobe.
                'amount' => ['nullable', 'numeric', 'decimal:0,2',
                    'gt:0', 'max:9999999999.99'],
                'currency' => ['nullable', 'in:BDT,USD'],
                'follow_up_at' => ['nullable', DateInput::day()],
                'expected_updated_at' => ['nullable', 'string', 'max:30'],
            ]);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput()
                ->with('quote_form_id', $quote->id);
        }
        if ($this->staleQuote($validated, $quote)) {
            return $this->staleQuoteResponse($quote);
        }

        // V96: field na pathale ager value thakbe (stale/partial form
        // e note/amount/follow-up null hoye jeto); empty pathale
        // clear hobe, currency empty hole ager tai thakbe.
        $changes = [];
        foreach (['note', 'amount', 'follow_up_at'] as $field) {
            if (array_key_exists($field, $validated)) {
                $changes[$field] = $validated[$field];
            }
        }
        // V97: amount chara sudhu currency pathale BDT 12,500
        // USD 12,500 hoye jeto. Currency amount er sathei bodlabe.
        // V98: amount='' (clear) pathaleo currency bodle jeto —
        // pore amount-only save e purono number notun currency
        // te boshto. Real amount thaklei currency bodlabe.
        if (! empty($validated['currency'])
            && ($validated['amount'] ?? null) !== null
            && $validated['amount'] !== '') {
            $changes['currency'] = $validated['currency'];
        }

        $before = $quote->only(['note', 'amount', 'currency', 'follow_up_at']);
        $quote->update($changes);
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

        // V97: double submit e ek-i task duibar banto. Open task
        // same title+person+creator thakle badha; done hole abar
        // same kaj deya jabe.
        $titleKey = mb_strtolower(preg_replace('/\s+/', ' ', trim($validated['title'])));
        // V101: submitted/QA te thaka task duplicate guard e
        // porto na — ek-i kaj duibar banto.
        $duplicate = Task::where('assigned_to', $assignee->id)
            ->where('assigned_by', $user->id)
            ->whereIn('status', array_merge(Task::OPEN_STATUSES,
                ['submitted', 'qa_review']))
            ->get()
            ->contains(fn ($t) => mb_strtolower(
                preg_replace('/\s+/', ' ', trim($t->title))) === $titleKey);
        if ($duplicate) {
            return back()->withInput()
                ->with('task_error', 'This open task is already saved for this person.');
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

        // V98: 'image' rule SVG o nito — script shoho SVG public
        // disk e giye OM proof link khulle site origin e cholto.
        // Picker er motoi raster list, SVG na.
        $validated = $request->validate([
            'proof_photo' => ['nullable', 'image',
                'mimes:jpg,jpeg,png,gif,webp,bmp', 'max:5120'],
            'proof_url' => ['nullable', 'url', 'regex:/\Ahttps?:\/\//i', 'max:1000'],
            'proof_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $proofUrl = $validated['proof_url'] ?? null;
        $proofType = $proofUrl ? 'link' : null;
        $proofPath = null;
        if ($request->hasFile('proof_photo')) {
            $proofPath = $request->file('proof_photo')
                ->store('task-proofs/'.$task->id, 'public');
            $proofUrl = asset('storage/'.$proofPath);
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
            // V98: submit fail hole public disk e orphan proof
            // file theke jeto (V97 conversation e fix chilo).
            if ($proofPath) {
                Storage::disk('public')->delete($proofPath);
            }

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

        try {
            $conversations->editMessage($user, $message, $validated['body']);
        } catch (\DomainException $e) {
            return back()->with('conversation_error', $e->getMessage());
        }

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

        try {
            $conversations->deleteMessage($user, $message);
        } catch (\DomainException $e) {
            return back()->with('conversation_error', $e->getMessage());
        }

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
            'eta' => ['nullable', DateInput::day()],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // V102: shipment field e buyer phone/email likhle
        // sob Sales/BD user dekhte peto.
        foreach (['product', 'country', 'note'] as $field) {
            if (ContactGuard::contains($validated[$field] ?? null)) {
                return back()->withInput()
                    ->with('sales_error',
                        'Do not add phone or email in shipment details.');
            }
        }

        // V93: double submit e ek-i shipment duibar save hoto.
        $key = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));
        $duplicate = Shipment::where('status', $validated['status'])
            ->when($validated['eta'] ?? null,
                fn ($q, $eta) => $q->whereDate('eta', $eta),
                fn ($q) => $q->whereNull('eta'))
            ->get()
            ->contains(fn ($s) => $key($s->product) === $key($validated['product'])
                && $key($s->country) === $key($validated['country'] ?? ''));
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This shipment is already saved.');
        }

        $shipment = Shipment::create($validated + ['created_by' => $user->id]);
        Audit::log('shipment.created', $shipment,
            after: $shipment->only(['product', 'country', 'status', 'eta']),
            actor: $user);

        return back()->with('sales_status', 'Shipment added.');
    }

    /** V101: shipment status/ETA update (age upay chilo na,
     *  notun duplicate row banate hoto, purono stale thakto). */
    public function updateShipment(Request $request, Shipment $shipment): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isManager($user)) {
            return back()->with('sales_error', 'Only the Operation Manager can update shipments.');
        }
        $validated = $request->validate([
            'status' => ['required', 'in:'.implode(',', Shipment::STATUSES)],
            'eta' => ['nullable', DateInput::day()],
        ]);

        // V102: product/country/note e phone/email thakle
        // update hobe na (store er motoi guard).
        foreach (['product', 'country', 'note'] as $field) {
            if (ContactGuard::contains($shipment->{$field})) {
                return back()->withInput()
                    ->with('sales_error',
                        'Do not add phone or email in shipment details.');
            }
        }

        // V102: update kore onno shipment er sathe ek-i
        // product+country+status+eta hoye jeto (store e
        // guard chilo, update e chilo na). Eta na pathale
        // ager etai thakbe, seta diyei check.
        $eta = array_key_exists('eta', $validated)
            ? $validated['eta'] : $shipment->eta?->format('Y-m-d');
        $key = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));
        $duplicate = Shipment::where('status', $validated['status'])
            ->where('id', '!=', $shipment->id)
            ->when($eta,
                fn ($q, $value) => $q->whereDate('eta', $value),
                fn ($q) => $q->whereNull('eta'))
            ->get()
            ->contains(fn ($s) => $key($s->product) === $key($shipment->product)
                && $key($s->country) === $key($shipment->country));
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This shipment is already saved.');
        }

        $before = $shipment->only(['status', 'eta']);
        $shipment->update($validated);
        Audit::log('shipment.updated', $shipment,
            before: $before,
            after: $shipment->only(['status', 'eta']),
            actor: $user);

        return back()->with('sales_status', 'Shipment updated.');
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
            // V97: past date (year typo) save hoye "Due soon" e
            // chirodin atke thakto.
            'remind_on' => ['required', DateInput::day(),
                'after_or_equal:'.now('Asia/Dhaka')->toDateString()],
            'type' => ['required', 'in:'.implode(',', GreetingReminder::TYPES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // V92: double submit / stale page e ek-i reminder duibar
        // save hoto. Same manush + name + date + type hole badha.
        $nameKey = mb_strtolower(preg_replace('/\s+/', ' ', trim($validated['name'])));
        $duplicate = GreetingReminder::where('user_id', $user->id)
            ->where('type', $validated['type'])
            ->whereDate('remind_on', $validated['remind_on'])
            ->get()
            ->contains(fn ($r) => mb_strtolower(
                preg_replace('/\s+/', ' ', trim($r->name))) === $nameKey);
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This reminder is already saved.');
        }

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
            // V102: inactive / soft-deleted product eo note
            // save hoto (StoreQuoteRequest er scoped rule).
            'product_id' => ['required', 'integer',
                Rule::exists('products', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true)],
            'note' => ['required', 'string', 'max:1000'],
        ]);

        // V93: double submit e ek-i price note duibar save hoto.
        // V97: guard chirodiner chilo — season e same note abar
        // deya jeto na; onno Sales dile duplicate hoto. Ekhon
        // sesh 24 ghonta, jekono Sales.
        $noteKey = mb_strtolower(preg_replace('/\s+/', ' ', trim($validated['note'])));
        $duplicate = PriceNote::where('product_id', $validated['product_id'])
            ->where('created_at', '>=', now()->subDay())
            ->get()
            ->contains(fn ($n) => mb_strtolower(
                preg_replace('/\s+/', ' ', trim($n->note))) === $noteKey);
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This price note is already saved.');
        }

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
