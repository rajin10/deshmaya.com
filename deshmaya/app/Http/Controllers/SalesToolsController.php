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
        // V147: whitespace-only amount clear na hoye
        // validation error dito (TrimStrings exempt endpoint).
        // V192: NBSP/ZWSP-only amount o clear — age numeric
        // validation/decimal cast e atke jeto.
        if (is_string($value) && $value !== ''
            && (trim($value) === ''
                || \App\Support\TextGuard::invisibleOnly($value))) {
            $request->merge([$field => null]);

            return;
        }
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

    /** V189: NBSP/ZWSP edge shoho currency canonical. */
    protected static function canonicalCurrency(?string $value): string
    {
        $trimmed = preg_replace(
            '/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u',
            '', (string) $value) ?? '';

        return mb_strtoupper($trimmed);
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
        // V188: legacy casing/space known role-i (User e ek jayga).
        return \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);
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
     * V140: owner trashed/inactive/role-bodle gele (invalid
     * legacy role shoho) se ar Sales/OM/admin na — contact
     * handler V138 er motoi tokhon quote claimable.
     */
    protected function quoteOwnerAlive(QuoteRequest $quote): bool
    {
        if ($quote->assigned_to === null) {
            return false;
        }
        $owner = User::withTrashed()->find($quote->assigned_to);

        return (bool) $owner && ! $owner->trashed()
            && $owner->is_active !== false
            && $this->isSalesOrManager($owner);
    }

    /** V140: dead-owner quote Sales claim nile audit shoho. */
    protected function claimDeadOwnerQuote($user, QuoteRequest $quote): void
    {
        $before = ['assigned_to' => $quote->assigned_to];
        $quote->update(['assigned_to' => $user->id]);
        Audit::log('quote.details_updated', $quote, before: $before,
            after: ['assigned_to' => $quote->assigned_to], actor: $user);
    }

    /**
     * V100: owned quote sudhu owner/OM bodlate parbe. Age jekono
     * Sales onner quoted quote nijer name e niye close kore
     * target barate parto. Owner na thakle claim khola.
     * V140: dead owner holeo claim khola.
     */
    protected function otherOwnersQuote($user, QuoteRequest $quote): bool
    {
        return $quote->assigned_to !== null
            && (int) $quote->assigned_to !== (int) $user->id
            && ! $this->isManager($user)
            && $this->quoteOwnerAlive($quote);
    }

    /**
     * V140: phone/email field e bhag kore dile prottek field
     * alada pass korto, kintu page e eksathe dekhaito
     * (ExportOps V139 er motoi). Jora o check. Ekta field
     * nijei contact-like hole display masked thake, tai
     * legacy masked-keep edit atke jabe na.
     */
    protected function splitContact(array $texts): bool
    {
        // V148: ek-i hisab ContactGuard e (V147 splitContains,
        // V148 triple shoho) — ekhane copy rekhe drift na.
        return ContactGuard::splitContains($texts);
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
            // V154: stored legacy currency 'EU ' padded
            // hole hubohu form value o alada mone hoto —
            // trim+uppercase kore milao.
            $storedCurrency = self::canonicalCurrency(
                (string) ($quote->currency ?: 'BDT')) ?: 'BDT';
            if (self::canonicalCurrency(
                    (string) $validated['currency'])
                !== $storedCurrency) {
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

            // V124: future quote direct POST e assign na;
            // lock check same-owner shortcut er age (false
            // success/oracle bondho, quoteDetails V123 er moto).
            // V144: future/other-owner/closed check validation
            // er ageo — assigned_to exists rule diye non-owner
            // user id ache kina guess korte parto (oracle).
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
            // V144: closed owner er same-owner double submit
            // validation er agei bojha lagbe — raw value diye.
            $rawAssignedTo = $request->input('assigned_to');
            // V147: '5abc'/'5.9'/true cast e same-owner hoye
            // validation er agei claim hoto — strict number.
            // V156: '+5' validator e same integer, raw check
            // e chilo na — closed quote e lock error asto.
            $rawSameOwnerSubmit = array_key_exists('assigned_to',
                    $request->all())
                && (is_int($rawAssignedTo)
                    || (is_string($rawAssignedTo)
                        && preg_match('/^\+?\d+$/', $rawAssignedTo) === 1))
                && (int) $rawAssignedTo
                    === (int) ($quote->assigned_to ?? 0);
            if ($this->closedQuoteLocked($user, $quote)
                && ! ($isOwner && $rawSameOwnerSubmit)) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error', 'Closed quote is locked; ask OM.');
            }
            // V146: closed quote owner OM bodlale target
            // credit onno joner kache chole jeto, je close
            // kore ni. Owner bodlate hole reopen age.
            if ($quote->isClosed() && ! $rawSameOwnerSubmit) {
                return back()->withInput()->with('quote_form_id', $quote->id)
                    ->with('quote_error',
                        'Closed quote owner cannot change. Reopen it first, then assign.');
            }
            // V152: OM/admin trashed owner unchanged rekhe
            // Set owner dile exists validation e atke jeto,
            // "already set" success asto na (Sales claim
            // branch sudhu Sales er). Manager hole no-change.
            // V155: closed quote eo same — unchanged trashed
            // owner e validation error na, already-set.
            // Sales er closed-lock/claim branch ager motoi.
            if ($rawSameOwnerSubmit && $quote->assigned_to !== null
                && ! $this->quoteOwnerAlive($quote)
                && ! $this->hasRole($user, StaffRole::SalesManager)) {
                return back()->with('quote_status',
                    'Owner already set — nothing changed.');
            }
            // V146: trashed owner selected rekhe Set owner
            // dile exists validation agei fail korto, V140
            // claim hoto na. Raw same-owner + dead owner +
            // Sales hole ekhanei claim.
            if ($rawSameOwnerSubmit && $quote->assigned_to !== null
                && ! $quote->isClosed()
                && ! $this->quoteOwnerAlive($quote)
                && $this->hasRole($user, StaffRole::SalesManager)) {
                $before = ['assigned_to' => $quote->assigned_to];
                $quote->update(['assigned_to' => $user->id]);
                Audit::log('quote.assigned', $quote, before: $before,
                    after: ['assigned_to' => $quote->assigned_to],
                    actor: $user);

                return back()->with('quote_status',
                    'Owner set: '.ContactGuard::mask($user->name).'.');
            }

            try {
                $validated = $request->validate([
                    'assigned_to' => ['nullable', 'integer', \App\Support\TextGuard::integerValue(), 'bail', \Illuminate\Validation\Rule::exists('users', 'id')->whereNull('deleted_at')], // V134: trashed id owner clear kore dito; V154: nested array id te exists 500 dito
                    'expected_updated_at' => ['nullable', 'string', 'max:60'],
                ]);
            } catch (ValidationException $e) {
                // JSON request e redirect na — 422 errors-i
                // ferot jabe (bool/float id type guard).
                if ($request->expectsJson()) {
                    throw $e;
                }

                return back()->withErrors($e->errors())->withInput()
                    ->with('quote_form_id', $quote->id);
            }

            $sameOwnerSubmit = array_key_exists('assigned_to', $validated)
                && (int) ($validated['assigned_to'] ?? 0)
                    === (int) ($quote->assigned_to ?? 0);

            // V118: double submit — owner already hubohu tai
            // ache, stale stamp/lock error na diye success
            // (audit row o na).
            if ($sameOwnerSubmit) {
                // V140: dead owner-i selected rekhe Set owner
                // dile Sales nijei claim nibe — dead naam e
                // "already set" false success na. OM chaile
                // dead owner rekhe dite parbe (V107).
                if ($quote->assigned_to !== null
                    && ! $this->quoteOwnerAlive($quote)
                    && $this->hasRole($user, StaffRole::SalesManager)) {
                    $before = ['assigned_to' => $quote->assigned_to];
                    $quote->update(['assigned_to' => $user->id]);
                    Audit::log('quote.assigned', $quote, before: $before,
                        after: ['assigned_to' => $quote->assigned_to],
                        actor: $user);

                    return back()->with('quote_status',
                        'Owner set: '.ContactGuard::mask($user->name).'.');
                }
                // V134: owner trashed holeo naam dekhabe,
                // "already clear" false success na.
                $sameOwner = $quote->assigned_to
                    ? User::withTrashed()->find($quote->assigned_to) : null;

                return back()->with('quote_status', $sameOwner
                    ? 'Owner already set: '.ContactGuard::mask($sameOwner->name).'.'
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
                // V163: alada error dile id ache kina guess
                // kora jeto (oracle) — na-thaka id er exists
                // validation error er hubohu ek-i response.
                return back()->withErrors(['assigned_to'
                        => 'The selected assigned to is invalid.'])
                    ->withInput()->with('quote_form_id', $quote->id);
            }

            // V115: same owner re-save e false audit na.
            if ((int) ($quote->assigned_to ?? 0) === (int) ($owner?->id ?? 0)) {
                return back()->with('quote_status', $owner
                    ? 'Owner already set: '.ContactGuard::mask($owner->name).'.' : 'Owner already clear.');
            }
            $before = ['assigned_to' => $quote->assigned_to];
            $quote->update(['assigned_to' => $owner?->id]);
            Audit::log('quote.assigned', $quote, before: $before,
                after: ['assigned_to' => $quote->assigned_to], actor: $user);

            return back()->with('quote_status', $owner
                ? 'Owner set: '.ContactGuard::mask($owner->name).'.' : 'Owner cleared.');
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
            // V140: dead-owner quote e prothom Sales details
            // touch ei owner actor hobe (credit tar-i);
            // closed hole claim na, lock-i thakbe.
            $deadOwner = $quote->assigned_to !== null
                && ! $this->quoteOwnerAlive($quote);
            // V142: unowned open quote details touch eo claim.
            // V146: details touch claim OM/admin er o.
            $claimDeadOwner = ($deadOwner || $quote->assigned_to === null)
                && ! $quote->isClosed();
            // V137: closed + owner chara quote eo validation
            // age — currency rule e stored currency guess kore
            // non-owner hidden currency jene jeto (oracle).
            // Owner/manager path ager motoi.
            // V140: closed dead-owner eo ek-i oracle bondho.
            if ($this->closedQuoteLocked($user, $quote)
                && ($quote->assigned_to === null || $deadOwner)) {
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
                    // V147: whitespace-only clear validation
                    // error dito — faka hole null.
                    // V154: currency canonical trim+uppercase
                    // ('EU '/'eu' form value o save hobe,
                    // store hobe 'EU').
                    $trimmed = trim($request->input($field));
                    if ($field === 'currency') {
                        // V189: NBSP-padded currency validation
                        // e atke jeto — canonical kore nao.
                        $trimmed = self::canonicalCurrency(
                            $request->input($field));
                    }
                    $request->merge([$field => $trimmed === '' ? null : $trimmed]);
                }
            }
            // V156: note er ashepashe space thakle stored
            // trimmed note er sathe milto na — double submit
            // stale error, lomba note exemption o miss.
            // Cf (ZWSP) trim ekhane na — invisible guard pore.
            $noteSpaceTrimmed = is_string($request->input('note'))
                ? preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '',
                    $request->input('note'))
                : null;
            try {
                $validated = $request->validate([
                    // V144: stored legacy note 2000+ hole hubohu
                    // same note e max na (V114/V134 exemption er
                    // moto) — amount-only save atke jeto. Bodlale
                    // lomba note ekhono badha.
                    'note' => array_merge(['nullable', 'string'],
                        $request->input('note') === $quote->note
                            || ($noteSpaceTrimmed !== null
                                && $noteSpaceTrimmed !== ''
                                && $noteSpaceTrimmed === $quote->note)
                            ? [] : ['max:2000',
                                // V162: single-line note e CRLF na
                                // (legacy unchanged upore exempt).
                                \App\Support\TextGuard::singleLine()]),
                    // V102: 0 / negative / 3-decimal amount save
                    // hoto. Empty pathale amount clear hobe.
                    'amount' => ['nullable', 'numeric', 'decimal:0,2',
                        'gt:0', 'max:9999999999.99'],
                    // V114: legacy currency (EUR) unchanged cholbe,
                    // amount chupchap BDT hoye jeto na.
                    // V154: stored 'EU ' padded hole allowed
                    // value o canonical 'EU' — na hole form
                    // er hubohu value-i validation e atke jeto.
                    'currency' => ['nullable', 'string', 'max:10',
                        \Illuminate\Validation\Rule::in(array_merge(
                            ['BDT', 'USD'],
                            [self::canonicalCurrency(
                                (string) $quote->currency)]))],
                    'follow_up_at' => ['nullable', DateInput::dayOrSame($quote->follow_up_at?->toDateString())], // V134
                    'expected_updated_at' => ['nullable', 'string', 'max:60'],
                ]);
            } catch (ValidationException $e) {
                // JSON request e redirect na — 422 errors-i
                // ferot jabe (bool/float id type guard).
                if ($request->expectsJson()) {
                    throw $e;
                }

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

            // V156: space-trim agei — alreadySaved compare
            // stored trimmed note er sathei hobe.
            if (is_string($validated['note'] ?? null)
                && $noteSpaceTrimmed !== null
                && $noteSpaceTrimmed !== '') {
                $validated['note'] = $noteSpaceTrimmed;
            }

            // V118: double submit — pathano field gulo already
            // hubohu save ache, stale/lock error na diye
            // success (audit row o na). Na pathano field
            // compare hobe na; currency alada hole already
            // saved na (amount chara currency save hoy na).
            // V123: owner closed quote eo double submit success.
            $alreadySaved = $this->quoteDetailsAlreadySaved($validated, $quote);
            if ($alreadySaved) {
                // V140: no-change save eo dead-owner claim —
                // na hole quote sob Sales er kache khola thakto.
                if ($claimDeadOwner) {
                    $this->claimDeadOwnerQuote($user, $quote);
                }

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
            // V159: stored whitespace currency amount
            // save eo heal hoto na (currency faka ele
            // purono spaces-i thakto). Amount thakle
            // BDT boshao.
            if (! array_key_exists('currency', $changes)
                && ($validated['amount'] ?? null) !== null
                && $validated['amount'] !== ''
                && (trim((string) $quote->currency) === ''
                    || $this->invisibleOnly(
                        (string) $quote->currency))) {
                $changes['currency'] = 'BDT';
            }

            // V115: currency bodle amount faka hole currency
            // chupchap purono thakto, "saved" bolto — bolo.
            // V154: padded stored currency er sathe miliye
            // false "currency not changed" message na.
            $currencyDropped = ! empty($validated['currency'])
                && $validated['currency'] !== (self::canonicalCurrency(
                    (string) ($quote->currency ?: 'BDT')) ?: 'BDT')
                && ! array_key_exists('currency', $changes);
            // V115: hubohu same save e false audit na.
            // V154: ekhane raw compare-i thakbe — canonical
            // 'EU' vs stored 'EU ' alada dhore save hole
            // padding muche 'EU' store hobe.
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
                if ($claimDeadOwner) {
                    $this->claimDeadOwnerQuote($user, $quote);
                }

                return back()->with('quote_status', $currencyDropped
                    ? 'Currency not changed — add an amount first.'
                    : 'No change to save.');
            }
            // V140: details edit er sathei dead-owner claim,
            // ek-i update/audit e — credit actor er.
            $detailFields = ['note', 'amount', 'currency', 'follow_up_at'];
            if ($claimDeadOwner) {
                $effective['assigned_to'] = $user->id;
                $detailFields[] = 'assigned_to';
            }
            $before = $quote->only($detailFields);
            $quote->update($effective);
            Audit::log('quote.details_updated', $quote, before: $before,
                after: $quote->only($detailFields),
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
                \App\Support\TextGuard::letterOrDigit(),
                \App\Support\TextGuard::singleLine()], // V162
            'assigned_to' => ['required', 'integer', \App\Support\TextGuard::integerValue(), 'bail', 'exists:users,id'], // V154: nested array id te exists 500 dito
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
                && ! $this->hasRole($assignee, ...array_filter(
                    StaffRole::cases(),
                    fn (StaffRole $r) => $r !== StaffRole::Viewer)))
            || $assignee->is_active === false) {
            return back()->withInput()
                ->with('task_error', 'Choose an active staff member.');
        }

        // V123: duplicate check + assign lock chara chilo —
        // parallel double submit duitai check pass kore
        // duita task banato. Actor row lock kore serial koro
        // (onno create path er motoi).
        // V143: BD quick task er moto shared first-user lock
        // age (tarpor actor — shipment create er order ei),
        // na hole duijon creator parallel e duplicate banato.
        return DB::transaction(function () use ($user, $validated, $assignee, $tasks) {
            User::query()->orderBy('id')->lockForUpdate()->first();
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            // V97: double submit e ek-i task duibar banto. Open task
            // same title+person thakle badha; done hole abar
            // same kaj deya jabe.
            // V120: NBSP/ZWSP variant duplicate guard faki dito.
            // V143: creator scope chilo — onno jon ek-i kaj
            // dile duplicate hoto (BD te global). Future-dated
            // row ulta legit task atkato, tai bad.
            // V197: hyphen/space title twin duplicate banto.
            $titleKey = \App\Support\TextGuard::nameKey($validated['title']);
            // V144: sudhu known open status na — unknown legacy
            // status ('pending') o open-i, duplicate guard e
            // porto na. Approved/cancelled chara sob-i open
            // (calendar er NOT IN hisab er motoi).
            $duplicate = Task::where('assigned_to', $assignee->id)
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                // V189: null-status open task duplicate guard
                // eo porto na.
                ->where(fn ($w) => $w->whereNull('status')
                    ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." NOT IN ('approved','cancelled')"))
                ->get()
                ->contains(fn ($t) => \App\Support\TextGuard::nameKey($t->title)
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

            return back()->with('task_status', 'Task created for '.ContactGuard::mask($assignee->name).'.');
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
        // V148: future created_at task list e nai, kintu
        // direct POST e proof submit hoto. Assignee/status
        // check er agei "not found" — existence oracle na.
        if ($task->created_at && $task->created_at->gt(now())) {
            return back()->withInput()
                ->with('task_error', 'Task not found. Refresh the page.');
        }
        // V109: withInput — _form shoho fire jay, proof text
        // sudhu ei task er row tei abar dekha jay.
        if ($task->assigned_to !== $user->id && ! $this->isManager($user)) {
            return back()->withInput()
                ->with('task_error', 'You can only submit your own tasks.');
        }
        // V131: legacy 'Accepted' task proof submit e atke jeto.
        // V189: 'in progress'/'in-progress' o cholbe.
        // V197: 'accepted.' punctuation shoho atke jeto.
        $proofStatus = \App\Support\TextGuard::statusKey(
            (string) $task->status);
        if (! in_array($proofStatus,
            ['accepted', 'in_progress'], true)) {
            return back()->withInput()
                ->with('task_error', 'Start the task first, then submit proof.');
        }
        // V189: service state machine canonical status-i
        // chene — separator variant age canonical kore dao
        // (sudhu row ekhono hubohu oi status ei thakle).
        if ($task->status !== $proofStatus) {
            Task::query()->whereKey($task->id)
                ->where('status', $task->status)
                ->update(['status' => $proofStatus]);
            $task->status = $proofStatus;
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
        // V148: proof link e phone/email thakle save hoto,
        // photo shoho dile note eo copy hoto — note er motoi
        // guard, photo store er agei.
        // V149: note + link e bhag kora contact o bondho.
        if (ContactGuard::contains($validated['proof_url'] ?? null)
            || ContactGuard::splitContains([
                $validated['proof_note'] ?? null,
                $validated['proof_url'] ?? null,
            ])) {
            return back()->withInput()->with('task_error',
                'Do not put a phone number or email in a proof link.');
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
     * V136: private proof photo — OM/admin, assignee ba
     * assigner chara keu pabe na. Legacy public file o ei
     * route diyei asbe.
     */
    public function proofPhoto(Request $request, Task $task): \Symfony\Component\HttpFoundation\Response
    {
        $user = $request->user();
        // V150: future created_at task list e nai, kintu
        // direct GET e proof photo peto (submitProof V148
        // er motoi guard). Generic 404 — oracle na.
        if ($task->created_at && $task->created_at->gt(now())) {
            return response()->json(['ok' => false,
                'message' => 'File not found.'], 404);
        }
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
                    return $disk->response($path, basename($path),
                        ['X-Content-Type-Options' => 'nosniff',
                            'Content-Security-Policy' => 'sandbox'],
                        'inline');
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

    /**
     * V173: task file asset (message theke copy kora file
     * shoho) — proof photo er motoi access: manager,
     * assignee ba assigner chara keu pabe na.
     */
    public function taskAssetDownload(Request $request, Task $task,
        \App\Models\TaskAsset $asset): \Symfony\Component\HttpFoundation\Response
    {
        $user = $request->user();
        if (($task->created_at && $task->created_at->gt(now()))
            || (int) $asset->task_id !== (int) $task->id) {
            return response()->json(['ok' => false,
                'message' => 'File not found.'], 404);
        }
        if ((! $user->is_admin
                && ! $this->hasRole($user, ...StaffRole::cases()))
            || (! $this->isManager($user)
                && (int) $task->assigned_to !== $user->id
                && (int) $task->assigned_by !== $user->id)) {
            return response()->json(['ok' => false,
                'message' => 'You do not have access to this file.'], 403);
        }
        $path = $asset->path;
        if (! $path
            || ! preg_match('#^task-assets/'.(int) $task->id.'/[^/]+$#', $path)) {
            return response()->json(['ok' => false,
                'message' => 'File not found.'], 404);
        }
        try {
            $disk = Storage::disk('local');
            if ($disk->exists($path)) {
                return $disk->download($path,
                    basename((string) ($asset->title ?: $path)),
                    ['X-Content-Type-Options' => 'nosniff',
                        'Content-Security-Policy' => 'sandbox']);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['ok' => false,
            'message' => 'File not found.'], 404);
    }

    /** 67: edit own message only. OM cannot edit another person's. */
    public function updateMessage(Request $request, string $message, ConversationService $conversations): RedirectResponse
    {
        $user = $request->user();
        // V140: invalid legacy role e ConversationService
        // enum cast 500 dito (submitProof V138 er motoi guard).
        if (! $user->is_admin
            && ! $this->hasRole($user, ...StaffRole::cases())) {
            return back()->withInput()
                ->with('conversation_error', 'Your role was removed. Ask Operation Manager.');
        }
        // V218: na-thaka / onner / access-charaa message e
        // alada error dile private message id ache kina
        // guess kora jeto (delete V148 er motoi ek error).
        $message = Message::query()->find($message);
        if (! $message
            || $message->sender_id !== $user->id
            || ! $conversations->canAccess($user, $message->conversation)) {
            return back()->with('conversation_error',
                'That message was already deleted. Refresh the page.');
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
        // V140: invalid legacy role e enum cast 500 dito,
        // updateMessage er motoi guard age.
        if (! $user->is_admin
            && ! $this->hasRole($user, ...StaffRole::cases())) {
            return back()
                ->with('conversation_error', 'Your role was removed. Ask Operation Manager.');
        }
        // V116: double delete gave a raw 404 (route-model
        // binding). Plain id + find: already gone is fine.
        $message = Message::query()->find($message);
        // V148: onner message / access chara message e alada
        // error dile id ache kina guess kora jeto (oracle) —
        // na thaka message er motoi "Already deleted.".
        if (! $message
            || $message->sender_id !== $user->id
            || ! $conversations->canAccess($user, $message->conversation)) {
            return back()->with('conversation_status', 'Already deleted.');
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
        $month = now('Asia/Dhaka')->format('Y-m');
        // V164: legacy target 10000 er beshi hole form er
        // hubohu value-i max e atke save hoto na (quote
        // legacy exemption pattern). Bodlale bound thakbe.
        // V195: padded legacy month lookup eo (BD V194 moto).
        // V207: '2027-01.' punctuation month o sqlMonthKey diye.
        // V216: tab/Bengali-digit month SQL fold pare na —
        // nijer target table choto, PHP monthKey filter.
        $monthTargets = fn () => SalesTarget::where('user_id', $user->id)
            ->orderBy('id')->get()
            ->filter(fn ($t) => \App\Support\TextGuard::monthKey(
                (string) $t->month) === $month)->values();
        $existingTarget = $monthTargets()->first()?->target_quotes;
        $targetInput = $request->input('target_quotes');
        $targetSame = $existingTarget !== null
            && (is_int($targetInput)
                || (is_string($targetInput)
                    && preg_match('/^\+?\d+$/', trim($targetInput)) === 1))
            && (int) $targetInput === (int) $existingTarget;
        $validated = $request->validate([
            'target_quotes' => array_merge(
                ['required', 'integer',
                    \App\Support\TextGuard::integerValue(), 'min:0'],
                $targetSame ? [] : ['max:10000']),
            // V120: form er month (Dhaka). Na pathale ager moto.
            'month' => ['nullable', 'string', 'date_format:Y-m'],
        ]);
        // V120: month bodle gele purono form er target notun
        // month e boshto. Input shoho fire pathao.
        if (! empty($validated['month']) && $validated['month'] !== $month) {
            return back()->withInput()
                ->with('sales_error', 'Month changed. Refresh the page.');
        }

        // V118: parallel first save e dujonei row na peye
        // insert korto — unique (user, month) e ekta 500
        // hoto. User row lock kore serial koro.
        return DB::transaction(function () use ($user, $validated, $month, $monthTargets) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            // V114: same target abar save e false audit na.
            $twins = $monthTargets();
            $existingTarget = $twins->first();
            // V195: padded row heal — duplicate row na.
            // Exact twin alada thakle merge kore muche dao.
            // V205: update er age purono value dhoro —
            // $target ek-i object, update e mutate hoye
            // compare sobsomoy equal hoto, target bodlaleo
            // audit porto na.
            $beforeQuotes = $existingTarget
                ? (int) $existingTarget->target_quotes : null;
            if ($existingTarget) {
                SalesTarget::whereIn('id', $twins->pluck('id'))
                    ->where('id', '!=', $existingTarget->id)->delete();
                $existingTarget->update(['month' => $month,
                    'target_quotes' => $validated['target_quotes']]);
                $target = $existingTarget;
            } else {
                $target = SalesTarget::create(['user_id' => $user->id,
                    'month' => $month,
                    'target_quotes' => $validated['target_quotes']]);
            }
            if (! $existingTarget
                || $beforeQuotes !== (int) $target->target_quotes) {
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
            // V162: single-line field e CRLF na; optional
            // note e visible() na (invisible hole null hoy).
            'product' => ['required', 'string', 'max:180',
                \App\Support\TextGuard::letterOrDigit(),
                \App\Support\TextGuard::singleLine()],
            'country' => ['nullable', 'string', 'max:100',
                \App\Support\TextGuard::letterOrDigit(),
                \App\Support\TextGuard::singleLine()],
            'status' => ['required', 'in:'.implode(',', Shipment::STATUSES)],
            'eta' => ['nullable', DateInput::day()], // V134
            'note' => ['nullable', 'string', 'max:500',
                \App\Support\TextGuard::singleLine()],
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
        // V167: held shipment e hold reason (note) na
        // thakle Sales card e keno held bojha jeto na.
        if ($validated['status'] === 'held'
            && ! preg_match('/[\p{L}\p{N}]/u',
                (string) ($validated['note'] ?? ''))) {
            return back()->withInput()->with('sales_error',
                'Write the hold reason in the note.');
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
        // V140: phone product+country+note e bhag kore dileo
        // page e eksathe dekhaito — jora o check.
        if ($this->splitContact([$validated['product'],
            $validated['country'] ?? null,
            $validated['note'] ?? null])) {
            return back()->withInput()
                ->with('sales_error',
                    'Do not add phone or email in shipment details.');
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
            // V159: duplicate hote hole ETA/arrival
            // miltei hobe — puro table hydrate na kore
            // SQL ei narrow koro, PHP compare baki.
            ->when($validated['eta'] ?? null,
                fn ($q, $eta) => $q->where(fn ($w) => $w
                    ->whereDate('eta', $eta)
                    ->orWhere(fn ($w2) => $w2->whereNull('eta')
                        ->whereDate('arrival_date', $eta))),
                fn ($q) => $q->whereNull('eta')
                    ->whereNull('arrival_date'))
            // V133: status alada holeo ek-i consignment duplicate (ExportOps er moto).
            ->get()
            // V136: delivered consignment sesh — ek-i product/
            // country te notun shipment legit, duplicate na.
            ->contains(fn ($s) => ! ($validated['status'] !== 'delivered'
                    && \App\Support\TextGuard::statusKey((string) $s->status) === 'delivered')
                // V194: ExportOps er motoi nameKey — hyphen
                // variant duplicate consignment banto.
                && \App\Support\TextGuard::nameKey(! \App\Support\TextGuard::invisibleOnly((string) ($s->product ?? '')) ? $s->product : $s->product_name) === \App\Support\TextGuard::nameKey($validated['product'])
                // V167: UK/United Kingdom ek-i destination
                // (ExportOps V166 er moto) — alias duplicate
                // shipment banto.
                && \App\Support\TextGuard::countryKey(! \App\Support\TextGuard::invisibleOnly((string) ($s->country ?? '')) ? $s->country : $s->destination)
                    === \App\Support\TextGuard::countryKey($validated['country'] ?? '')
                && (($s->eta ?? $s->arrival_date)?->format('Y-m-d')) === ($validated['eta'] ?? null)
                && $key($s->note) === $key($validated['note'] ?? null)
                // V131: departure/origin wala BD row alada
                // shipment — plain Sales create atkato.
                && ! $s->departure_date && ! filled($s->origin)
                // V149: eta + alada arrival_date wala BD row
                // alada consignment — store duplicate atkato,
                // update e arrival equality chilo. Arrival
                // ekai eta hole (eta null) duplicate thakbe.
                && (! $s->arrival_date || ! $s->eta));
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This shipment is already saved.');
        }

        $shipment = Shipment::create($validated + ['created_by' => $user->id]);
        // V168: note/hold reason audit e chilo na.
        Audit::log('shipment.created', $shipment,
            after: $shipment->only(['product', 'country', 'status', 'eta', 'note']),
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
            // V167: held hole hold reason note e — update
            // form eo note field (age chiloi na).
            'note' => ['nullable', 'string', 'max:500',
                \App\Support\TextGuard::singleLine()],
            'expected_updated_at' => ['nullable', 'string', 'max:60'],
        ]);

        unset($validated['expected_updated_at']);
        // V167: note faka/invisible pathale purono note-i
        // thakbe (muche jabe na); notun lekha ele setai
        // save hobe. Existing note thakle held eo cholbe.
        $noteInput = $validated['note'] ?? null;
        unset($validated['note']);
        $noteChanged = is_string($noteInput)
            && trim($noteInput) !== ''
            && ! $this->invisibleOnly($noteInput)
            && \App\Support\TextGuard::normKey($noteInput)
                !== \App\Support\TextGuard::normKey($shipment->note);
        if ($noteChanged) {
            // V167: notun note e buyer phone/email na
            // (store er guard; bhag kore dileo na).
            if (ContactGuard::contains($noteInput)
                || $this->splitContact([
                    ! \App\Support\TextGuard::invisibleOnly((string) ($shipment->product ?? ''))
                        ? $shipment->product : $shipment->product_name,
                    ! \App\Support\TextGuard::invisibleOnly((string) ($shipment->country ?? ''))
                        ? $shipment->country : $shipment->destination,
                    $noteInput])) {
                return back()->withInput()->with('sales_error',
                    'Do not add phone or email in shipment details.');
            }
            $validated['note'] = trim($noteInput);
        }
        // V119: legacy status token ele current status-i.
        if (ContactGuard::statusMatches(
            $validated['status'], $shipment->status, Shipment::STATUSES)) {
            $validated['status'] = $shipment->status;
        }
        // V125: double-click e dwitiyo submit false stale error
        // dito — same status+ETA hole already-saved success.
        $etaEarly = array_key_exists('eta', $validated)
            ? $validated['eta'] : $shipment->eta?->format('Y-m-d');
        // V167: sudhu note bodlaleo change — no-change
        // bole note hariye jeto.
        if ($validated['status'] === $shipment->status
            && $etaEarly === $shipment->eta?->format('Y-m-d')
            && ! $noteChanged) {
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
        // V188: 'in transit' legacy hole order guard faki dito,
        // pichone (shipped) neya jeto — separator fold koro.
        // V190: NBSP held/delivered guard bypass korto.
        $currentStatus = \App\Support\TextGuard::statusKey(
            (string) $shipment->status);
        // V128: legacy "Delivered"/"Held " token raw fire asto,
        // normalized er sathe mile na bole ETA-only edit o
        // status-change bole reject hoto. Same status hole
        // canonical kore nao (save eo thik hoye jabe).
        if (\App\Support\TextGuard::statusKey((string) $validated['status'])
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
                // V193: status faka mane ber hoy ni — hold cholbe.
                $validated['status'] === 'held'
                    && (in_array($currentStatus, ['shipped', 'in_transit'], true)
                        || ($legacyStatus && $currentStatus !== '')) =>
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
        // V167: held hole hold reason lagbei — notun note
        // ba existing note, jekono ekta thaklei cholbe.
        if ($validated['status'] === 'held'
            && ! preg_match('/[\p{L}\p{N}]/u',
                (string) ($validated['note'] ?? $shipment->note ?? ''))) {
            return back()->withInput()->with('sales_error',
                'Write the hold reason in the note.');
        }

        // V111: ETA bound update eo (store er motoi).
        // V112: delivered + future ETA na; age thekei delivered
        // row er unchanged ETA re-save e atke jabe na.
        // V115: legacy far ETA unchanged holeo status-only save cholbe.
        // V150: eta na pathiye sudhu status delivered korleo
        // effective ETA ($etaEarly) bound check hobe — na
        // hole planned + kalke ETA delivered hoye jeto.
        // Legacy delivered unchanged exception ek-i thake.
        if (! empty($etaEarly)
            && ((($etaEarly > now('Asia/Dhaka')->addYears(2)->toDateString())
                    && $etaEarly !== $shipment->eta?->format('Y-m-d'))
                || ($etaEarly < now('Asia/Dhaka')->toDateString()
                    && in_array($validated['status'], ['planned', 'packing', 'held'], true) // V133
                    && $etaEarly !== $shipment->eta?->format('Y-m-d'))
                || ($etaEarly > now('Asia/Dhaka')->toDateString()
                    && $validated['status'] === 'delivered'
                    // V130: legacy "Delivered" unchanged ETA o
                    // exception pabe (exact match e atke jeto).
                    && ! ($currentStatus === 'delivered'
                        && $etaEarly === $shipment->eta?->format('Y-m-d'))))) {
            return back()->withInput()->with('sales_error', 'Check the ETA date.');
        }

        // V115: update form e product/country field nai —
        // legacy row te phone thakle status kokhono bodlano
        // jeto na. V167: note field elo, guard sudhu notun
        // note ei (upore); purono note e na.

        // V102: update kore onno shipment er sathe ek-i
        // product+country+status+eta hoye jeto (store e
        // guard chilo, update e chilo na). Eta na pathale
        // ager etai thakbe, seta diyei check.
        $eta = array_key_exists('eta', $validated)
            ? $validated['eta'] : $shipment->eta?->format('Y-m-d');
        // V164: ETA clear korle effective date arrival_date-i
        // thake — twin (eta null, ek-i arrival) SQL narrow
        // (eta+arrival duitai null) er baire pore duplicate
        // pair banto. Effective date diyei narrow/compare.
        $effectiveEta = $eta
            ?? $shipment->arrival_date?->format('Y-m-d');
        $key = fn ($v) => \App\Support\TextGuard::normKey($v);
        // V130: store er motoi — legacy "Delivered " row exact
        // match e porto na bole update diye duplicate banto,
        // future row ulta legit edit atke dito.
        $duplicate = Shipment::query()
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            // V133: status charai duplicate; ETA unchanged hole legacy
            // duplicate pair status-only edit atkabe na.
            // V169: note bodlaleo duplicate check cholbe — note
            // duplicate key te ache, note-only edit e hubhu
            // twin banano jeto.
            ->where('id', '!=', $shipment->id)
            ->when($eta === $shipment->eta?->format('Y-m-d')
                    && ! $noteChanged,
                fn ($q) => $q->whereRaw('1 = 0'))
            // V161: store er moto ETA diye SQL ei narrow —
            // update e puro table hydrate hoto.
            ->when($effectiveEta,
                fn ($q) => $q->where(fn ($w) => $w
                    ->whereDate('eta', $effectiveEta)
                    ->orWhere(fn ($w2) => $w2->whereNull('eta')
                        ->whereDate('arrival_date', $effectiveEta))),
                fn ($q) => $q->whereNull('eta')
                    ->whereNull('arrival_date'))
            ->get()
            // V143: store er motoi — delivered consignment
            // sesh, tar twin thakle notun/edited non-delivered
            // shipment er ETA edit duplicate bole atkabe na.
            ->contains(fn ($s) => ! ($validated['status'] !== 'delivered'
                    && \App\Support\TextGuard::statusKey((string) $s->status) === 'delivered')
                && \App\Support\TextGuard::nameKey(! \App\Support\TextGuard::invisibleOnly((string) ($s->product ?? '')) ? $s->product : $s->product_name)
                    === \App\Support\TextGuard::nameKey(! \App\Support\TextGuard::invisibleOnly((string) ($shipment->product ?? '')) ? $shipment->product : $shipment->product_name)
                // V167: UK/England ek-i destination
                // (store/ExportOps er moto alias).
                && \App\Support\TextGuard::countryKey(! \App\Support\TextGuard::invisibleOnly((string) ($s->country ?? '')) ? $s->country : $s->destination)
                    === \App\Support\TextGuard::countryKey(! \App\Support\TextGuard::invisibleOnly((string) ($shipment->country ?? '')) ? $shipment->country : $shipment->destination)
                && (($s->eta ?? $s->arrival_date)?->format('Y-m-d')) === $effectiveEta
                // V115: store e note key te chilo, update e na —
                // note alada legit shipment er ETA edit atke jeto.
                // V167: notun note ele seta diyei compare.
                && $key($s->note) === $key($validated['note'] ?? $shipment->note)
                // V131: arrival/departure/origin alada hole
                // legit alada shipment, update atkabe na.
                && ($s->arrival_date?->format('Y-m-d')
                    === $shipment->arrival_date?->format('Y-m-d'))
                && ($s->departure_date?->format('Y-m-d')
                    === $shipment->departure_date?->format('Y-m-d'))
                && \App\Support\TextGuard::nameKey($s->origin)
                    === \App\Support\TextGuard::nameKey($shipment->origin));
        if ($duplicate) {
            return back()->withInput()
                ->with('sales_error', 'This shipment is already saved.');
        }

        // V115: same status+ETA re-save e false audit na.
        // V167: note bodlale change-i.
        if ($validated['status'] === $shipment->status
            && $eta === $shipment->eta?->format('Y-m-d')
            && ! $noteChanged) {
            return back()->with('sales_status', 'No change — shipment already like this.');
        }
        // V168: note-only edit e audit before=after ek chilo.
        $before = $shipment->only(['status', 'eta', 'note']);
        $shipment->update($validated);
        Audit::log('shipment.updated', $shipment,
            before: $before,
            after: $shipment->only(['status', 'eta', 'note']),
            actor: $user);
        // V119: Sales diye held hole hold audit chilo na —
        // release e planned shipment packing hoye jeto.
        // V130: legacy "Held " row er ETA edit eo notun hold
        // audit porto (exact match) — normalized compare.
        if (\App\Support\TextGuard::statusKey((string) ($before['status'] ?? '')) !== 'held'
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
        // V155: SalesTools page sudhu Sales/OM/admin —
        // onno staff direct POST e reminder banto.
        if (! $this->isSalesOrManager($user)) {
            return back()->with('sales_error', 'Only Sales can add reminders.');
        }

        // V172: birthday/new_year proti bochor ghore — asol
        // tarikh past holeo (jonmo tarikh) cholbe, list e next
        // occurrence dekhay. Onno type e ager motoi past na.
        $annual = in_array($request->input('type'),
            ['birthday', 'new_year'], true);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:180',
                \App\Support\TextGuard::letterOrDigit(),
                \App\Support\TextGuard::singleLine()], // V162
            // V97: past date (year typo) save hoye "Due soon" e
            // chirodin atke thakto.
            // V109: future typo (3026) o atke thakto — 2 bochor cap.
            'remind_on' => ['required',
                $annual ? DateInput::annualDay() : DateInput::day(),
                'after_or_equal:'.($annual
                    ? '1900-01-01'
                    : now('Asia/Dhaka')->toDateString()),
                'before_or_equal:'.now('Asia/Dhaka')->addYears(2)->toDateString()],
            'type' => ['required', 'in:'.implode(',', GreetingReminder::TYPES)],
            // V162: note single-line, visible() na.
            'note' => ['nullable', 'string', 'max:500',
                \App\Support\TextGuard::singleLine()],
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

        // V175: annual date future year e dile (2028-01-20)
        // stored oi bochor-i thakto — list e next occurrence
        // er bodle 2028 dekhato, Due soon eo asto na. Next
        // occurrence er pore hole next occurrence ei nao.
        // Past jonmo tarikh ager motoi thakbe.
        // V177: future 29 Feb dile nextAnnual 28 Feb baniye
        // asol leap-day birthday-i hariye jeto — 29 Feb
        // lekha jemon ache temon-i thakbe.
        if ($annual
            && ! str_ends_with($validated['remind_on'], '-02-29')) {
            $nextAnnual = $this->nextAnnualDate($validated['remind_on']);
            if ($validated['remind_on'] > $nextAnnual) {
                $validated['remind_on'] = $nextAnnual;
            }
        }

        // V119: duplicate check + create lock chara — parallel
        // double submit e duita reminder banto.
        return DB::transaction(function () use ($user, $validated) {
        User::query()->whereKey($user->id)->lockForUpdate()->first();

        // V92: double submit / stale page e ek-i reminder duibar
        // save hoto. Same manush + name + date + type hole badha.
        // V197: hyphen/space naam twin duplicate banto
        // (note ager motoi normKey).
        $nameKey = \App\Support\TextGuard::nameKey($validated['name']);
        // V114: note alada hole notun reminder (note hariye jeto).
        $duplicate = GreetingReminder::where('user_id', $user->id)
            // V165: future created_at row list e nai, kintu
            // duplicate guard e asol reminder atke dito.
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            // V133: legacy 'Birthday' casing duplicate guard faki dito.
            // V187: blank/'new year' legacy twin duplicate
            // guard faki dito.
            // V193: tab/em-space type duplicate guard faki dito.
            // V218: OR bracket chara user scope er baire
            // chole jeto — onner blank-type reminder save
            // atke dito.
            ->where(fn ($w) => $w->whereRaw(
                \App\Support\TextGuard::sqlStatusKey('type').' = ?'
                ." OR ((type IS NULL OR ".\App\Support\TextGuard::sqlStatusKey('type')
                ." = '') AND ? = 'greeting')",
                [$validated['type'], $validated['type']]))
            ->get()
            // V173: annual hole month-day millei duplicate
            // (1990-05-15 ar 2027-05-15 ek-i birthday).
            ->filter(fn ($r) => in_array($validated['type'],
                    ['birthday', 'new_year'], true)
                ? $this->annualKey($r->remind_on?->toDateString())
                    === $this->annualKey($validated['remind_on'])
                : $r->remind_on?->toDateString()
                    === $validated['remind_on'])
            ->contains(fn ($r) => \App\Support\TextGuard::nameKey($r->name) === $nameKey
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


    /**
     * V172: annual date er next occurrence — SalesTools page
     * er nextAnnual() er motoi (29 Feb -> 28 Feb), jate edit
     * form er prefill date chin te para jay.
     */
    /** V173: annual reminder er duplicate key — bochor
     *  bad, month-day-i asol (29 Feb -> 28 Feb, nextAnnual
     *  er motoi). Past birth date ar next occurrence ek-i
     *  reminder, duita save hobe na. */
    protected function annualKey(?string $date): ?string
    {
        if (! $date) {
            return null;
        }
        $parsed = \Illuminate\Support\Carbon::parse($date);
        $day = ($parsed->month === 2 && $parsed->day === 29)
            ? 28 : $parsed->day;

        return sprintf('%02d-%02d', $parsed->month, $day);
    }

    protected function nextAnnualDate(string $stored): string
    {
        $date = \Illuminate\Support\Carbon::parse($stored);
        $today = now('Asia/Dhaka');
        $make = function (int $year) use ($date) {
            $day = min($date->day,
                \Illuminate\Support\Carbon::create($year, $date->month, 1)->daysInMonth);

            return \Illuminate\Support\Carbon::create($year, $date->month, $day)
                ->toDateString();
        };
        $candidate = $make($today->year);

        return $candidate < $today->toDateString()
            ? $make($today->year + 1) : $candidate;
    }

    /** V168: edit own greeting reminder (age delete+recreate
     *  lagto, past date hole reminder-i hariye jeto).
     *  Faka field = purono tai thakbe. */
    public function updateGreeting(Request $request, string $reminder): RedirectResponse
    {
        $user = $request->user();
        if (! $this->isSalesOrManager($user)) {
            return back()->with('sales_error', 'Only Sales can edit reminders.');
        }

        return DB::transaction(function () use ($request, $user, $reminder) {
            // V169: store er moto user row age lock — parallel
            // store/update duplicate check race e duita twin
            // banato.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $reminder = GreetingReminder::query()->whereKey($reminder)
                ->lockForUpdate()->first();
            // Onner reminder ache kina jana jabe na (delete er motoi).
            if (! $reminder || (int) $reminder->user_id !== (int) $user->id) {
                return back()->with('sales_status', 'Already deleted.');
            }
            // V170: legacy name/note/date hubhu rekhe onno
            // field edit o validation e atke jeto (181-char
            // name, 501-char note, 2040 date). Unchanged hole
            // strict rule na, bodlale full rule-i.
            // V173: name[]=x array pathale (string) cast e
            // 500 hoto validation er agei — string na hole
            // faka, validation ei atke jabe.
            $rawText = fn ($v) => is_string($v) ? trim($v) : '';
            $nameSame = $rawText($request->input('name', ''))
                === trim((string) $reminder->name);
            $noteSame = $rawText($request->input('note', ''))
                === trim((string) $reminder->note);
            // V172: save er por type jeta hobe setai annual
            // kina thik kore (notun type pathale seta, na hole
            // stored type — legacy casing shoho).
            $submittedType = $rawText($request->input('type', ''));
            $effectiveType = in_array($submittedType,
                GreetingReminder::TYPES, true)
                ? $submittedType
                : (\App\Support\TextGuard::statusKey(
                    (string) $reminder->type) ?: 'greeting');
            $annual = in_array($effectiveType,
                ['birthday', 'new_year'], true);
            $validated = $request->validate([
                'name' => $nameSame
                    ? ['nullable', 'string']
                    : ['nullable', 'string', 'max:180',
                        \App\Support\TextGuard::letterOrDigit(),
                        \App\Support\TextGuard::singleLine()],
                'remind_on' => ['nullable', DateInput::dayOrSame(
                    $reminder->remind_on?->toDateString(), $annual)],
                'type' => ['nullable', 'in:'.implode(',', GreetingReminder::TYPES)],
                'note' => $noteSame
                    ? ['nullable', 'string']
                    : ['nullable', 'string', 'max:500',
                        \App\Support\TextGuard::singleLine()],
                // V174: stamp = timestamp|hash (36 char) —
                // baki endpoint er moto max:60.
                'expected_updated_at' => ['nullable', 'string', 'max:60'],
            ]);
            $changes = [];
            foreach (['name', 'remind_on', 'type', 'note'] as $field) {
                $value = $validated[$field] ?? null;
                if (is_string($value) && trim($value) !== ''
                    && ! $this->invisibleOnly($value)) {
                    $changes[$field] = trim($value);
                }
            }
            // V169: prefilled note faka kore save dile note
            // sotti muchbe — age faka mane keep chilo, "updated"
            // bole purono note-i theke jeto.
            if (array_key_exists('note', $validated)
                && (trim((string) ($validated['note'] ?? '')) === ''
                    || $this->invisibleOnly($validated['note'] ?? null))) {
                $changes['note'] = null;
            }
            // V175: store er motoi — annual date next
            // occurrence er porer bochore dile next
            // occurrence ei nao (same month-day hole niche
            // V172 guard stored jonmo bochor rekhe dibe).
            // V177: future 29 Feb o 28 Feb hobe na (store).
            if ($annual && isset($changes['remind_on'])
                && ! str_ends_with($changes['remind_on'], '-02-29')) {
                $nextAnnual = $this->nextAnnualDate(
                    $changes['remind_on']);
                if ($changes['remind_on'] > $nextAnnual) {
                    $changes['remind_on'] = $nextAnnual;
                }
            }
            // V172: annual reminder list e next occurrence
            // dekhay, edit form eo sei date-i prefill thake.
            // Note-only save e sei date stored date ke soriye
            // dito (asol jonmo bochor hariye jeto) — submitted
            // date stored date er next occurrence hole date
            // change na, stored tai thakbe.
            if ($annual && isset($changes['remind_on'])
                && $reminder->remind_on
                && $changes['remind_on'] !== $reminder->remind_on->toDateString()
                && $changes['remind_on'] === $this->nextAnnualDate(
                    $reminder->remind_on->toDateString())) {
                unset($changes['remind_on']);
            }
            // V171: double-submit e hubhu eki value hole
            // stale error na — already saved. Real change
            // holei stale check.
            $noChange = collect($changes)->every(function ($value, $field) use ($reminder) {
                $current = $field === 'remind_on'
                    ? $reminder->remind_on?->toDateString()
                    : $reminder->{$field};

                return trim((string) ($value ?? ''))
                    === trim((string) ($current ?? ''));
            });
            if ($noChange) {
                return back()->with('sales_status',
                    'No change — reminder already like this.');
            }
            // V174: field hash shoho stamp — ek-i second e
            // onner note/name change o stale form dhora porbe.
            // Purono bare timestamp stamp isStale ei cholbe.
            if (StaleStamp::isStale(
                $validated['expected_updated_at'] ?? null,
                $reminder, StaleStamp::GREETING)) {
                // V176: stale error e old input hariye jeto —
                // baki endpoint er motoi lekha fire dao, na
                // hole edit form stored value te reset hoto.
                return back()->withInput()->with('sales_error',
                    'This reminder changed. Refresh the page, then save again.');
            }
            // V218: legacy naam e phone thakle naam na
            // bodle note/date edit o atke jeto — sudhu
            // notun/bodlano naam ei guard.
            if (isset($changes['name'])
                && trim((string) $changes['name'])
                    !== trim((string) $reminder->name)
                && ContactGuard::contains($changes['name'])) {
                return back()->withInput()->with('sales_error',
                    'Do not put a phone number or email in the name.');
            }
            // Notun date past/2-bochor-beshi na; hubhu purono
            // past date rekhe name/note edit cholbe.
            // V172: annual hole past cholbe (1900 theke),
            // future cap eki thakbe.
            if (isset($changes['remind_on'])
                && $changes['remind_on'] !== $reminder->remind_on?->toDateString()
                && ($changes['remind_on'] < ($annual
                        ? '1900-01-01'
                        : now('Asia/Dhaka')->toDateString())
                    || $changes['remind_on']
                        > now('Asia/Dhaka')->addYears(2)->toDateString())) {
                return back()->withInput()->with('sales_error',
                    'Check the reminder date.');
            }
            $merged = array_merge($reminder->only(
                ['name', 'type', 'note']), $changes);
            // V194: legacy null remind_on edit crash korto.
            $mergedDate = $changes['remind_on']
                ?? $reminder->remind_on?->toDateString();
            $duplicate = GreetingReminder::where('user_id', $user->id)
                ->whereKeyNot($reminder->id)
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                // V218: store er motoi OR bracket (user scope).
                ->where(fn ($w) => $w->whereRaw(
                    \App\Support\TextGuard::sqlStatusKey('type').' = ?'
                    ." OR ((type IS NULL OR ".\App\Support\TextGuard::sqlStatusKey('type')
                    ." = '') AND ? = 'greeting')",
                    [$mergedTypeKey = (\App\Support\TextGuard::statusKey(
                            (string) $merged['type']) ?: 'greeting'),
                        $mergedTypeKey]))
                ->get()
                // V173: store er motoi annual month-day dedupe.
                ->filter(fn ($r) => $annual
                    ? $this->annualKey($r->remind_on?->toDateString())
                        === $this->annualKey($mergedDate)
                    : $r->remind_on?->toDateString() === $mergedDate)
                // V197: store er motoi nameKey (note normKey).
                ->contains(fn ($r) => \App\Support\TextGuard::nameKey($r->name)
                        === \App\Support\TextGuard::nameKey($merged['name'])
                    && \App\Support\TextGuard::normKey($r->note)
                        === \App\Support\TextGuard::normKey($merged['note'] ?? null));
            if ($duplicate) {
                return back()->withInput()
                    ->with('sales_error', 'This reminder is already saved.');
            }
            $before = $reminder->only(['name', 'remind_on', 'type']);
            $reminder->update($changes);
            if ($reminder->wasChanged()) {
                Audit::log('greeting_reminder.updated', $reminder,
                    before: $before,
                    after: $reminder->only(['name', 'remind_on', 'type']),
                    actor: $user);
            }

            // V169: kichui na bodlale false "updated" na.
            return back()->with('sales_status', $reminder->wasChanged()
                ? 'Reminder updated.'
                : 'No change — reminder already like this.');
        });
    }

    /** 98: delete own greeting reminder only. */
    public function deleteGreeting(Request $request, string $reminder): RedirectResponse
    {
        $user = $request->user();
        // V140: storeGreeting er motoi — Viewer/role-sorano
        // user nijer purono reminder o muchte parbe na.
        // V155: page access er motoi Sales/OM/admin sudhu.
        if (! $this->isSalesOrManager($user)) {
            return back()->with('sales_error', 'Only Sales can delete reminders.');
        }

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
            // V147: onner reminder ache kina id guess kore
            // jana jeto (oracle) — na thakar motoi jawab.
            if ((int) $reminder->user_id !== (int) $user->id) {
                return back()->with('sales_status', 'Already deleted.');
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
            'product_id' => ['required', 'integer', \App\Support\TextGuard::integerValue(), 'bail', // V154: nested array id te exists 500 dito
                Rule::exists('products', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true)],
            // V162: "---" ba CRLF price note save hoto.
            'note' => ['required', 'string', 'max:1000',
                \App\Support\TextGuard::visible(),
                \App\Support\TextGuard::letterOrDigit(),
                \App\Support\TextGuard::singleLine()],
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
        // V140: phone product name + note e bhag kore dileo
        // price list e eksathe dekhaito — jora o check.
        if ($this->splitContact([$product->name, $validated['note']])) {
            return back()->withInput()
                ->with('sales_error',
                    'Do not put a phone number or email in a price note.');
        }

        // V93: double submit e ek-i price note duibar save hoto.
        // V97: guard chirodiner chilo — season e same note abar
        // deya jeto na; onno Sales dile duplicate hoto. Ekhon
        // sesh 24 ghonta, jekono Sales.
        // V120: NBSP/ZWSP variant duplicate guard faki dito.
        // V197: hyphen/space note twin duplicate banto.
        $noteKey = \App\Support\TextGuard::nameKey($validated['note']);
        // V158: age sesh 24 ghontay jekono matching note-i
        // block korto — dam A->B->A firle (ek-i dine) asol
        // reversion o atke jeto. Ekhon V155 null logic er
        // motoi: matching note sudhu product er latest
        // non-future note holei duplicate (null = sobcheye
        // purono, future note latest na). Dated latest
        // 24 ghontar purono hole season e abar deya jabe;
        // null latest hole chirodin block (V155).
        $latestNote = PriceNote::where('product_id',
            $validated['product_id'])
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->orderByRaw('created_at IS NULL')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        $duplicate = $latestNote
            && \App\Support\TextGuard::nameKey($latestNote->note)
                === $noteKey
            && ($latestNote->created_at === null
                || $latestNote->created_at->gte(now()->subDay()));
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
            // V147: greeting er motoi existence oracle bondho.
            if (! $this->isSalesOrManager($user)
                || ((int) $note->created_by !== (int) $user->id
                    && ! $this->isManager($user))) {
                return back()->with('sales_status', 'Already deleted.');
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
