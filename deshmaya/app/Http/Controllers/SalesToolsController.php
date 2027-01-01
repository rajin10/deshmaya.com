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
use App\Support\StaleStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sales dashboard tools (points 58/59/62/67/85/87/88/94/98/99/100).
 * Short actions, real data only, every change audit-logged.
 */
class SalesToolsController extends Controller
{
    /** V111: Bangla digit + hajar comma number input e cholbe
     *  ("১২,৫০০" / "12,500"); bhul comma group ("12,50,0")
     *  validation ei atke jabe. */
    protected function cleanNumber(Request $request, string $field): void
    {
        $value = $request->input($field);
        if (! is_string($value) || trim($value) === '') return;
        // V113: fullwidth/Arabic-Indic digit o cholbe
        // (WhatsApp/ContactGuard er moto folding).
        $value = ContactGuard::normalize(trim($value));
        // V112: BD lakh grouping o ("1,25,000" / "12,50,000"),
        // sudhu western hajar group cholto.
        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $value)
            || preg_match('/^\d{1,2}(,\d{2})*,\d{3}(\.\d+)?$/', $value)) {
            $value = str_replace(',', '', $value);
        }
        $request->merge([$field => $value]);
    }

    /** V111: sudhu invisible char (NBSP/ZWSP) lekha na. */
    protected function invisibleOnly(?string $value): bool
    {
        return \App\Support\TextGuard::invisibleOnly($value);
    }

    protected function isSalesOrManager($user): bool
    {
        return (bool) $user && ($user->is_admin
            || $this->hasRole($user, StaffRole::SalesManager,
                StaffRole::OperationManager));
    }

    protected function isManager($user): bool
    {
        return (bool) $user && ($user->is_admin
            || $this->hasRole($user, StaffRole::OperationManager));
    }

    /** V139: legacy invalid role string e enum cast 500 dito. */
    protected function rawRole($user): ?string
    {
        $raw = $user?->getAttributes()['role'] ?? null;

        return $raw instanceof StaffRole ? $raw->value
            : (is_string($raw) ? $raw : null);
    }

    protected function hasRole($user, StaffRole ...$roles): bool
    {
        return in_array($this->rawRole($user),
            array_map(fn (StaffRole $r) => $r->value, $roles), true);
    }

    protected function isStaff($user): bool
    {
        // V137: Viewer read-only — quick task/greeting POST
        // korte parto. Admin hole Viewer role eo cholbe.
        return (bool) $user && ($user->is_admin
            || $this->hasRole($user, ...array_filter(
                StaffRole::cases(),
                fn (StaffRole $r) => $r !== StaffRole::Viewer)));
    }

    /** V94: closed quote Sales bodlate parbe na, OM/admin parbe. */
    protected function closedQuoteLocked($user, QuoteRequest $quote): bool
    {
        return $quote->isClosed() // V126: legacy 'Closed'/' closed' o locked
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
        // V120: stamp e field hash o — same-second change o stale.
        return StaleStamp::isStale($validated['expected_updated_at'] ?? null,
            $quote, StaleStamp::QUOTE);
    }

    protected function staleQuoteResponse(QuoteRequest $quote): RedirectResponse
    {
        $message = 'This quote changed. Refresh the page, then save again.';

        return back()->withInput()->with('quote_form_id', $quote->id)
            ->with('quote_error', $message)
            ->with('sales_error', $message);
    }

    /**
     * V118: pathano details field gulo current row er sathe
     * hubohu mile kina (double submit). Faka string ar null
     * ek; amount number hishebe; na pathano field bad.
     * Ekta field o na pathale already-saved na.
     */
    protected function quoteDetailsAlreadySaved(array $validated, QuoteRequest $quote): bool
    {
        $compared = 0;
        foreach (['note', 'amount', 'follow_up_at'] as $field) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }
            $compared++;
            $next = $validated[$field];
            if ($field === 'amount') {
                $same = ($next === null || $next === '')
                    ? $quote->amount === null
                    : $quote->amount !== null
                        && number_format((float) $next, 2, '.', '')
                            === number_format((float) $quote->amount, 2, '.', '');
            } elseif ($field === 'follow_up_at') {
                $same = (string) ($next ?? '')
                    === (string) ($quote->follow_up_at?->toDateString() ?? '');
            } else {
                $same = (string) ($next ?? '') === (string) ($quote->note ?? '');
            }
            if (! $same) {
                return false;
            }
        }
        if (! empty($validated['currency'])) {
            $compared++;
            if ($validated['currency'] !== ($quote->currency ?: 'BDT')) {
                return false;
            }
        }

        return $compared > 0;
    }

    /** 58: assign a quote owner (Sales/OM). */
    public function assignQuote(Request $request, QuoteRequest $quote): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('quote_error', 'Only Sales can assign quotes.');
        }

        // V116: re-check owner/closed/stale on the locked
        // row; two Sales at once raced past unlocked checks.
        return DB::transaction(function () use ($request, $quote, $user) {
            $quote = QuoteRequest::query()->whereKey($quote->id)
                ->lockForUpdate()->firstOrFail();

            try {
                $validated = $request->validate([
                    'assigned_to' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->whereNull('deleted_at')], // V134: trashed id owner clear kore dito
                    'expected_updated_at' => ['nullable', 'string', 'max:60'],
                ]);
            } catch (ValidationException $e) {
                return back()->withErrors($e->errors())->withInput()
                    ->with('quote_form_id', $quote->id);
            }

            // V124: future quote direct POST e assign na;
            // lock check same-owner shortcut er age (false
            // success/oracle bondho, quoteDetails V123 er moto).
            if ($quote->created_at && $quote->created_at->gt(now())) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'This quote is not available yet.');
            }
            if ($this->otherOwnersQuote($user, $quote)) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'This quote has another owner. Ask OM to reassign.');
            }
            $isOwner = $quote->assigned_to !== null
                && (int) $quote->assigned_to === (int) $user->id;
            $sameOwnerSubmit = array_key_exists('assigned_to', $validated)
                && (int) ($validated['assigned_to'] ?? 0)
                    === (int) ($quote->assigned_to ?? 0);
            if ($this->closedQuoteLocked($user, $quote)
                && ! ($isOwner && $sameOwnerSubmit)) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Closed quote is locked; ask OM.');
            }

            // V118: double submit — owner already hubohu tai
            // ache, stale stamp/lock error na diye success
            // (audit row o na).
            if ($sameOwnerSubmit) {
                // V134: owner trashed holeo naam dekhabe,
                // "already clear" false success na.
                $sameOwner = $quote->assigned_to
                    ? User::withTrashed()->find($quote->assigned_to) : null;

                return back()->with('quote_status', $sameOwner
                    ? 'Owner already set: '.$sameOwner->name.'.'
                    : 'Owner already clear.');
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
            // V107: current owner inactive/onno-role hole takei
            // unchanged rekhe save kora jabe (select e selected
            // option dekhano hoy); notun kore emon owner deya
            // ekhono badha.
            if ($owner && (int) $owner->id !== (int) $quote->assigned_to
                && ($owner->is_active === false
                || (! $owner->is_admin
                && ! $this->hasRole($owner, StaffRole::SalesManager,
                    StaffRole::OperationManager)))) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Choose Sales or OM as owner.');
            }

            // V115: same owner re-save e false audit na.
            if ((int) ($quote->assigned_to ?? 0) === (int) ($owner?->id ?? 0)) {
                return back()->with('quote_status', $owner
                    ? 'Owner already set: '.$owner->name.'.' : 'Owner already clear.');
            }
            $before = ['assigned_to' => $quote->assigned_to];
            $quote->update(['assigned_to' => $owner?->id]);
            Audit::log('quote.assigned', $quote, before: $before,
                after: ['assigned_to' => $quote->assigned_to], actor: $user);

            return back()->with('quote_status', $owner
                ? 'Owner set: '.$owner->name.'.' : 'Owner cleared.');
        });
    }

    /** 59 + 85: quote note, amount (user-given only), follow-up date. */
    public function quoteDetails(Request $request, QuoteRequest $quote): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('quote_error', 'Only Sales can edit quotes.');
        }

        // V116: re-check owner/closed/stale on the locked
        // row; two Sales at once raced past unlocked checks.
        return DB::transaction(function () use ($request, $quote, $user) {
            $quote = QuoteRequest::query()->whereKey($quote->id)
                ->lockForUpdate()->firstOrFail();

            // V134: owner/future check validation er age —
            // currency rule e legacy currency guess kore
            // non-owner hidden currency jene jeto (oracle).
            if ($quote->created_at && $quote->created_at->gt(now())) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'This quote is not available yet.');
            }
            if ($this->otherOwnersQuote($user, $quote)) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'This quote has another owner. Ask OM to reassign.');
            }
            // V137: closed + owner chara quote eo validation
            // age — currency rule e stored currency guess kore
            // non-owner hidden currency jene jeto (oracle).
            // Owner/manager path ager motoi.
            if ($this->closedQuoteLocked($user, $quote)
                && $quote->assigned_to === null) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Closed quote is locked; ask OM.');
            }
            $this->cleanNumber($request, 'amount');
            // TrimStrings is skipped for this endpoint (see
            // bootstrap/app.php) so the invisible-note guard
            // below can see NBSP/ZWSP-only input; trim the
            // other fields the way the middleware used to.
            foreach (['currency', 'follow_up_at', 'expected_updated_at'] as $field) {
                if (is_string($request->input($field))) {
                    $request->merge([$field => trim($request->input($field))]);
                }
            }
            try {
                $validated = $request->validate([
                    'note' => ['nullable', 'string', 'max:2000'],
                    // V102: 0 / negative / 3-decimal amount save
                    // hoto. Empty pathale amount clear hobe.
                    'amount' => ['nullable', 'numeric', 'decimal:0,2',
                        'gt:0', 'max:9999999999.99'],
                    // V114: legacy currency (EUR) unchanged cholbe,
                    // amount chupchap BDT hoye jeto na.
                    'currency' => ['nullable', 'string', 'max:10',
                        \Illuminate\Validation\Rule::in(array_merge(
                            ['BDT', 'USD'], [$quote->currency]))],
                    'follow_up_at' => ['nullable', DateInput::dayOrSame($quote->follow_up_at?->toDateString())], // V134
                    'expected_updated_at' => ['nullable', 'string', 'max:60'],
                ]);
            } catch (ValidationException $e) {
                return back()->withErrors($e->errors())->withInput()
                    ->with('quote_form_id', $quote->id);
            }

            // V123/V134: future + other-owner check upore,
            // validation er agei (oracle bondho).
            $isQuoteOwner = $quote->assigned_to !== null
                && (int) $quote->assigned_to === (int) $user->id;
            if ($this->closedQuoteLocked($user, $quote) && ! $isQuoteOwner) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Closed quote is locked; ask OM.');
            }

            // V118: double submit — pathano field gulo already
            // hubohu save ache, stale/lock error na diye
            // success (audit row o na). Na pathano field
            // compare hobe na; currency alada hole already
            // saved na (amount chara currency save hoy na).
            // V123: owner closed quote eo double submit success.
            $alreadySaved = $this->quoteDetailsAlreadySaved($validated, $quote);
            if ($alreadySaved) {
                return back()->with('quote_status', 'Quote note already saved.');
            }

            if ($this->closedQuoteLocked($user, $quote)) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Closed quote is locked; ask OM.');
            }

            if ($this->staleQuote($validated, $quote)) {
                return $this->staleQuoteResponse($quote);
            }
            // V112: sudhu invisible char note save hole list e
            // faka "Note:" dekhato, asol note ache mone hoto.
            if (array_key_exists('note', $validated)
                && ($validated['note'] ?? '') !== ''
                && $this->invisibleOnly($validated['note'])) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Write the note or leave it empty.');
            }
            if (is_string($validated['note'] ?? null)) {
                $validated['note'] = preg_replace(
                    '/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '',
                    $validated['note']);
            }

            // V119: quote note sob Sales dekhe, kintu
            // ContactGuard chilo na (price note e chilo).
            // Note bodlalei check — legacy note unrelated
            // edit atke dibe na.
            if (array_key_exists('note', $validated)
                && ($validated['note'] ?? null) !== $quote->note
                && ContactGuard::contains($validated['note'] ?? null)) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Do not put a phone number or email in a quote note — every Sales can see it.');
            }

            // V107: BD rule er moto — notun past follow-up (typo)
            // sathe sathe overdue banato. Ager overdue date-i
            // unchanged pathale cholbe (note save atke jabe na).
            if (! empty($validated['follow_up_at'])
                && $validated['follow_up_at'] < now('Asia/Dhaka')->toDateString()
                && $validated['follow_up_at'] !== $quote->follow_up_at?->toDateString()) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Follow-up date must be today or later.');
            }
            // V111: 2036 typo follow-up due list theke hariye jeto.
            if (! empty($validated['follow_up_at'])
                && $validated['follow_up_at'] > now('Asia/Dhaka')->addYears(2)->toDateString()
                && $validated['follow_up_at'] !== $quote->follow_up_at?->toDateString()) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Follow-up date is too far. Check the year.');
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

            // V115: currency bodle amount faka hole currency
            // chupchap purono thakto, "saved" bolto — bolo.
            $currencyDropped = ! empty($validated['currency'])
                && $validated['currency'] !== ($quote->currency ?: 'BDT')
                && ! array_key_exists('currency', $changes);
            // V115: hubohu same save e false audit na.
            $effective = [];
            foreach ($changes as $field => $value) {
                $current = $field === 'follow_up_at'
                    ? $quote->follow_up_at?->toDateString()
                    : ($field === 'amount' && $quote->amount !== null
                        ? (string) (float) $quote->amount : $quote->{$field});
                $next = $field === 'amount' && $value !== null && $value !== ''
                    ? (string) (float) $value : $value;
                if ((string) ($current ?? '') !== (string) ($next ?? '')) {
                    $effective[$field] = $value;
                }
            }
            if ($effective === []) {
                return back()->with('quote_status', $currencyDropped
                    ? 'Currency not changed — add an amount first.'
                    : 'No change to save.');
            }
            $before = $quote->only(['note', 'amount', 'currency', 'follow_up_at']);
            $quote->update($effective);
            Audit::log('quote.details_updated', $quote, before: $before,
                after: $quote->only(['note', 'amount', 'currency', 'follow_up_at']),
                actor: $user);

            return back()->with('quote_status', 'Quote note saved.'
                .($currencyDropped ? ' Currency not changed — add an amount first.' : ''));
        });
    }

    /** 62: simple task create — title + person, via TaskService. */
    public function quickTask(Request $request, TaskService $tasks): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isStaff($user)) {
            return back()->with('task_error', 'Only staff can create a task.');
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255',
                \App\Support\TextGuard::letterOrDigit()],
            'assigned_to' => ['required', 'integer', 'exists:users,id'],
        ]);

        if ($this->invisibleOnly($validated['title'])) {
            return back()->withInput()->with('task_error', 'Write the task title.');
        }

        // V107: BD quick task e ContactGuard chilo, Sales e
        // chilo na — title e buyer phone/email likhle task
        // dekha sob staff er kache leak hoto (brief eo copy).
        if (ContactGuard::contains($validated['title'])) {
            return back()->withInput()
                ->with('task_error',
                    'Do not add phone or email in the task title.');
        }

        $assignee = User::find($validated['assigned_to']);
        if (! $assignee || (! $assignee->is_admin
                && ! $this->hasRole($assignee, ...StaffRole::cases()))
            || $assignee->is_active === false) {
            return back()->withInput()
                ->with('task_error', 'Choose an active staff member.');
        }

        // V123: duplicate check + assign lock chara chilo —
        // parallel double submit duitai check pass kore
        // duita task banato. Actor row lock kore serial koro
        // (onno create path er motoi).
        return DB::transaction(function () use ($user, $validated, $assignee, $tasks) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            // V97: double submit e ek-i task duibar banto. Open task
            // same title+person+creator thakle badha; done hole abar
            // same kaj deya jabe.
            // V120: NBSP/ZWSP variant duplicate guard faki dito.
            $titleKey = \App\Support\TextGuard::normKey($validated['title']);
            // V101: submitted/QA te thaka task duplicate guard e
            // porto na — ek-i kaj duibar banto.
            $duplicate = Task::where('assigned_to', $assignee->id)
                ->where('assigned_by', $user->id)
                // V133: legacy 'New'/'Submitted' casing duplicate guard faki dito.
                ->whereRaw('LOWER(TRIM(status)) IN ('.implode(',', array_fill(0,
                    count(Task::OPEN_STATUSES) + 2, '?')).')',
                    array_merge(Task::OPEN_STATUSES, ['submitted', 'qa_review']))
                ->get()
                ->contains(fn ($t) => \App\Support\TextGuard::normKey($t->title)
                    === $titleKey);
            if ($duplicate) {
                return back()->withInput()
                    ->with('task_error', 'This open task is already saved for this person.');
            }

            try {
                $created = $tasks->assign($user, [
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

            // V118: TaskService dedupe approved bad dey, tai done
            // kaj abar banano jay. Ei branch sudhu race guard:
            // ferot asa task approved hole "created" bola jabe na.
            if ($created->status === 'approved') {
                return back()->withInput()->with('task_error',
                    'This task was just approved, so no new task was created. '
                    .'Wait 2 minutes, then create it again.');
            }

            return back()->with('task_status', 'Task created for '.$assignee->name.'.');
        });
    }

    /** 94: submit task with optional photo proof (image, max 5 MB). */
    public function submitProof(Request $request, Task $task, TaskService $tasks): RedirectResponse
    {
        $user = $request->user();
        // V138: role sorano assignee proof submit korte parbe na.
        if (! $user->is_admin
            && ! $this->hasRole($user, ...StaffRole::cases())) {
            return back()->withInput()
                ->with('task_error', 'Your role was removed. Ask Operation Manager.');
        }
        // V109: withInput — _form shoho fire jay, proof text
        // sudhu ei task er row tei abar dekha jay.
        if ($task->assigned_to !== $user->id && ! $this->isManager($user)) {
            return back()->withInput()
                ->with('task_error', 'You can only submit your own tasks.');
        }
        // V131: legacy 'Accepted' task proof submit e atke jeto.
        if (! in_array(strtolower(trim((string) $task->status)),
            ['accepted', 'in_progress'], true)) {
            return back()->withInput()
                ->with('task_error', 'Start the task first, then submit proof.');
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

        // V109: price note er motoi — proof note review dekhe,
        // buyer phone/email ekhane save hole leak. Photo store
        // er agei badha, orphan file hobe na.
        if (ContactGuard::contains($validated['proof_note'] ?? null)) {
            return back()->withInput()->with('task_error',
                'Do not put a phone number or email in a proof note.');
        }
        // V122: link e user:pass thakle credential task
        // record e plain text e save hoye jeto.
        if (filled($validated['proof_url'] ?? null)
            && (parse_url($validated['proof_url'], PHP_URL_USER)
                || parse_url($validated['proof_url'], PHP_URL_PASS))) {
            return back()->withInput()->with('task_error',
                'Remove the username/password from the proof link.');
        }

        $proofUrl = $validated['proof_url'] ?? null;
        $linkUrl = $proofUrl;
        $proofType = $proofUrl ? 'link' : null;
        $proofPath = null;
        if ($request->hasFile('proof_photo')) {
            // V136: private local disk — public URL diye login
            // chara proof photo pawa jeto.
            $proofPath = $request->file('proof_photo')
                ->store('task-proofs/'.$task->id, 'local');
            // V134: store false hole bogus /storage proof URL
            // diye submit hoto, photo hariye.
            if (! is_string($proofPath) || $proofPath === '') {
                return back()->withInput()->with('task_error',
                    'Photo could not be saved. Try again.');
            }
            $proofUrl = route('tasks.proof-photo', $task);
            $proofType = 'photo';
        }

        // V112: sudhu invisible char proof note hishebe
        // submit hoye jeto — review te faka proof.
        $proofNote = $this->invisibleOnly($validated['proof_note'] ?? null)
            ? null : ($validated['proof_note'] ?? null);
        // V120: photo + link duitai dile link hariye jeto
        // (photo proof_url dokhol korto). Link note e rakho.
        if ($proofPath && $linkUrl) {
            $proofNote = trim(($proofNote ? $proofNote."\n" : '')
                .'Link: '.$linkUrl);
        }
        // V120: sudhu note hole proof_type 'note' (age null
        // giye service 'link' bosiye dito).
        $proofType ??= 'note';
        if (! $proofUrl && ! filled($proofNote)) {
            return back()->withInput()
                ->with('task_error', 'Give a proof photo, link or note.');
        }

        try {
            $tasks->transition($user, $task, 'submitted', [
                'proof_url' => $proofUrl,
                'proof_path' => $proofPath,
                'proof_note' => $proofNote,
                'proof_type' => $proofType,
            ]);
        } catch (\DomainException $e) {
            // V98: submit fail hole orphan proof file theke
            // jeto (V97 conversation e fix chilo).
            if ($proofPath) {
                Storage::disk('local')->delete($proofPath);
            }

            return back()->withInput()->with('task_error', $e->getMessage());
        }

        return back()->with('task_status', 'Task submitted with proof.');
    }

    /**
     * V136: private task proof — OM/admin, assignee ba
     * assigner chara keu pabe na. Legacy public file o ei
     * route diyei asbe.
     */
    public function proofPhoto(Request $request, Task $task): \Symfony\Component\HttpFoundation\Response
    {
        $user = $request->user();
        // V138: role sorano user private proof photo pabe na.
        if ((! $user->is_admin
                && ! $this->hasRole($user, ...StaffRole::cases()))
            || (! $this->isManager($user)
                && (int) $task->assigned_to !== $user->id
                && (int) $task->assigned_by !== $user->id)) {
            return response()->json(['ok' => false,
                'message' => 'You do not have access to this proof.'], 403);
        }
        $path = $task->proof_path
            ?: \App\Services\TaskService::legacyProofPath($task->proof_url);
        // V137: crafted path diye task-proofs er baire file
        // na; disk error eo 500 na, soja 404.
        // V138: path er task id ei task er-i hote hobe — onno
        // task er proof path bosiye file pora jeto.
        if (! $path
            || ! preg_match('#^task-proofs/'.(int) $task->id.'/[^/]+$#', $path)) {
            return response()->json(['ok' => false,
                'message' => 'File not found.'], 404);
        }
        try {
            foreach (['local', 'public'] as $name) {
                $disk = Storage::disk($name);
                if ($disk->exists($path)) {
                    $inlineMimes = ['image/jpeg', 'image/png', 'image/gif',
                        'image/webp', 'image/bmp'];
                    $disposition = in_array($disk->mimeType($path), $inlineMimes, true)
                        ? 'inline' : 'attachment';

                    return $disk->response($path, basename($path),
                        ['X-Content-Type-Options' => 'nosniff',
                            'Content-Security-Policy' => 'sandbox'],
                        $disposition);
                }
            }
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false,
                'message' => 'File not found.'], 404);
        }

        return response()->json(['ok' => false,
            'message' => 'File not found.'], 404);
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

        try {
            $validated = $request->validate([
                'body' => ['required', 'string', 'max:5000'],
            ]);
        } catch (ValidationException $e) {
            // TrimStrings strips NBSP/ZWSP, so an invisible-only
            // edit arrives empty and fails 'required' before the
            // guard below; inbox only shows conversation_error.
            return back()->withInput()->with('conversation_error',
                $e->validator->errors()->first() ?: 'Write the message.');
        }
        // V112: invisible char diye edit korle message faka
        // hoye jeto (delete na korei history muche jeto).
        if ($this->invisibleOnly($validated['body'])) {
            return back()->withInput()
                ->with('conversation_error', 'Write the message.');
        }

        try {
            $conversations->editMessage($user, $message, $validated['body']);
        } catch (\DomainException $e) {
            return back()->withInput()->with('conversation_error', $e->getMessage());
        }

        return back()->with('conversation_status', 'Message updated.');
    }

    /** 67: soft-delete own message only. */
    public function deleteMessage(Request $request, string $message, ConversationService $conversations): RedirectResponse
    {
        $user = $request->user();
        // V116: double delete gave a raw 404 (route-model
        // binding). Plain id + find: already gone is fine.
        $message = Message::query()->find($message);
        if (! $message) {
            return back()->with('conversation_status', 'Already deleted.');
        }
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

        $this->cleanNumber($request, 'target_quotes');
        $validated = $request->validate([
            'target_quotes' => ['required', 'integer', 'min:0', 'max:10000'],
            // V120: form er month (Dhaka). Na pathale ager moto.
            'month' => ['nullable', 'string', 'date_format:Y-m'],
        ]);

        $month = now('Asia/Dhaka')->format('Y-m');
        // V120: month bodle gele purono form er target notun
        // month e boshto. Input shoho fire pathao.
        if (! empty($validated['month']) && $validated['month'] !== $month) {
            return back()->withInput()
                ->with('sales_error', 'Month changed. Refresh the page.');
        }

        // V118: parallel first save e dujonei row na peye
        // insert korto — unique (user, month) e ekta 500
        // hoto. User row lock kore serial koro.
        return DB::transaction(function () use ($user, $validated, $month) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            // V114: same target abar save e false audit na.
            $existingTarget = SalesTarget::where('user_id', $user->id)
                ->where('month', $month)->first();
            $target = SalesTarget::updateOrCreate(
                ['user_id' => $user->id, 'month' => $month],
                ['target_quotes' => $validated['target_quotes']]);
            if (! $existingTarget
                || (int) $existingTarget->target_quotes !== (int) $target->target_quotes) {
                Audit::log('sales_target.saved', $target,
                    after: ['month' => $month, 'target_quotes' => $target->target_quotes],
                    actor: $user);
            }

            return back()->with('sales_status', 'Target saved for this month.');
        });
    }

    /** 87: OM creates a shipment row (no create form on the Sales page). */
    public function storeShipment(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isManager($user)) {
            return back()->with('sales_error', 'Only the Operation Manager can add shipments.');
        }

        $validated = $request->validate([
            'product' => ['required', 'string', 'max:180',
                \App\Support\TextGuard::letterOrDigit()],
            'country' => ['nullable', 'string', 'max:100',
                \App\Support\TextGuard::letterOrDigit()],
            'status' => ['required', 'in:'.implode(',', Shipment::STATUSES)],
            'eta' => ['nullable', DateInput::day()], // V134
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // V121: invisible-only optional field null hobe —
        // duplicate check/create er age, na hole faka
        // dekhano value row te theke jeto.
        foreach (['country', 'note'] as $field) {
            if ($this->invisibleOnly($validated[$field] ?? null)) {
                $validated[$field] = null;
            }
        }

        // V111: ETA year typo / past ETA planned shipment e
        // save hoto; invisible product row banto.
        if ($this->invisibleOnly($validated['product'])) {
            return back()->withInput()->with('sales_error', 'Write the product name.');
        }
        if (! empty($validated['eta'])
            && ($validated['eta'] > now('Asia/Dhaka')->addYears(2)->toDateString()
                // V117: shipped/in-transit overdue ETA sothik
                // record — past ETA sudhu planned/packing e badha.
                || ($validated['eta'] < now('Asia/Dhaka')->toDateString()
                    && in_array($validated['status'], ['planned', 'packing', 'held'], true)) // V133: held eo past ETA na
                // V112: delivered shipment er ETA bhabishyate
                // hote pare na (year typo list e bhul dekhaito).
                || ($validated['eta'] > now('Asia/Dhaka')->toDateString()
                    && $validated['status'] === 'delivered'))) {
            return back()->withInput()->with('sales_error', 'Check the ETA date.');
        }

        // V102: shipment field e buyer phone/email likhle
        // sob Sales/BD user dekhte peto.
        foreach (['product', 'country', 'note'] as $field) {
            if (ContactGuard::contains($validated[$field] ?? null)) {
                return back()->withInput()
                    ->with('sales_error',
                        'Do not add phone or email in shipment details.');
            }
        }

        // V119: duplicate check + create lock chara chilo —
        // parallel double submit e duita row banto.
        // V120: ExportOps create er shared first-user lock o
        // nao (age shared, tarpor actor — sob jaygay ek-i
        // order, deadlock cycle hobe na), na hole Sales
        // create ar Quality create/edit race korto.
        return DB::transaction(function () use ($request, $user, $validated) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        User::query()->whereKey($user->id)->lockForUpdate()->first();

        // V93/V114: double submit duplicate na; BD-field row
        // (product_name/destination/arrival) o dhora hobe,
        // note alada hole legit second shipment.
        $key = fn ($v) => \App\Support\TextGuard::normKey($v);
        // V129: future row duplicate atkato; legacy "Planned"
        // exact status match e porto na.
        $duplicate = Shipment::query()
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            // V133: status alada holeo ek-i consignment duplicate (ExportOps er moto).
            ->get()
            // V136: delivered consignment sesh — ek-i product/
            // country te notun shipment legit, duplicate na.
            ->contains(fn ($s) => ! ($validated['status'] !== 'delivered'
                    && strtolower(trim((string) $s->status)) === 'delivered')
                && $key($s->product ?: $s->product_name) === $key($validated['product'])
                && $key($s->country ?: $s->destination) === $key($validated['country'] ?? '')
                && (($s->eta ?? $s->arrival_date)?->format('Y-m-d')) === ($validated['eta'] ?? null)
                && $key($s->note) === $key($validated['note'] ?? null)
                // V131: departure/origin wala BD row alada
                // shipment — plain Sales create atkato.
                && ! $s->departure_date && ! filled($s->origin));
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This shipment is already saved.');
        }

        $shipment = Shipment::create($validated + ['created_by' => $user->id]);
        Audit::log('shipment.created', $shipment,
            after: $shipment->only(['product', 'country', 'status', 'eta']),
            actor: $user);
        // V119: create ei held hole hold audit chilo na —
        // release e packing hoye jeto (ExportOps V118 er moto).
        if ($shipment->status === 'held') {
            Audit::log('shipment.quality_hold', $shipment,
                before: ['status' => 'planned'],
                after: ['status' => 'held'], actor: $user);
        }

        return back()->with('sales_status', 'Shipment added.');
        });
    }

    /** V101: shipment status/ETA update (age upay chilo na,
     *  notun duplicate row banate hoto, purono stale thakto). */
    public function updateShipment(Request $request, Shipment $shipment): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isManager($user)) {
            return back()->with('sales_error', 'Only the Operation Manager can update shipments.');
        }
        // V119: row lock chara stale/transition check purono
        // snapshot e pass hoto (ExportOps V118 e lock chilo).
        // V121: create er shared first-user lock age nao
        // (ExportOps update er motoi), na hole edit er
        // duplicate check er sathe create race korto.
        return DB::transaction(function () use ($request, $shipment, $user) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        $shipment = Shipment::query()->whereKey($shipment->id)
            ->lockForUpdate()->firstOrFail();
        // V129: future shipment direct POST e edit hoto.
        if ($shipment->created_at && $shipment->created_at->gt(now())) {
            return back()->with('sales_error', 'Shipment not found. Refresh the page.');
        }
        $validated = $request->validate([
            // V114: legacy status unchanged cholbe.
            'status' => ['required', 'string', 'max:80',
                \Illuminate\Validation\Rule::in(array_merge(
                    Shipment::STATUSES, [$shipment->status,
                        ContactGuard::statusToken($shipment->status, Shipment::STATUSES)]))],
            // V137: legacy ETA (2040/1999) unchanged pathale
            // cholbe — status-only update date validation e
            // atke jeto (quote follow-up V134 er moto).
            'eta' => ['nullable',
                DateInput::dayOrSame($shipment->eta?->toDateString())],
            'expected_updated_at' => ['nullable', 'string', 'max:60'],
        ]);

        unset($validated['expected_updated_at']);
        // V119: legacy status token ele current status-i.
        if (ContactGuard::statusMatches(
            $validated['status'], $shipment->status, Shipment::STATUSES)) {
            $validated['status'] = $shipment->status;
        }
        // V125: double-click e dwitiyo submit false stale error
        // dito — same status+ETA hole already-saved success.
        $etaEarly = array_key_exists('eta', $validated)
            ? $validated['eta'] : $shipment->eta?->format('Y-m-d');
        if ($validated['status'] === $shipment->status
            && $etaEarly === $shipment->eta?->format('Y-m-d')) {
            return back()->with('sales_status', 'No change — shipment already like this.');
        }
        // V107: quote guard er motoi — stale page theke save
        // korle onner notun status/ETA chupchap muche jeto.
        if (StaleStamp::isStale($request->input('expected_updated_at'),
            $shipment, StaleStamp::SHIPMENT)) {
            return back()->withInput()
                ->with('sales_error',
                    'This shipment changed. Refresh the page, then save again.');
        }

        // V118: ExportOps er transition guard ekhaneo —
        // Sales Tools diye OM quality hold/delivered bypass
        // kore shipped/delivered ba pichone nite parto.
        // Same status rekhe ETA edit cholbe; held theke ber
        // hote ExportOps er Release hold path.
        // V127: legacy "Delivered"/"Held " casing lock bypass
        // korto — normalized status diye check.
        $currentStatus = mb_strtolower(trim((string) $shipment->status));
        // V128: legacy "Delivered"/"Held " token raw fire asto,
        // normalized er sathe mile na bole ETA-only edit o
        // status-change bole reject hoto. Same status hole
        // canonical kore nao (save eo thik hoye jabe).
        if (mb_strtolower(trim((string) $validated['status']))
            === $currentStatus) {
            $validated['status'] = $currentStatus;
        }
        if ($validated['status'] !== $currentStatus) {
            $order = ['planned' => 0, 'packing' => 1, 'shipped' => 2,
                'in_transit' => 3, 'delivered' => 4];
            // V119: legacy status (dispatched) Sales diye
            // held/planned/packing hoto, ExportOps e badha chilo.
            $legacyStatus = ! in_array($currentStatus,
                Shipment::STATUSES, true);
            $blocked = match (true) {
                $currentStatus === 'delivered' =>
                    'Delivered shipment status cannot change.',
                $currentStatus === 'held' =>
                    'Shipment is on quality hold. Use Release hold first.',
                $validated['status'] === 'held'
                    && (in_array($currentStatus, ['shipped', 'in_transit'], true)
                        || $legacyStatus) =>
                    'This shipment already left — quality hold is not possible now.',
                // V138: status faka legacy row ETA edit ei
                // planned/packing e jete parbe (dead-end chilo).
                $legacyStatus && $currentStatus !== ''
                    && in_array($validated['status'], ['planned', 'packing'], true) =>
                    'Shipment cannot move back to '
                        .str_replace('_', ' ', $validated['status']).'.',
                isset($order[$currentStatus], $order[$validated['status']])
                    && $order[$validated['status']] < $order[$currentStatus] =>
                    'Shipment cannot move back to '
                        .str_replace('_', ' ', $validated['status']).'.',
                default => null,
            };
            if ($blocked !== null) {
                return back()->withInput()->with('sales_error', $blocked);
            }
        }

        // V111: ETA bound update eo (store er motoi).
        // V112: delivered + future ETA na; age thekei delivered
        // row er unchanged ETA re-save e atke jabe na.
        // V115: legacy far ETA unchanged holeo status-only save cholbe.
        if (! empty($validated['eta'])
            && ((($validated['eta'] > now('Asia/Dhaka')->addYears(2)->toDateString())
                    && $validated['eta'] !== $shipment->eta?->format('Y-m-d'))
                || ($validated['eta'] < now('Asia/Dhaka')->toDateString()
                    && in_array($validated['status'], ['planned', 'packing', 'held'], true) // V133
                    && $validated['eta'] !== $shipment->eta?->format('Y-m-d'))
                || ($validated['eta'] > now('Asia/Dhaka')->toDateString()
                    && $validated['status'] === 'delivered'
                    // V130: legacy "Delivered" unchanged ETA o
                    // exception pabe (exact match e atke jeto).
                    && ! ($currentStatus === 'delivered'
                        && $validated['eta'] === $shipment->eta?->format('Y-m-d'))))) {
            return back()->withInput()->with('sales_error', 'Check the ETA date.');
        }

        // V115: update form e product/country/note field-i nai —
        // legacy row te phone thakle status kokhono bodlano
        // jeto na, error e muche felte bolto kintu field nai.
        // Guard store/create ei thaklo.

        // V102: update kore onno shipment er sathe ek-i
        // product+country+status+eta hoye jeto (store e
        // guard chilo, update e chilo na). Eta na pathale
        // ager etai thakbe, seta diyei check.
        $eta = array_key_exists('eta', $validated)
            ? $validated['eta'] : $shipment->eta?->format('Y-m-d');
        $key = fn ($v) => \App\Support\TextGuard::normKey($v);
        // V130: store er motoi — legacy "Delivered " row exact
        // match e porto na bole update diye duplicate banto,
        // future row ulta legit edit atke dito.
        $duplicate = Shipment::query()
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            // V133: status charai duplicate; ETA unchanged hole legacy
            // duplicate pair status-only edit atkabe na.
            ->where('id', '!=', $shipment->id)
            ->when($eta === $shipment->eta?->format('Y-m-d'),
                fn ($q) => $q->whereRaw('1 = 0'))
            ->get()
            ->contains(fn ($s) => $key($s->product ?: $s->product_name)
                    === $key($shipment->product ?: $shipment->product_name)
                && $key($s->country ?: $s->destination)
                    === $key($shipment->country ?: $shipment->destination)
                && (($s->eta ?? $s->arrival_date)?->format('Y-m-d')) === $eta
                // V115: store e note key te chilo, update e na —
                // note alada legit shipment er ETA edit atke jeto.
                && $key($s->note) === $key($shipment->note)
                // V131: arrival/departure/origin alada hole
                // legit alada shipment, update atkabe na.
                && ($s->arrival_date?->format('Y-m-d')
                    === $shipment->arrival_date?->format('Y-m-d'))
                && ($s->departure_date?->format('Y-m-d')
                    === $shipment->departure_date?->format('Y-m-d'))
                && $key($s->origin) === $key($shipment->origin));
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This shipment is already saved.');
        }

        // V115: same status+ETA re-save e false audit na.
        if ($validated['status'] === $shipment->status
            && $eta === $shipment->eta?->format('Y-m-d')) {
            return back()->with('sales_status', 'No change — shipment already like this.');
        }
        $before = $shipment->only(['status', 'eta']);
        $shipment->update($validated);
        Audit::log('shipment.updated', $shipment,
            before: $before,
            after: $shipment->only(['status', 'eta']),
            actor: $user);
        // V119: Sales diye held hole hold audit chilo na —
        // release e planned shipment packing hoye jeto.
        // V130: legacy "Held " row er ETA edit eo notun hold
        // audit porto (exact match) — normalized compare.
        if (mb_strtolower(trim((string) ($before['status'] ?? ''))) !== 'held'
            && $shipment->status === 'held') {
            Audit::log('shipment.quality_hold', $shipment,
                before: ['status' => $before['status'] ?? null],
                after: ['status' => 'held'], actor: $user);
        }

        return back()->with('sales_status', 'Shipment updated.');
        });
    }

    /** 98: add own buyer greeting reminder. */
    public function storeGreeting(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isStaff($user)) {
            return back()->with('sales_error', 'Only staff can add reminders.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:180',
                \App\Support\TextGuard::letterOrDigit()],
            // V97: past date (year typo) save hoye "Due soon" e
            // chirodin atke thakto.
            // V109: future typo (3026) o atke thakto — 2 bochor cap.
            'remind_on' => ['required', DateInput::day(),
                'after_or_equal:'.now('Asia/Dhaka')->toDateString(),
                'before_or_equal:'.now('Asia/Dhaka')->addYears(2)->toDateString()],
            'type' => ['required', 'in:'.implode(',', GreetingReminder::TYPES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        // V121: invisible-only note null — duplicate
        // check/create er age (shipment er motoi).
        if ($this->invisibleOnly($validated['note'] ?? null)) {
            $validated['note'] = null;
        }

        if ($this->invisibleOnly($validated['name'])) {
            return back()->withInput()->with('sales_error', 'Write the name.');
        }

        // V130: name audit log e jay (OM/admin dekhe) — buyer
        // phone/email name e likhle leak hoto, onno field er
        // motoi guard. Note private, tai note e guard na.
        if (ContactGuard::contains($validated['name'])) {
            return back()->withInput()->with('sales_error',
                'Do not put a phone number or email in the name.');
        }

        // V119: duplicate check + create lock chara — parallel
        // double submit e duita reminder banto.
        return DB::transaction(function () use ($user, $validated) {
        User::query()->whereKey($user->id)->lockForUpdate()->first();

        // V92: double submit / stale page e ek-i reminder duibar
        // save hoto. Same manush + name + date + type hole badha.
        $nameKey = \App\Support\TextGuard::normKey($validated['name']);
        // V114: note alada hole notun reminder (note hariye jeto).
        $duplicate = GreetingReminder::where('user_id', $user->id)
            // V133: legacy 'Birthday' casing duplicate guard faki dito.
            ->whereRaw('LOWER(TRIM(type)) = ?', [$validated['type']])
            ->whereDate('remind_on', $validated['remind_on'])
            ->get()
            ->contains(fn ($r) => \App\Support\TextGuard::normKey($r->name) === $nameKey
                && \App\Support\TextGuard::normKey($r->note) === \App\Support\TextGuard::normKey($validated['note'] ?? null));
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This reminder is already saved.');
        }

        $reminder = GreetingReminder::create($validated + ['user_id' => $user->id]);
        Audit::log('greeting_reminder.created', $reminder,
            after: $reminder->only(['name', 'remind_on', 'type']), actor: $user);

        return back()->with('sales_status', 'Reminder saved.');
        });
    }

    /** 98: delete own greeting reminder only. */
    public function deleteGreeting(Request $request, string $reminder): RedirectResponse
    {
        $user = $request->user();

        // V121: lock chara parallel double delete e duita
        // audit hoto. Locked row te permission abar check,
        // delete age, audit sudhu sotti delete holei.
        return DB::transaction(function () use ($user, $reminder) {
            // V116: double delete -> "Already deleted.", not 404.
            $reminder = GreetingReminder::query()->whereKey($reminder)
                ->lockForUpdate()->first();
            if (! $reminder) {
                return back()->with('sales_status', 'Already deleted.');
            }
            if ((int) $reminder->user_id !== (int) $user->id) {
                return back()->with('sales_error', 'You can only delete your own reminders.');
            }

            $before = $reminder->only(['name', 'remind_on', 'type']);
            if (! $reminder->delete()) {
                return back()->with('sales_status', 'Already deleted.');
            }
            Audit::log('greeting_reminder.deleted', $reminder,
                before: $before, actor: $user);

            return back()->with('sales_status', 'Reminder deleted.');
        });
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

        if ($this->invisibleOnly($validated['note'])) {
            return back()->withInput()->with('sales_error', 'Write the price note.');
        }

        // V108: price note sob Sales dekhe — buyer phone/email
        // ekhane save hole leak. Shipment/quick-task er moto guard.
        if (ContactGuard::contains($validated['note'])) {
            return back()->withInput()->with('sales_error',
                'Do not put a phone number or email in a price note.');
        }

        // V119: duplicate check + create lock chara chilo;
        // product row lock kore active abar check.
        return DB::transaction(function () use ($user, $validated) {
        $product = Product::query()->whereKey($validated['product_id'])
            ->lockForUpdate()->first();
        if (! $product || ! $product->is_active) {
            return back()->withInput()
                ->with('sales_error', 'This product is inactive. Ask OM to activate it first.');
        }

        // V93: double submit e ek-i price note duibar save hoto.
        // V97: guard chirodiner chilo — season e same note abar
        // deya jeto na; onno Sales dile duplicate hoto. Ekhon
        // sesh 24 ghonta, jekono Sales.
        // V120: NBSP/ZWSP variant duplicate guard faki dito.
        $noteKey = \App\Support\TextGuard::normKey($validated['note']);
        $duplicate = PriceNote::where('product_id', $validated['product_id'])
            ->where('created_at', '>=', now()->subDay())
            // V123: future note asol note abar deya atke dito.
            ->where('created_at', '<=', now())
            ->get()
            ->contains(fn ($n) => \App\Support\TextGuard::normKey($n->note)
                === $noteKey);
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This price note is already saved.');
        }

        $note = PriceNote::create($validated + ['created_by' => $user->id]);
        Audit::log('price_note.created', $note,
            after: ['product_id' => $note->product_id, 'note' => $note->note],
            actor: $user);

        return back()->with('sales_status', 'Price note added.');
        });
    }

    /**
     * V106: bhul price note muchar upay chilo na — "latest" hoye
     * sob Sales ke bhul dam dekhaito. Nijer note nije, OM/admin
     * jekono note muchte parbe (audit shoho).
     */
    public function deletePriceNote(Request $request, string $note): RedirectResponse
    {
        $user = $request->user();

        // V121: greeting delete er motoi — locked row,
        // permission re-check, delete age, audit pore.
        return DB::transaction(function () use ($user, $note) {
            // V116: double delete -> "Already deleted.", not 404.
            $note = PriceNote::query()->whereKey($note)
                ->lockForUpdate()->first();
            if (! $note) {
                return back()->with('sales_status', 'Already deleted.');
            }
            if (! $this->isSalesOrManager($user)
                || ((int) $note->created_by !== (int) $user->id
                    && ! $this->isManager($user))) {
                return back()->with('sales_error',
                    'You can only delete your own price notes.');
            }

            $before = ['product_id' => $note->product_id, 'note' => $note->note];
            if (! $note->delete()) {
                return back()->with('sales_status', 'Already deleted.');
            }
            Audit::log('price_note.deleted', $note,
                before: $before, actor: $user);

            return back()->with('sales_status', 'Price note deleted.');
        });
    }

    /** 100: set a real stock status (Sales/OM). Unknown stays honest. */
    public function updateStock(Request $request, Product $product): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('sales_error', 'Only Sales can update stock status.');
        }
        // V119: lock chara inactive/stale check race korto —
        // deactivation er poreo stock boshto.
        return DB::transaction(function () use ($request, $product, $user) {
        $product = Product::query()->whereKey($product->id)
            ->lockForUpdate()->firstOrFail();
        // V111: inactive product e stock set hole reactivation
        // e purono stock live hoye jeto (price note e guard chilo).
        if (! $product->is_active) {
            return back()->with('sales_error', 'This product is inactive. Ask OM to activate it first.');
        }

        $validated = $request->validate([
            // V114: legacy stock value unchanged save cholbe,
            // notun unknown value na. V120: page legacy value
            // token pathay, raw na.
            'stock_status' => ['required', 'string', 'max:40',
                \Illuminate\Validation\Rule::in(array_merge(
                    Product::STOCK_STATUSES, [$product->stock_status,
                        ContactGuard::statusToken($product->stock_status,
                            Product::STOCK_STATUSES)]))],
            'expected_updated_at' => ['nullable', 'string', 'max:60'],
        ]);
        // V120: legacy token ele current stock-i.
        if (ContactGuard::statusMatches($validated['stock_status'],
            $product->stock_status, Product::STOCK_STATUSES)) {
            $validated['stock_status'] = $product->stock_status;
        }

        // V125: double-click e same stock false stale error.
        if ($validated['stock_status'] === $product->stock_status) {
            $stockName = ContactGuard::mask($product->name);

            return back()->with('sales_status', 'Stock status saved: '
                .($stockName === 'Hidden' ? 'Hidden #'.$product->id : $stockName).'.');
        }
        // V107: quote guard er motoi stale-form check —
        // purono page er stock onner notun stock muche dito.
        if (StaleStamp::isStale($validated['expected_updated_at'] ?? null,
            $product, StaleStamp::STOCK)) {
            return back()->withInput()
                ->with('sales_error',
                    'This product changed. Refresh the page, then save again.');
        }

        $before = ['stock_status' => $product->stock_status];
        // V114: same stock abar save e false audit na.
        if ($before['stock_status'] !== $validated['stock_status']) {
            $product->update(['stock_status' => $validated['stock_status']]);
            Audit::log('product.stock_status_updated', $product, before: $before,
                after: ['stock_status' => $product->stock_status], actor: $user);
        }

        // V123: page e name masked, kintu flash e raw name
        // jeto (legacy name e phone thakle leak).
        $stockName = ContactGuard::mask($product->name);

        return back()->with('sales_status', 'Stock status saved: '
            .($stockName === 'Hidden' ? 'Hidden #'.$product->id : $stockName).'.');
        });
    }
}
