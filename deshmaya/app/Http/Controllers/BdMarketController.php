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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Business Development market workspace writes.
 * BD / OM / admin only. Delete: own row or OM/admin.
 * No buyer contact details are accepted or stored here.
 */
class BdMarketController extends Controller
{
    /** V139: legacy invalid role string e enum cast 500 dito. */
    private function rawRole(?User $user): ?string
    {
        // V188: legacy casing/space known role-i (User e ek jayga).
        return \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);
    }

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
            && ! in_array($this->rawRole($user), [
                StaffRole::BusinessDevelopment->value,
                StaffRole::OperationManager->value,
            ], true))) {
            return back()->with('bd_error', 'Only Business Development can use the market workspace.');
        }

        return null;
    }

    /** V219: future created_at row UI te nai — direct POST
     *  eo edit/delete/status na (assignQuote V124 motoi). */
    private function futureRow($row): bool
    {
        return $row && $row->created_at
            && $row->created_at->gt(now());
    }

    /** V114: stale tab delete — row bodle gele delete na. */
    private function staleDelete(Request $request, $updatedAt): bool
    {
        // V140: faka stamp (legacy null row er page) + ekhon
        // row te stamp ache = stale tab, delete na. Stamp
        // ekebare na pathale purono form ager motoi cholbe.
        // Faka string middleware e null hoye ashe, tai key
        // ache kina setai present-but-empty er proman.
        if (! $request->exists('expected_updated_at')) {
            return false;
        }
        $expected = $request->input('expected_updated_at');

        return (filled($expected)
                && $expected !== $updatedAt?->toDateTimeString())
            || (! filled($expected) && $updatedAt !== null);
    }

    /** V140: present-but-empty stamp o stale (uporer motoi). */
    private function staleStamp(array $validated, $updatedAt): bool
    {
        return array_key_exists('expected_updated_at', $validated)
            && ((filled($validated['expected_updated_at'] ?? null)
                    && $validated['expected_updated_at']
                        !== $updatedAt?->toDateTimeString())
                || (! filled($validated['expected_updated_at'] ?? null)
                    && $updatedAt !== null));
    }

    /**
     * V165: buyer/BD "UK" ar "United Kingdom" duitai lekhe —
     * ek-i desh er target duita row hoye actual split hoto.
     * BdMarket page er countryKey er sathe ek-i alias map.
     */
    private function countryKey(?string $value): string
    {
        // V166: shared alias map TextGuard e.
        return \App\Support\TextGuard::countryKey($value);
    }

    private function canDelete(Request $request, ?int $createdBy): bool
    {
        $user = $request->user();

        return (bool) $user && ($user->is_admin
            || $this->rawRole($user) === StaffRole::OperationManager->value
            || $createdBy === $user->id);
    }

    /**
     * V167: row er malik chole geche kina — created_by null,
     * user trashed/inactive, ba role ekhon allowed list e nai
     * (admin hole malik ache dhora hobe). Emon orphan row
     * onno BD edit korte parbe, na hole status/target chirodin
     * atke thakto; delete kintu orphan eo OM/admin-i.
     */
    private function userDeparted(?int $userId, array $roles): bool
    {
        if (! $userId) {
            return true;
        }
        $user = User::withTrashed()->find($userId);

        return ! $user || $user->trashed()
            || $user->is_active === false
            || (! $user->is_admin
                && ! in_array($this->rawRole($user), $roles, true));
    }

    /** V167: edit = owner/OM/admin, ba orphan row hole jekono BD. */
    private function canEdit(Request $request, ?int $createdBy): bool
    {
        return $this->canDelete($request, $createdBy)
            || $this->userDeparted($createdBy, [
                StaffRole::BusinessDevelopment->value,
                StaffRole::OperationManager->value,
            ]);
    }

    /** V167: orphan row edit hole actor-i notun malik (adopt). */
    private function adoptIfOrphan(Request $request, array $changes, ?int $createdBy): array
    {
        if ($this->userDeparted($createdBy, [
            StaffRole::BusinessDevelopment->value,
            StaffRole::OperationManager->value,
        ])) {
            $changes['created_by'] = $request->user()->id;
        }

        return $changes;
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
        // V137: phone/email title+body ba name+note e bhag kore
        // dile prottek field alada pass korto, kintu page e
        // eksathe dekhaito.
        // V147: reverse/pair order eo (title 345678 + country
        // 01712) — shared splitContains.
        if (\App\Support\ContactGuard::splitContains($texts)) {
            return 'No phone or email here. Sales keeps buyer contact details.';
        }

        return null;
    }

    /** V171: edit e sudhu bodlano field contact-check —
     *  legacy contact-like purono field unrelated edit
     *  atkato. Split pair e bodlano field thaklei dhorbe;
     *  na-bodlano full-contact legacy field faka dhora. */
    private function contactDetailErrorChanged(
        array $merged, array $original, array $fields): ?string
    {
        $texts = [];
        $changedFlags = [];
        foreach ($fields as $field) {
            $changed = trim((string) ($merged[$field] ?? ''))
                !== trim((string) ($original[$field] ?? ''));
            if ($changed && \App\Support\ContactGuard::contains($merged[$field] ?? null)) {
                return 'No phone or email here. Sales keeps buyer contact details.';
            }
            $changedFlags[] = $changed;
            $texts[] = (! $changed
                && \App\Support\ContactGuard::contains($merged[$field] ?? null))
                ? '' : ($merged[$field] ?? null);
        }
        // V176: split check sudhu bodlano field shoho
        // subset e — na-bodlano legacy fragment jora
        // (title digit + body fragment) unrelated edit
        // atke dito, othocho V171 er kotha chilo bodlano
        // field thaklei dhorbe.
        $count = count($texts);
        for ($mask = 1; $mask < (1 << $count); $mask++) {
            $subset = [];
            $unchangedOnly = [];
            $hasChanged = false;
            for ($i = 0; $i < $count; $i++) {
                if ($mask & (1 << $i)) {
                    $subset[] = $texts[$i];
                    if ($changedFlags[$i]) {
                        $hasChanged = true;
                    } else {
                        $unchangedOnly[] = $texts[$i];
                    }
                }
            }
            // Bodlano field bad dileo split thakle seta
            // purono legacy jora, notun edit er dosh na.
            if ($hasChanged && count($subset) >= 2
                && \App\Support\ContactGuard::splitContains($subset)
                && ! \App\Support\ContactGuard::splitContains($unchangedOnly)) {
                return 'No phone or email here. Sales keeps buyer contact details.';
            }
        }

        return null;
    }

    /** V172: edit e cross-record check sudhu bodlano text
     *  field e — legacy fragment field resubmit holei
     *  unrelated edit atke jeto. Faka kora field bad. */
    private function changedTexts(
        array $merged, array $original, array $fields): array
    {
        $texts = [];
        foreach ($fields as $field) {
            if (trim((string) ($merged[$field] ?? ''))
                    !== trim((string) ($original[$field] ?? ''))
                && trim((string) ($merged[$field] ?? '')) !== '') {
                $texts[] = $merged[$field];
            }
        }

        return $texts;
    }

    /** V176: split-masked field edit input e faka ashe —
     *  onno record er fragment er sathe jora lege masked
     *  hole faka save e asol value muche jeto (shipment
     *  V143/V154 er motoi keep). Sudhu contact-like check
     *  e fragment dhora porto na. */
    private function maskedBlankKeep(?string $value,
        ?int $excludeNoteId = null, ?int $excludePartnerId = null): bool
    {
        return trim((string) $value) !== ''
            && (\App\Support\ContactGuard::contains($value)
                || $this->crossRecordSplit([$value],
                    $excludeNoteId, $excludePartnerId));
    }

    /** V150: fragment moto field kina — cross-record guard. */
    private function fragmentShaped(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if (str_contains($value, '@')
            || str_starts_with($value, '.')
            || str_ends_with($value, '.')
            || preg_match('/\p{L}/u', $value) !== 1) {
            return true;
        }

        // V151: glued fragment ("Mango01712") space-boundary
        // na thakay fragment-shaped hoto na, pair check skip
        // hoye half beriye jeto — 4+ digit run jekhanei thakuk.
        // V153: spelled digit half ("zero one seven one two")
        // literal digit nai bole fragment hoto na, pair check
        // skip hoye full spelled phone beriye jeto.
        return (mb_strlen($value) <= 24
                && preg_match('/\p{Nd}{4,}/u', $value) === 1)
            || \App\Support\ContactGuard::spelledDigitCount($value) >= 3;
    }

    /**
     * V150: notun note/partner ager visible note/partner er
     * field er sathe bhag kore phone/email banay kina (ek
     * note 01712, porer note 345678). Bounded: sesh 500
     * note + 500 partner er choto field, @/at ba mot 9+
     * digit prefilter, kompokkhe ekta fragment moto field —
     * sadharon note (Fair 2026 / 500 kg) atke jabe na.
     * Shared lock er bhitore dakte hobe (race na hoy).
     */
    private function crossRecordSplit(array $newTexts,
        ?int $excludeNoteId = null, ?int $excludePartnerId = null): bool
    {
        $newFields = [];
        foreach ($newTexts as $text) {
            $text = trim((string) $text);
            // V153: lomba field er fragment o check hobe,
            // puro field 80 cap e skip na.
            $candidates = mb_strlen($text) > 80
                ? \App\Support\ContactGuard::fragments($text)
                : [$text];
            foreach ($candidates as $candidate) {
                if ($candidate !== ''
                    && ! \App\Support\ContactGuard::contains($candidate)) {
                    $newFields[] = $candidate;
                }
            }
        }
        if ($newFields === []) {
            return false;
        }
        $existing = [];
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));
        foreach (BdNote::query()->tap($notFuture)
            // V172: edit e nijer row pool e thakle self-rename
            // (01712 -> 345678) nijer purono fragment ei atke
            // jeto; within-record check alada achei.
            ->when($excludeNoteId,
                fn ($q) => $q->whereKeyNot($excludeNoteId))
            ->orderByDesc('id')->limit(500)
            // V187: displayed legacy type/status pool e chilo na.
            ->get(['title', 'body', 'country', 'type', 'status']) as $note) {
            $existing[] = $note->title;
            $existing[] = $note->body;
            $existing[] = $note->country;
            $existing[] = $note->type;
            $existing[] = $note->status;
        }
        foreach (BdPartner::query()->tap($notFuture)
            ->when($excludePartnerId,
                fn ($q) => $q->whereKeyNot($excludePartnerId))
            ->orderByDesc('id')->limit(500)
            ->get(['name', 'country', 'contact_note', 'type', 'status']) as $partner) {
            $existing[] = $partner->name;
            $existing[] = $partner->country;
            $existing[] = $partner->contact_note;
            $existing[] = $partner->type;
            $existing[] = $partner->status;
        }
        // V151: pool sudhu note/partner chilo bole shipment
        // destination e 01712 thakle note e 345678 save hoto,
        // ek-i page e duita half-i dekha jeto. Shipment ar
        // quote er displayed field o pool e.
        if (Schema::hasTable('shipments')) {
            $columns = array_values(array_filter(
                // V187: displayed twin product_name + status
                // pool e chilo na.
                ['product', 'product_name', 'destination', 'country', 'origin', 'note', 'status'],
                fn ($c) => Schema::hasColumn('shipments', $c)));
            if ($columns !== []) {
                foreach (\App\Models\Shipment::query()->tap($notFuture)
                    ->orderByDesc('id')->limit(500)
                    ->get($columns) as $shipment) {
                    foreach ($columns as $column) {
                        $existing[] = $shipment->{$column};
                    }
                }
            }
        }
        if (Schema::hasTable('quote_requests')) {
            foreach (QuoteRequest::query()->tap($notFuture)
                ->orderByDesc('id')->limit(500)
                ->get(array_values(array_filter(
                    ['country', 'product_name', 'status', 'buyer_type'],
                    fn ($c) => Schema::hasColumn('quote_requests', $c)))) as $quote) {
                $existing[] = $quote->country;
                $existing[] = $quote->product_name;
                $existing[] = $quote->status ?? null;
                $existing[] = $quote->buyer_type ?? null;
            }
        }
        // V156: contact message er displayed field pool e
        // chilo na — country 01712 thakle note 345678 save
        // hoye ek page ei duita half dekha jeto. Target
        // country o ek-i page e dekhay.
        if (Schema::hasTable('contact_messages')) {
            foreach (\App\Models\ContactMessage::query()
                ->tap($notFuture)->orderByDesc('id')->limit(500)
                ->get(['country', 'products', 'subject', 'status']) as $contact) {
                $existing[] = $contact->country;
                $existing[] = $contact->products;
                $existing[] = $contact->subject;
                $existing[] = $contact->status;
            }
        }
        foreach (BdTarget::query()->tap($notFuture)
            ->orderByDesc('id')->limit(500)
            ->get(['country']) as $targetRow) {
            $existing[] = $targetRow->country;
        }
        // V164: tick/QC note pool e chilo na — tick note
        // 01712 thakle BD note e 345678 save hoye jora
        // lege jeto (Export cross pool e V153 thekei ache,
        // ulta dikta chilo na).
        if (Schema::hasTable('shipment_checks')) {
            foreach (\App\Models\ShipmentCheck::query()
                ->tap($notFuture)->whereNotNull('note')
                ->orderByDesc('id')->limit(500)
                ->pluck('note') as $tickNote) {
                $existing[] = $tickNote;
            }
        }
        if (Schema::hasTable('quality_checks')) {
            foreach (\App\Models\QualityCheck::query()
                ->tap($notFuture)->orderByDesc('id')->limit(500)
                ->get(['product', 'grade', 'note']) as $check) {
                $existing[] = $check->product;
                $existing[] = $check->grade;
                $existing[] = $check->note;
            }
        }
        // V185: QA title/reviewer naam ar QC/tick done-by
        // naam BD pool e chilo na (Export pool e V183 theke
        // ache) — Quality staffer er naam 01712 hole BD
        // note e 345678 save hoye jora lege jeto, naam
        // assign picker eo dekha jay.
        if (Schema::hasTable('qa_reviews')) {
            foreach (\App\Models\QaReview::query()->tap($notFuture)
                ->with(['task:id,title', 'reviewer:id,name'])
                ->orderByDesc('id')->limit(500)->get() as $review) {
                $existing[] = $review->task?->title;
                $existing[] = $review->reviewer?->name;
            }
        }
        if (Schema::hasTable('quality_checks')) {
            foreach (\App\Models\QualityCheck::query()
                ->with('checkedBy:id,name')
                ->orderByDesc('id')->limit(500)->get() as $check) {
                $existing[] = $check->checkedBy?->name;
            }
        }
        if (Schema::hasTable('shipment_checks')) {
            foreach (\App\Models\ShipmentCheck::query()
                ->with('doneBy:id,name')
                ->orderByDesc('id')->limit(500)->get() as $tick) {
                $existing[] = $tick->doneBy?->name;
            }
        }
        // V186: assign picker e sob active staff er naam
        // dekhay, kintu pool e sudhu QA/QC/tick naam chilo —
        // Sales staffer er naam 01712 hole BD note e 345678
        // save hoye jora lege jeto. Inactive/trashed quote
        // owner er naam o row te dekhay, pool e chilo na.
        // Active product er naam season calendar e dekhay,
        // setao pool e chilo na.
        foreach (User::query()
            // V210: 'sales_manager;' punctuation role exact
            // whereIn e porto na — mask pool theke naam
            // hariye contact fragment leak hoto.
            ->where(fn ($q) => $q->withNormalizedRoles(array_values(array_filter(
                    StaffRole::cases(),
                    fn (StaffRole $r) => $r !== StaffRole::Viewer)))
                ->orWhere('is_admin', true))
            ->where(fn ($q) => $q->whereNull('is_active')
                ->orWhere('is_active', true))
            ->orderBy('name')->limit(500)->pluck('name') as $pickerName) {
            $existing[] = $pickerName;
        }
        if (Schema::hasTable('quote_requests')
            && Schema::hasColumn('quote_requests', 'assigned_to')) {
            $ownerIds = QuoteRequest::query()->tap($notFuture)
                ->whereNotNull('assigned_to')
                ->orderByDesc('id')->limit(500)
                ->pluck('assigned_to')->unique();
            foreach (User::withTrashed()->whereIn('id', $ownerIds)
                ->pluck('name') as $ownerName) {
                $existing[] = $ownerName;
            }
        }
        if (Schema::hasTable('products')) {
            foreach (\App\Models\Product::query()
                ->where('is_active', true)
                ->orderBy('name')->limit(500)
                ->pluck('name') as $productName) {
                $existing[] = $productName;
            }
        }
        // V162: BD/OM ke assign kora task er title BD page ei
        // dekha jay, kintu pool e chilo na — task title 01712
        // thakle note e 345678 save hoye jora lege jeto.
        // Onno role er task title pool e na (BD page e nai).
        if (Schema::hasTable('tasks')) {
            foreach (Task::query()->tap($notFuture)
                ->whereHas('assignee', fn ($q) => $q->withNormalizedRoles([
                    StaffRole::BusinessDevelopment,
                    StaffRole::OperationManager,
                ]))
                ->orderByDesc('id')->limit(500)
                ->pluck('title') as $taskTitle) {
                $existing[] = $taskTitle;
            }
        }
        foreach ($newFields as $new) {
            $newDigits = \App\Support\ContactGuard::digitCount($new);
            $newAt = str_contains($new, '@')
                || preg_match('/\b(?:at|dot)\b/iu', $new) === 1;
            foreach ($existing as $oldRaw) {
                // V153: lomba existing field er fragment gulao.
                $oldCandidates = mb_strlen(trim((string) $oldRaw)) > 80
                    ? \App\Support\ContactGuard::fragments($oldRaw)
                    : [$oldRaw];
                foreach ($oldCandidates as $old) {
                $old = trim((string) $old);
                if ($old === ''
                    || (! $this->fragmentShaped($new)
                        && ! $this->fragmentShaped($old))
                    || \App\Support\ContactGuard::contains($old)) {
                    continue;
                }
                $oldAt = str_contains($old, '@')
                    || preg_match('/\b(?:at|dot)\b/iu', $old) === 1;
                if (! $newAt && ! $oldAt
                    && $newDigits + \App\Support\ContactGuard::digitCount($old) < 9) {
                    continue;
                }
                if (\App\Support\ContactGuard::splitContains([$new, $old])) {
                    return true;
                }
                }
            }
        }
        // V151: tin record e bhag (01712 / 345 save, tarpor
        // 678) pair e mile na bole sesh tukro save hoto.
        // Notun field + ager dui fragment, bounded pool.
        $pool = [];
        $poolCounts = [];
        foreach ($existing as $old) {
            $old = trim((string) $old);
            if ($old === '' || mb_strlen($old) > 30
                || \App\Support\ContactGuard::contains($old)
                || (! $this->fragmentShaped($old)
                    && preg_match('/^\S{1,30}$/u', $old) !== 1)) {
                continue;
            }
            // V185: ek-i tukro dui record e (345 + 345)
            // dedupe e ekta hoye jeto — notun 01712 triple
            // e dhora porto na. Proti lekha max 2 bar.
            $key = \App\Support\TextGuard::normKey($old);
            if (($poolCounts[$key] ?? 0) < 2) {
                $poolCounts[$key] = ($poolCounts[$key] ?? 0) + 1;
                $pool[] = $old;
            }
        }
        if (count($pool) > 40) {
            usort($pool, fn ($a, $b) =>
                (preg_match('/\d|@/', $b) === 1)
                    <=> (preg_match('/\d|@/', $a) === 1)
                ?: mb_strlen($a) <=> mb_strlen($b));
            $pool = array_slice($pool, 0, 40);
        }
        foreach ($newFields as $new) {
            $newDigits = \App\Support\ContactGuard::digitCount($new);
            $newAt = str_contains($new, '@')
                || preg_match('/\b(?:at|dot)\b/iu', $new) === 1;
            $poolCount = count($pool);
            for ($a = 0; $a < $poolCount; $a++) {
                for ($b = $a + 1; $b < $poolCount; $b++) {
                    $at = $newAt
                        || str_contains($pool[$a], '@')
                        || str_contains($pool[$b], '@')
                        || preg_match('/\b(?:at|dot)\b/iu',
                            $pool[$a].' '.$pool[$b]) === 1;
                    $digits = $newDigits
                        + \App\Support\ContactGuard::digitCount($pool[$a])
                        + \App\Support\ContactGuard::digitCount($pool[$b]);
                    if (! $at && $digits < 9) {
                        continue;
                    }
                    // Ager duita tukro nijei contact hole
                    // nirdosh notun lekha atke jeto — pair
                    // pass ei notun+ekta tukro dhora porbe.
                    if (\App\Support\ContactGuard::splitContains(
                        [$pool[$a], $pool[$b]])) {
                        continue;
                    }
                    if (\App\Support\ContactGuard::splitContains(
                        [$new, $pool[$a], $pool[$b]])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** V118: sudhu unique violation-i already-saved hote pare. */
    private function isUniqueViolation(\Illuminate\Database\QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        // MySQL 1062; sqlite 19 (extended 2067/1555 o).
        return $sqlState === '23000'
            || in_array($driverCode, [1062, 19, 2067, 1555], true);
    }

    public function storeNote(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'type' => ['required', Rule::in(array_keys(BdNote::TYPES))],
            // V159: single-line field e CRLF/control dhukto.
            'title' => ['required', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            // V120: invisible-only body/country purono lekha
            // muche dito; faka (null) clear ekhono cholbe.
            'body' => ['nullable', 'string', 'max:3000', \App\Support\TextGuard::visible()],
            'country' => ['nullable', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'event_date' => ['nullable', DateInput::day()],
            'status' => ['nullable', Rule::in(BdNote::STATUSES)],
        ]);
        // TrimStrings skipped for this route (bootstrap/app.php)
        // so visible() sees invisible-only body; trim now.
        $validated = \App\Support\TextGuard::trimValidated($validated);
        // V90: title/country teo contact rakha jeto, ekhon sob field.
        if ($error = $this->contactDetailError(
            $validated['title'], $validated['body'] ?? null,
            $validated['country'] ?? null)) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V111: event date 2000/2037 typo calendar e hariye jeto.
        if (! empty($validated['event_date'])
            && ($validated['event_date'] < now('Asia/Dhaka')->subYear()->toDateString()
                || $validated['event_date'] > now('Asia/Dhaka')->addYears(2)->toDateString())) {
            return back()->withInput()->with('bd_error', 'Check the event date.');
        }
        // V118: actor row lock kore duplicate check + create.
        // V119: duplicate check global, tai shared lock row —
        // duijon BD ek sathe ek-i note banate parto.
        return DB::transaction(function () use ($request, $validated) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        // V150: ager note/partner er sathe bhag kora contact.
        if ($this->crossRecordSplit([
            $validated['title'], $validated['body'] ?? null,
            $validated['country'] ?? null])) {
            return back()->withInput()->with('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        // V93: double submit e ek-i note duibar save hoto.
        // V97: country alada hole same title/date legit (UK sample
        // ar Malaysia sample) — age reject hoto.
        // V197: title punctuation variant-o duplicate (body normKey-i).
        $titleKey = \App\Support\TextGuard::nameKey($validated['title']);
        $countryKey = $this->countryKey($validated['country'] ?? null); // V166 alias
        // V112: body alada hole legit second note (same title/
        // date) reject hoto; done/closed note abar add kora
        // jeto na. Identical open note-i duplicate.
        $norm = fn ($v) => \App\Support\TextGuard::normKey($v);
        // V115: duplicate check per-creator chilo — duijon BD
        // ek-i embassy/sample note duibar save korto.
        // V123: done/closed status e create korle duplicate
        // check terminal row bad dito — double submit e ek-i
        // done note duibar banto. Notun status terminal hole
        // hubhu same-terminal row duplicate; open create
        // terminal er pore ager motoi cholbe (V112).
        $newStatus = $validated['status'] ?? 'open';
        // V143: legacy 'Market'/' market ' type exact match e
        // porto na — duplicate note save hoye jeto.
        $duplicateNotes = BdNote::whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?',
            [\App\Support\TextGuard::statusKey($validated['type'])])
            // V129: future note ajker create atkato, list e dekha jeto na.
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->when($validated['event_date'] ?? null,
                fn ($q, $d) => $q->whereDate('event_date', $d),
                fn ($q) => $q->whereNull('event_date'))
            ->orderBy('id')->get()
            ->filter(fn ($n) => \App\Support\TextGuard::nameKey($n->title) === $titleKey
                && $norm($n->body) === $norm($validated['body'] ?? '')
                // V131: legacy 'Done' terminal dhora hoto na.
                // V133: 'received' sample terminal — abar same sample deya jabe.
                && (! in_array(\App\Support\TextGuard::statusKey((string) $n->status), ['done', 'closed', 'received'], true)
                    || \App\Support\TextGuard::statusKey((string) $n->status) === $newStatus));
        // V165: country faka rekhe save kora note pore country
        // shoho abar dile (ba ulta) duplicate note banto.
        // Exact country match age; na thakle ekmatro
        // faka-country twin-i duplicate (ekadhik hole guess na).
        $exactNotes = $duplicateNotes->filter(
            fn ($n) => $this->countryKey($n->country) === $countryKey);
        if ($exactNotes->isNotEmpty()) {
            $duplicateNotes = $exactNotes;
        } else {
            $wildcardNotes = $duplicateNotes->filter(fn ($n) =>
                $norm($n->country) === '' || $countryKey === '');
            // V172: country faka, faka-country twin-o nai,
            // kintu ekadhik desh/row match kore — guess kore
            // notun faka-country note banano hoto, status
            // split hoto. V171 type er moto country chaibe.
            if ($countryKey === '' && $wildcardNotes->count() > 1) {
                return back()->withInput()->with('bd_error',
                    'More than one saved note matches. Pick the country, then save again.');
            }
            $duplicateNotes = $wildcardNotes->count() === 1
                ? $wildcardNotes : collect();
        }
        // V164: done + open twin thakle unordered first()
        // done tai dhore "already saved" bolto, open note
        // re-add e done hoto na. Status bodol apply kora
        // jay emon nijer/OM row age, tarpor nijer/OM row.
        $duplicateNote = $duplicateNotes->first(fn ($n) =>
                ((! empty($validated['status'])
                    && $validated['status'] !== \App\Support\TextGuard::statusKey(
                        (string) $n->status))
                    // V165: faka country fill-o bodol.
                    || ($norm($n->country) === ''
                        && $countryKey !== ''))
                && $this->canEdit($request, $n->created_by))
            ?? $duplicateNotes->first(
                fn ($n) => $this->canEdit($request, $n->created_by))
            ?? $duplicateNotes->first();
        if ($duplicateNote) {
            // V159: re-add e status bodol (open -> done)
            // hariye jeto, cap er baire note er status
            // form o nai. Owner/OM hole status apply.
            // V165: faka country-o re-add e fill hobe.
            $noteChanges = [];
            if (! empty($validated['status'])
                && $validated['status'] !== \App\Support\TextGuard::statusKey(
                    (string) $duplicateNote->status)) {
                $noteChanges['status'] = $validated['status'];
            }
            if ($norm($duplicateNote->country) === ''
                && $countryKey !== '') {
                $noteChanges['country'] = $validated['country'];
            }
            if ($noteChanges !== []
                && $this->canEdit($request,
                    $duplicateNote->created_by)) {
                $beforeNote = $duplicateNote->only(
                    ['status', 'country', 'created_by']);
                // V167: orphan note re-add update e actor adopt.
                $duplicateNote->update($this->adoptIfOrphan(
                    $request, $noteChanges,
                    $duplicateNote->created_by));
                Audit::log('bd.note_status_updated', $duplicateNote,
                    before: $beforeNote,
                    after: $duplicateNote->only(
                        ['status', 'country', 'created_by']),
                    actor: $request->user());

                return back()->with('bd_status', 'Note updated.')
                    ->with('bd_note_saved', true);
            }
            // V155: note agei save — draft-clear flag na dile
            // saved note draft theke abar form e fire asto.
            return back()
                ->with('bd_error', 'This note is already saved.')
                ->with('bd_note_saved', true);
        }
        $note = BdNote::create([
            ...$validated,
            'status' => $validated['status'] ?? 'open',
            'created_by' => $request->user()->id,
        ]);
        Audit::log('bd.note_created', $note, after: ['type' => $note->type], actor: $request->user());

        return back()->with('bd_status', $note->typeLabel().' saved.')
            ->with('bd_note_saved', true);
        });
    }

    // V99: note status (sample planned->sent->received) bodlanor
    // kono path chilo na; duplicate guard e re-save o badha dito,
    // delete+recreate chara tracker egoto na. Owner/OM sudhu.
    public function updateNoteStatus(Request $request, BdNote $note): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        // V118: locked row te owner/stale check abar.
        // V120: create er shared lock age — reopen duplicate
        // check er sathe create race e duita open duplicate hoto.
        return DB::transaction(function () use ($request, $note) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        $note = BdNote::query()->whereKey($note->id)
            ->lockForUpdate()->first();
        // V156: concurrent delete e raw 404 asto.
        if (! $note) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        // V167: orphan note onno BD-o bodlate parbe.
        if (! $this->canEdit($request, $note->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this note.');
        }
        if ($this->futureRow($note)) {
            return back()->with('bd_error',
                'This item is not available yet.');
        }
        $validated = $request->validate([
            // V112: legacy current status unchanged pathano cholbe (no-op).
            // V119: legacy status ekhon token e ashe (raw na).
            // V188: blank legacy status preselect submit hole
            // generic validation error asto — friendly bolo.
            'status' => ['nullable', Rule::in([...BdNote::STATUSES, $note->status,
                \App\Support\ContactGuard::statusToken($note->status, BdNote::STATUSES)])],
            'expected_status' => ['nullable', 'string', 'max:80'],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        if (empty($validated['status'])) {
            return back()->with('bd_error', 'Pick a status first.');
        }
        if (\App\Support\ContactGuard::statusMatches(
            $validated['status'], $note->status, BdNote::STATUSES)) {
            $validated['status'] = $note->status;
        }
        // V126: double-submit e desired status already save —
        // stale error er age same-status success.
        if ($validated['status'] === $note->status) {
            return back()->with('bd_status', 'Note already '.ucfirst((string) \App\Support\ContactGuard::mask($note->status)).'.');
        }
        // V112: stale tab theke save korle notun status chupchap
        // overwrite hoto. Form render er status mile na gele na.
        if (! empty($validated['expected_status'])
            && $validated['expected_status'] !== $note->status
            && ! \App\Support\ContactGuard::statusMatches(
                $validated['expected_status'], $note->status, BdNote::STATUSES)) {
            return back()->with('bd_error', 'This note changed. Refresh the page, then save again.');
        }
        // V115: same status re-save e false audit na.
        if ($validated['status'] === $note->status) {
            return back()->with('bd_status', 'Note already '.ucfirst((string) \App\Support\ContactGuard::mask($note->status)).'.');
        }
        // V120: status ghure abar ager jaygay ele (ABA) stale
        // form expected_status mile jeto. Stamp na mille na;
        // stamp na pathale purono form ager motoi cholbe.
        // V140: faka stamp + row te stamp ache holeo stale
        // (same-status success uporei hoye geche).
        if ($this->staleStamp($validated, $note->updated_at)) {
            return back()->with('bd_error', 'Changed in another tab. Refresh the page.');
        }
        // V120: done/closed note reopen e create er duplicate
        // guard bypass hoto (partner reopen er motoi check).
        // V131: legacy 'Done' reopen duplicate guard bypass korto.
        if (in_array(\App\Support\TextGuard::statusKey((string) $note->status), ['done', 'closed', 'received'], true)
            && ! in_array($validated['status'], ['done', 'closed', 'received'], true)) {
            $norm = fn ($v) => \App\Support\TextGuard::normKey($v);
            // V143: reopen eo legacy type casing miliye dekho.
            $duplicate = BdNote::whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?',
                [\App\Support\TextGuard::statusKey((string) $note->type)])
                // V130: future note reopen atkato (create e V129 bad chilo).
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->when($note->event_date,
                    fn ($q, $d) => $q->whereDate('event_date', $d),
                    fn ($q) => $q->whereNull('event_date'))
                ->get()
                ->contains(fn ($n) => $n->id !== $note->id
                    && \App\Support\TextGuard::nameKey($n->title) === \App\Support\TextGuard::nameKey($note->title)
                    // V165: faka-country twin reopen eo duplicate.
                    && ($this->countryKey($n->country) === $this->countryKey($note->country)
                        || $norm($n->country) === ''
                        || $norm($note->country) === '')
                    && $norm($n->body) === $norm($note->body)
                    && ! in_array(\App\Support\TextGuard::statusKey((string) $n->status), ['done', 'closed', 'received'], true));
            if ($duplicate) {
                return back()->withInput()
                    ->with('bd_error', 'This note is already saved.');
            }
        }
        $before = $note->status;
        $beforeCreator = $note->created_by;
        // V167: orphan hole actor adopt (audit e created_by).
        $note->update($this->adoptIfOrphan($request,
            ['status' => $validated['status']], $note->created_by));
        Audit::log('bd.note_status', $note,
            before: ['status' => $before, 'created_by' => $beforeCreator],
            after: ['status' => $note->status, 'created_by' => $note->created_by],
            actor: $request->user());

        return back()->with('bd_status', 'Note: '.ucfirst((string) \App\Support\ContactGuard::mask($note->status)).'.');
        });
    }


    /**
     * V168: note edit — country bhul / meeting reschedule /
     * body typo age delete+recreate lagto, na hole duplicate
     * note e status split hoto. Faka field = purono tai.
     */
    public function updateNote(Request $request, BdNote $note): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }

        return DB::transaction(function () use ($request, $note) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        $note = BdNote::query()->whereKey($note->id)
            ->lockForUpdate()->first();
        if (! $note) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        if (! $this->canEdit($request, $note->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this note.');
        }
        if ($this->futureRow($note)) {
            return back()->with('bd_error',
                'This item is not available yet.');
        }
        // V175: page legacy value hubhu prefill kore —
        // multiline/symbol-only/invisible/lomba purono
        // title/body/country rekhe onno field edit korte
        // gelei validation e atke jeto (shipment V174 er
        // motoi). Hubhu ek-i value te rule relax, pore
        // field bad diye keep; bodlano value te full rule.
        $sameNote = fn (string $field) => is_string(
            $request->input($field))
            && $request->input($field) === $note->{$field};
        $noteRules = fn (string $field, array $rules) =>
            $sameNote($field) ? [] : $rules;
        $validated = $request->validate([
            'title' => ['nullable', 'string',
                'max:'.($sameNote('title') ? 10000 : 180),
                ...$noteRules('title', [\App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()])],
            'body' => ['nullable', 'string',
                'max:'.($sameNote('body') ? 20000 : 3000),
                ...$noteRules('body', [\App\Support\TextGuard::visible()])],
            'country' => ['nullable', 'string',
                'max:'.($sameNote('country') ? 10000 : 100),
                ...$noteRules('country', [\App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()])],
            // V175: legacy event_date (1999/2040) hubhu
            // unchanged eleo day() e atke jeto.
            'event_date' => ['nullable', DateInput::dayOrSame(
                $note->event_date?->toDateString())],
            // V180: bhul type e note save hole edit e type
            // bodlano jeto na. Faka = ager type thakbe,
            // legacy type hubhu eleo cholbe.
            'type' => ['nullable', 'string',
                Rule::in([...array_keys(BdNote::TYPES),
                    (string) $note->type])],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        $validated = \App\Support\TextGuard::trimValidated($validated);
        // V175: hubhu purono value field bad — trim e
        // invisible-only null hoye clear hoto na, purono
        // value-i thakbe.
        foreach (['title', 'body', 'country'] as $field) {
            if ($sameNote($field)) {
                unset($validated[$field]);
            }
        }
        // V176: split-masked body/country faka input e
        // ashe — keep map stale/clear duita check ei.
        $noteMaskedKeep = [];
        foreach (['body', 'country'] as $field) {
            $noteMaskedKeep[$field] = array_key_exists($field, $validated)
                && trim((string) ($validated[$field] ?? '')) === ''
                && $this->maskedBlankKeep($note->{$field}, $note->id);
        }
        // V169: double-click e dwitiyo submit false stale
        // error dito — pathano value-i current hole
        // already-saved success (assignQuote V112 pattern).
        if ($this->staleStamp($validated, $note->updated_at)) {
            $normKey = fn ($v) => \App\Support\TextGuard::normKey($v);
            $already = true;
            foreach (['title', 'body', 'country'] as $field) {
                if (array_key_exists($field, $validated)
                    && trim((string) ($validated[$field] ?? '')) !== ''
                    && $normKey($validated[$field])
                        !== $normKey($note->{$field})) {
                    $already = false;
                }
            }
            if (array_key_exists('event_date', $validated)
                && trim((string) ($validated['event_date'] ?? '')) !== ''
                && $validated['event_date']
                    !== $note->event_date?->toDateString()) {
                $already = false;
            }
            if (! empty($validated['type'] ?? null)
                && $validated['type'] !== $note->type) {
                $already = false;
            }
            foreach (['body', 'country', 'event_date'] as $field) {
                if (array_key_exists($field, $validated)
                    && trim((string) ($validated[$field] ?? '')) === ''
                    && trim((string) ($note->{$field} ?? '')) !== ''
                    && ! ($noteMaskedKeep[$field] ?? false)
                    && ! \App\Support\ContactGuard::contains(
                        (string) ($note->{$field} ?? ''))) {
                    $already = false;
                }
            }
            if ($already) {
                return back()->with('bd_status', 'Note already saved.');
            }

            return back()->with('bd_error', 'Changed in another tab. Refresh the page.');
        }
        $changes = [];
        foreach (['title', 'body', 'country', 'event_date'] as $field) {
            $value = $validated[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $changes[$field] = trim($value);
            }
        }
        // V169: prefilled body/country/event_date faka kore
        // save dile sotti muchbe (cancelled meeting er date
        // o). Masked-blank (contact-like purono value) faka
        // ele keep — unrelated edit e muche jabe na.
        // V176: split-masked fragment-o ek-i keep.
        foreach (['body', 'country', 'event_date'] as $field) {
            if (array_key_exists($field, $validated)
                && trim((string) ($validated[$field] ?? '')) === ''
                && ! ($noteMaskedKeep[$field] ?? false)
                && ! \App\Support\ContactGuard::contains(
                    (string) ($note->{$field} ?? ''))) {
                $changes[$field] = null;
            }
        }
        // V171: hubhu purono event_date (range er baire geleo)
        // resubmit hole change na — body/title edit cholbe.
        if (($changes['event_date'] ?? null)
            === $note->event_date?->toDateString()) {
            unset($changes['event_date']);
        }
        if (! empty($validated['type'] ?? null)
            && $validated['type'] !== $note->type) {
            $changes['type'] = $validated['type'];
        }
        $merged = array_merge([
            'title' => $note->title, 'body' => $note->body,
            'country' => $note->country,
            'event_date' => $note->event_date?->toDateString(),
            'type' => $note->type,
        ], $changes);
        if ($error = $this->contactDetailErrorChanged($merged, [
            'title' => $note->title, 'body' => $note->body,
            'country' => $note->country,
        ], ['title', 'body', 'country'])) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V172: edit diyeo cross-record split hoto (create e
        // check chilo, edit e sudhu within-record). Sudhu
        // bodlano field, nijer row pool er baire.
        if ($this->crossRecordSplit($this->changedTexts($merged, [
            'title' => $note->title, 'body' => $note->body,
            'country' => $note->country,
        ], ['title', 'body', 'country']), $note->id)) {
            return back()->withInput()->with('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        if (! empty($changes['event_date'])
            && ($changes['event_date'] < now('Asia/Dhaka')->subYear()->toDateString()
                || $changes['event_date'] > now('Asia/Dhaka')->addYears(2)->toDateString())) {
            return back()->withInput()->with('bd_error', 'Check the event date.');
        }
        // Edit diye hubhu ek-i open note banano jabe na
        // (create er duplicate guard er motoi).
        // V172: identity (title/body/country/date) na bodlale
        // twin thakleo edit atke jeto — dead-end. Nijer note
        // terminal (done/closed/received) hole partner closed
        // er motoi chhar; reopen guard tokhon-o atkabe.
        $norm = fn ($v) => \App\Support\TextGuard::normKey($v);
        $identitySame = ($merged['type'] ?? null) === $note->type
            && \App\Support\TextGuard::nameKey($merged['title']) === \App\Support\TextGuard::nameKey($note->title)
            && $norm($merged['body']) === $norm($note->body)
            && $this->countryKey($merged['country'])
                === $this->countryKey($note->country)
            && ($merged['event_date'] ?? null)
                === $note->event_date?->toDateString();
        $selfTerminal = in_array(\App\Support\TextGuard::statusKey((string) $note->status),
            ['done', 'closed', 'received'], true);
        $duplicate = ! $identitySame && ! $selfTerminal
            && BdNote::whereRaw(\App\Support\TextGuard::sqlStatusKey('type').' = ?',
                [\App\Support\TextGuard::statusKey((string) ($merged['type'] ?? $note->type))])
            ->whereKeyNot($note->id)
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->when($merged['event_date'],
                fn ($q, $d) => $q->whereDate('event_date', $d),
                fn ($q) => $q->whereNull('event_date'))
            ->get()
            ->contains(fn ($n) => \App\Support\TextGuard::nameKey($n->title) === \App\Support\TextGuard::nameKey($merged['title'])
                && $norm($n->body) === $norm($merged['body'])
                // V176: create/reopen er motoi faka country
                // wildcard — edit e country muche ba faka-
                // country twin er naam niye duplicate hoto.
                && ($this->countryKey($n->country)
                        === $this->countryKey($merged['country'])
                    || $norm($n->country) === ''
                    || $norm($merged['country']) === '')
                && ! in_array(\App\Support\TextGuard::statusKey((string) $n->status),
                    ['done', 'closed', 'received'], true));
        if ($duplicate) {
            return back()->withInput()
                ->with('bd_error', 'This note is already saved.');
        }
        // V170: legacy contact clean korar edit audit e raw
        // phone/email rekhe dito — delete audit er motoi mask.
        $maskNote = fn (array $row) => array_merge($row, [
            'type' => \App\Support\ContactGuard::mask($row['type'] ?? null),
            'title' => \App\Support\ContactGuard::mask($row['title'] ?? null),
            'body' => \App\Support\ContactGuard::maskText($row['body'] ?? null),
            'country' => \App\Support\ContactGuard::mask($row['country'] ?? null),
        ]);
        $before = $maskNote($note->only(['type', 'title', 'body', 'country',
            'event_date', 'created_by']));
        $note->update($this->adoptIfOrphan($request, $changes,
            $note->created_by));
        if ($note->wasChanged()) {
            Audit::log('bd.note_updated', $note,
                before: $before,
                after: $maskNote($note->only(['type', 'title', 'body', 'country',
                    'event_date', 'created_by'])),
                actor: $request->user());
        }

        return back()->with('bd_status', 'Note updated.');
        });
    }

    public function deleteNote(Request $request, BdNote $note): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        // V118: locked row te owner/stale check abar — edit er
        // sathe race e notun edit shoho delete hoye jeto.
        return DB::transaction(function () use ($request, $note) {
        // V156: create er shared lock — delete/create
        // race e already-saved bole draft muche jeto.
        User::query()->orderBy('id')->lockForUpdate()->first();
        $note = BdNote::query()->whereKey($note->id)
            ->lockForUpdate()->first();
        // V156: concurrent delete e raw 404 asto.
        if (! $note) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        if (! $this->canDelete($request, $note->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
        }
        if ($this->futureRow($note)) {
            return back()->with('bd_error',
                'This item is not available yet.');
        }
        if ($this->staleDelete($request, $note->updated_at)) {
            return back()->with('bd_error', 'This note changed. Refresh the page, then delete again.');
        }
        // V122: delete audit e snapshot — na hole ki delete
        // holo pore bojhai jeto na.
        Audit::log('bd.note_deleted', $note, before: [
            'type' => \App\Support\ContactGuard::mask($note->type),
            'title' => \App\Support\ContactGuard::maskText($note->title),
            'country' => \App\Support\ContactGuard::mask($note->country),
            'status' => $note->status,
            'event_date' => $note->event_date?->toDateString(),
            // V128: body-i asol note — audit e na thakle
            // bhul delete e chirodin hariye jeto.
            'body' => \App\Support\ContactGuard::maskText($note->body),
        ], actor: $request->user());
        $note->delete();

        return back()->with('bd_status', 'Deleted.');
        });
    }

    public function storePartner(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            // V120: invisible-only country/note save hoto.
            'country' => ['nullable', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'type' => ['nullable', Rule::in(BdPartner::TYPES)],
            'status' => ['nullable', Rule::in(BdPartner::STATUSES)],
            // V162: symbol-only note (---) asol note muche dito.
            'contact_note' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()], // V160
        ]);
        // V163: TrimStrings skipped for this route
        // (bootstrap/app.php) so visible() sees invisible-only
        // country/note; trim now.
        $validated = \App\Support\TextGuard::trimValidated($validated);
        if ($error = $this->contactDetailError(
            $validated['name'], $validated['country'] ?? null,
            $validated['contact_note'] ?? null)) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V119: note er motoi shared lock (cross-actor race).
        return DB::transaction(function () use ($request, $validated) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        // V150: ager note/partner er sathe bhag kora contact.
        if ($this->crossRecordSplit([
            $validated['name'], $validated['country'] ?? null,
            $validated['contact_note'] ?? null])) {
            return back()->withInput()->with('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        // V93: double submit e ek-i partner duibar save hoto,
        // list/status split hoto.
        // V102: closed lead abar add kora jabe (notun kore
        // jogajog hole); active duplicate ekhono badha.
        $key = fn ($v) => \App\Support\TextGuard::normKey($v);
        // V112: same company importer + distributor duitai hote
        // pare — type alada (duitai set) hole duplicate na.
        // V123: closed status e create korle closed row bad
        // dito — double submit e ek-i closed partner duibar
        // banto. Notun status closed hole closed row-o
        // duplicate; open create closed er pore cholbe (V102).
        $newStatus = $validated['status'] ?? 'lead';
        $duplicate = BdPartner::all()
            ->reject(fn ($p) => ($p->created_at && $p->created_at->gt(now()))
                || (\App\Support\TextGuard::statusKey((string) $p->status) === 'closed' && $newStatus !== 'closed')) // V133 legacy 'Closed'
            // V192: "Fresh Foods Ltd." / "Fresh Foods Ltd"
            // punctuation variant duplicate save hoto.
            ->filter(fn ($p) => \App\Support\TextGuard::nameKey($p->name)
                    === \App\Support\TextGuard::nameKey($validated['name'])
                // V143: legacy 'Importer' type exact match e
                // porto na — duplicate partner save hoye jeto.
                && (\App\Support\TextGuard::statusKey((string) $p->type) === ''
                    || trim((string) ($validated['type'] ?? '')) === ''
                    || \App\Support\TextGuard::statusKey((string) $p->type)
                        === \App\Support\TextGuard::statusKey((string) $validated['type'])));
        // V165: country faka rekhe save kora partner pore
        // country shoho abar dile (ba ulta) duplicate partner
        // banto, list/status split hoto. Exact country match
        // age; na thakle ekmatro faka-country twin-i duplicate.
        $exactPartners = $duplicate->filter(fn ($p) =>
            $this->countryKey($p->country)
                === $this->countryKey($validated['country'] ?? '')); // V166 alias
        if ($exactPartners->isNotEmpty()) {
            $duplicate = $exactPartners;
        } else {
            $wildcardPartners = $duplicate->filter(fn ($p) =>
                $key($p->country) === ''
                || $key($validated['country'] ?? '') === '');
            // V172: note er motoi — country faka, faka-country
            // twin nai, ekadhik desh/row match (UK + Malaysia)
            // hole notun faka partner na baniye country chaibe.
            if ($key($validated['country'] ?? '') === ''
                && $wildcardPartners->count() > 1) {
                return back()->withInput()->with('bd_error',
                    'More than one saved partner matches. Pick the country, then save again.');
            }
            $duplicate = $wildcardPartners->count() === 1
                ? $wildcardPartners : collect();
        }
        // V171: type faka rekhe re-add, kintu ek-i naam/country
        // te importer+distributor duitai ache — prothom tai
        // close/note hoye jeto. Type chaibe, kichu bodlabe na.
        if (trim((string) ($validated['type'] ?? '')) === ''
            && $duplicate->map(fn ($p) => \App\Support\TextGuard::statusKey((string) $p->type))
                ->filter()->unique()->count() > 1) {
            return back()->withInput()->with('bd_error',
                'Same partner name has more than one type. Pick the type, then save again.');
        }
        // V177: type diye re-add, exact-type twin o ache,
        // faka-type twin o ache — faka ta age pore type
        // fill hoye exact duplicate banto. Exact-type
        // twin-i duplicate, faka twin e haat na.
        if (trim((string) ($validated['type'] ?? '')) !== '') {
            $exactTypePartners = $duplicate->filter(fn ($p) =>
                \App\Support\TextGuard::statusKey((string) $p->type)
                    === \App\Support\TextGuard::statusKey((string) $validated['type']));
            if ($exactTypePartners->isNotEmpty()) {
                $duplicate = $exactTypePartners;
            }
        }
        // Legacy duplicate ekadhik hole nijer/OM-access row-tai
        // age — onner row diye note update atke jabe na.
        // V164: closed + active twin thakle closed tai age
        // pore re-add "already saved" bolto, active partner
        // close/note update hoto na. Bodol apply kora jay
        // emon nijer/OM row age.
        $duplicate = $duplicate->sortBy('id')->first(fn ($p) =>
                $this->canEdit($request, $p->created_by)
                && ((trim((string) ($validated['contact_note'] ?? '')) !== ''
                        && trim((string) $validated['contact_note'])
                            !== trim((string) $p->contact_note))
                    || (! empty($validated['status'])
                        && $validated['status'] !== \App\Support\TextGuard::statusKey(
                            (string) $p->status))
                    || (\App\Support\TextGuard::statusKey((string) $p->type) === ''
                        && ! empty($validated['type']))
                    // V165: faka country fill-o bodol.
                    || ($key($p->country) === ''
                        && $key($validated['country'] ?? '') !== '')))
            ?? $duplicate->sortBy('id')->first(
                fn ($p) => $this->canEdit($request, $p->created_by))
            ?? $duplicate->sortBy('id')->first();
        if ($duplicate) {
            // V158: re-add e notun contact_note dile note hariye
            // jeto. Owner/OM/admin hole note update + audit,
            // onno BD hole ager error-i (onner note bodlabe na).
            // Faka note diye purono note muchbe na.
            $newNote = trim((string) ($validated['contact_note'] ?? ''));
            // V159: re-add e status bodol chupchap
            // hariye jeto; cap er baire partner er status
            // form o nai, re-add-i ekmatro poth. Owner/OM
            // hole note er sathe status o apply.
            $changes = [];
            if ($newNote !== ''
                && $newNote !== trim((string) $duplicate->contact_note)) {
                $changes['contact_note'] = $newNote;
            }
            if (! empty($validated['status'])
                && $validated['status']
                    !== \App\Support\TextGuard::statusKey((string) $duplicate->status)) {
                $changes['status'] = $validated['status'];
            }
            // V162: faka type wala partner re-add e notun
            // type dile hariye jeto — faka thaklei bosbe.
            // Alada (non-empty) type legit second partner
            // hote pare (V112), duplicate-i na, bodol na.
            if (\App\Support\TextGuard::statusKey((string) $duplicate->type) === ''
                && ! empty($validated['type'])) {
                $changes['type'] = $validated['type'];
            }
            // V165: faka country wala partner re-add e country
            // dile hariye jeto — faka thaklei bosbe.
            if ($key($duplicate->country) === ''
                && $key($validated['country'] ?? '') !== '') {
                $changes['country'] = $validated['country'];
            }
            if ($changes !== []
                && $this->canEdit($request, $duplicate->created_by)) {
                $before = $duplicate->only(
                    ['contact_note', 'status', 'type', 'country', 'created_by']);
                // V167: orphan partner re-add update e actor adopt.
                $duplicate->update($this->adoptIfOrphan(
                    $request, $changes, $duplicate->created_by));
                Audit::log('bd.partner_note_updated', $duplicate,
                    before: ['contact_note' => \App\Support\ContactGuard::maskText($before['contact_note'] ?? null),
                        'status' => $before['status'] ?? null,
                        'type' => $before['type'] ?? null,
                        'country' => \App\Support\ContactGuard::mask($before['country'] ?? null),
                        'created_by' => $before['created_by'] ?? null],
                    after: ['contact_note' => \App\Support\ContactGuard::maskText($duplicate->contact_note),
                        'status' => $duplicate->status,
                        'type' => $duplicate->type,
                        'country' => \App\Support\ContactGuard::mask($duplicate->country),
                        'created_by' => $duplicate->created_by],
                    actor: $request->user());

                return back()->with('bd_status',
                    array_keys($changes) === ['contact_note']
                        ? 'Partner note updated.' : 'Partner updated.');
            }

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
        });
    }

    public function updatePartnerStatus(Request $request, BdPartner $partner): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        // V118: locked row te owner/stale/duplicate check abar.
        // V120: create er shared lock age — reopen duplicate
        // check er sathe create race e duita active duplicate hoto.
        return DB::transaction(function () use ($request, $partner) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        $partner = BdPartner::query()->whereKey($partner->id)
            ->lockForUpdate()->first();
        // V156: concurrent delete e raw 404 asto.
        if (! $partner) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        // V100: note status/delete e owner rule chilo, partner
        // status e chilo na — jekono BD onner partner close/
        // reopen korte parto.
        // V167: orphan partner onno BD-o bodlate parbe.
        if (! $this->canEdit($request, $partner->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this partner.');
        }
        if ($this->futureRow($partner)) {
            return back()->with('bd_error',
                'This item is not available yet.');
        }
        $validated = $request->validate([
            'status' => ['nullable', Rule::in([...BdPartner::STATUSES, $partner->status,
                \App\Support\ContactGuard::statusToken($partner->status, BdPartner::STATUSES)])],
            'expected_status' => ['nullable', 'string', 'max:80'],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        if (empty($validated['status'])) {
            return back()->with('bd_error', 'Pick a status first.');
        }
        if (\App\Support\ContactGuard::statusMatches(
            $validated['status'], $partner->status, BdPartner::STATUSES)) {
            $validated['status'] = $partner->status;
        }
        // V126: double-submit e desired status already save —
        // stale error er age same-status success.
        if ($validated['status'] === $partner->status) {
            return back()->with('bd_status', 'Partner already '.ucfirst((string) \App\Support\ContactGuard::mask($partner->status)).'.');
        }
        // V112: stale tab overwrite guard (note er motoi).
        if (! empty($validated['expected_status'])
            && $validated['expected_status'] !== $partner->status
            && ! \App\Support\ContactGuard::statusMatches(
                $validated['expected_status'], $partner->status, BdPartner::STATUSES)) {
            return back()->with('bd_error', 'This partner changed. Refresh the page, then save again.');
        }
        // V116: same status re-save e false audit na (note er motoi).
        if ($validated['status'] === $partner->status) {
            return back()->with('bd_status', 'Partner already '.ucfirst((string) \App\Support\ContactGuard::mask($partner->status)).'.');
        }
        // V120: ABA stale form (note er motoi stamp check).
        // V140: faka stamp o stale (same-status uporei).
        if ($this->staleStamp($validated, $partner->updated_at)) {
            return back()->with('bd_error', 'Changed in another tab. Refresh the page.');
        }
        // Closed partner abar khulle create er duplicate guard
        // bypass hoto: closed thaka obosthay same name/country
        // notun kore add hoye thakle, puronota reopen korlei
        // duita active duplicate hoye jeto.
        // V131: legacy 'Closed' partner reopen o guard bypass.
        if (\App\Support\TextGuard::statusKey((string) $partner->status) === 'closed'
            && $validated['status'] !== 'closed') {
            $key = fn ($v) => \App\Support\TextGuard::normKey($v);
            // V193: reopen eo create er motoi nameKey.
            $duplicate = BdPartner::all()
                // V130: future partner reopen atkato.
                ->reject(fn ($p) => $p->id === $partner->id
                    || \App\Support\TextGuard::statusKey((string) $p->status) === 'closed'
                    || ($p->created_at && $p->created_at->gt(now())))
                ->contains(fn ($p) => \App\Support\TextGuard::nameKey($p->name)
                        === \App\Support\TextGuard::nameKey($partner->name)
                    // V165: faka-country twin reopen eo duplicate.
                    && ($this->countryKey($p->country) === $this->countryKey($partner->country)
                        || $key($p->country) === ''
                        || $key($partner->country) === '')
                    // V112: create er motoi type alada hole cholbe.
                    // V143: legacy type casing o miliye dekho.
                    && (\App\Support\TextGuard::statusKey((string) $p->type) === ''
                        || \App\Support\TextGuard::statusKey((string) $partner->type) === ''
                        || \App\Support\TextGuard::statusKey((string) $p->type)
                            === \App\Support\TextGuard::statusKey((string) $partner->type)));
            if ($duplicate) {
                return back()->withInput()
                    ->with('bd_error', 'This partner is already saved.');
            }
        }
        $before = $partner->status;
        $beforeCreator = $partner->created_by;
        // V167: orphan hole actor adopt (audit e created_by).
        $partner->update($this->adoptIfOrphan($request,
            ['status' => $validated['status']], $partner->created_by));
        Audit::log('bd.partner_status', $partner,
            before: ['status' => $before, 'created_by' => $beforeCreator],
            after: ['status' => $partner->status, 'created_by' => $partner->created_by],
            actor: $request->user());

        return back()->with('bd_status', 'Partner: '.ucfirst((string) \App\Support\ContactGuard::mask($partner->status)).'.');
        });
    }


    /**
     * V168: partner edit — country/name bhul age split
     * duplicate banato. Faka field = purono tai.
     */
    public function updatePartner(Request $request, BdPartner $partner): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }

        return DB::transaction(function () use ($request, $partner) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        $partner = BdPartner::query()->whereKey($partner->id)
            ->lockForUpdate()->first();
        if (! $partner) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        if (! $this->canEdit($request, $partner->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this partner.');
        }
        if ($this->futureRow($partner)) {
            return back()->with('bd_error',
                'This item is not available yet.');
        }
        // V175: note er motoi — legacy name/country/
        // contact_note/type hubhu prefill rekhe onno
        // field edit atke jeto. Hubhu ek-i value te rule
        // relax + field bad diye keep; bodlale full rule.
        $samePartner = fn (string $field) => is_string(
            $request->input($field))
            && $request->input($field) === $partner->{$field};
        $partnerRules = fn (string $field, array $rules) =>
            $samePartner($field) ? [] : $rules;
        $validated = $request->validate([
            'name' => ['nullable', 'string',
                'max:'.($samePartner('name') ? 10000 : 180),
                ...$partnerRules('name', [\App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()])],
            'country' => ['nullable', 'string',
                'max:'.($samePartner('country') ? 10000 : 100),
                ...$partnerRules('country', [\App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()])],
            'type' => ['nullable', Rule::in(array_values(
                array_filter([...BdPartner::TYPES,
                    $partner->type],
                    fn ($v) => $v !== null && $v !== '')))],
            'contact_note' => ['nullable', 'string',
                'max:'.($samePartner('contact_note') ? 10000 : 500),
                ...$partnerRules('contact_note', [\App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()])],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        $validated = \App\Support\TextGuard::trimValidated($validated);
        foreach (['name', 'country', 'type', 'contact_note']
            as $field) {
            if ($samePartner($field)) {
                unset($validated[$field]);
            }
        }
        // V176: note er motoi split-masked keep map.
        $partnerMaskedKeep = [];
        foreach (['country', 'contact_note'] as $field) {
            $partnerMaskedKeep[$field] = array_key_exists($field, $validated)
                && trim((string) ($validated[$field] ?? '')) === ''
                && $this->maskedBlankKeep($partner->{$field},
                    null, $partner->id);
        }
        // V169: note er motoi double-submit already-saved.
        if ($this->staleStamp($validated, $partner->updated_at)) {
            $normKey = fn ($v) => \App\Support\TextGuard::normKey($v);
            $already = true;
            foreach (['name', 'country', 'type', 'contact_note'] as $field) {
                if (array_key_exists($field, $validated)
                    && trim((string) ($validated[$field] ?? '')) !== ''
                    && $normKey($validated[$field])
                        !== $normKey($partner->{$field})) {
                    $already = false;
                }
            }
            foreach (['country', 'contact_note'] as $field) {
                if (array_key_exists($field, $validated)
                    && trim((string) ($validated[$field] ?? '')) === ''
                    && trim((string) ($partner->{$field} ?? '')) !== ''
                    && ! ($partnerMaskedKeep[$field] ?? false)
                    && ! \App\Support\ContactGuard::contains(
                        (string) ($partner->{$field} ?? ''))) {
                    $already = false;
                }
            }
            if ($already) {
                return back()->with('bd_status', 'Partner already saved.');
            }

            return back()->with('bd_error', 'Changed in another tab. Refresh the page.');
        }
        $changes = [];
        foreach (['name', 'country', 'type', 'contact_note'] as $field) {
            $value = $validated[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $changes[$field] = trim($value);
            }
        }
        // V169: prefilled country/contact_note faka = clear
        // (masked-blank hole keep). Type sudhu current type
        // list e thaklei clear hobe — legacy type er form
        // faka ashe, unrelated edit e muche jabe na.
        foreach (['country', 'contact_note'] as $field) {
            if (array_key_exists($field, $validated)
                && trim((string) ($validated[$field] ?? '')) === ''
                && ! ($partnerMaskedKeep[$field] ?? false)
                && ! \App\Support\ContactGuard::contains(
                    (string) ($partner->{$field} ?? ''))) {
                $changes[$field] = null;
            }
        }
        if (array_key_exists('type', $validated)
            && trim((string) ($validated['type'] ?? '')) === ''
            // V187: legacy ' Importer ' blank diye clear
            // hoto na, flash tobu updated bolto.
            && in_array(\App\Support\TextGuard::statusKey((string) $partner->type),
                BdPartner::TYPES, true)) {
            $changes['type'] = null;
        }
        $merged = array_merge([
            'name' => $partner->name, 'country' => $partner->country,
            'type' => $partner->type,
            'contact_note' => $partner->contact_note,
        ], $changes);
        if ($error = $this->contactDetailErrorChanged($merged, [
            'name' => $partner->name, 'country' => $partner->country,
            'contact_note' => $partner->contact_note,
        ], ['name', 'country', 'contact_note'])) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V172: note er motoi edit cross-record split check —
        // sudhu bodlano field, nijer row pool er baire.
        if ($this->crossRecordSplit($this->changedTexts($merged, [
            'name' => $partner->name, 'country' => $partner->country,
            'contact_note' => $partner->contact_note,
        ], ['name', 'country', 'contact_note']), null, $partner->id)) {
            return back()->withInput()->with('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        $key = fn ($v) => \App\Support\TextGuard::normKey($v);
        // V172: identity (name/country/type) na bodlale twin
        // thakleo note-only edit atke jeto — dead-end.
        $identitySame = \App\Support\TextGuard::nameKey($merged['name'])
                === \App\Support\TextGuard::nameKey($partner->name)
            && $this->countryKey($merged['country'])
                === $this->countryKey($partner->country)
            && \App\Support\TextGuard::statusKey((string) ($merged['type'] ?? ''))
                === \App\Support\TextGuard::statusKey((string) $partner->type);
        $duplicate = ! $identitySame && BdPartner::all()
            ->reject(fn ($p) => $p->id === $partner->id
                || ($p->created_at && $p->created_at->gt(now()))
                || \App\Support\TextGuard::statusKey((string) $p->status) === 'closed')
            // V193: edit eo nameKey (create V192 er motoi).
            ->contains(fn ($p) => \App\Support\TextGuard::nameKey($p->name)
                    === \App\Support\TextGuard::nameKey($merged['name'])
                // V176: note er motoi faka country wildcard.
                && ($this->countryKey($p->country)
                        === $this->countryKey($merged['country'])
                    || $key($p->country) === ''
                    || $key($merged['country']) === '')
                && (\App\Support\TextGuard::statusKey((string) $p->type) === ''
                    || trim((string) ($merged['type'] ?? '')) === ''
                    || \App\Support\TextGuard::statusKey((string) $p->type)
                        === \App\Support\TextGuard::statusKey((string) $merged['type'])));
        if ($duplicate
            && \App\Support\TextGuard::statusKey((string) $partner->status) !== 'closed') {
            return back()->withInput()
                ->with('bd_error', 'This partner is already saved.');
        }
        // V170: note er motoi partner edit audit eo mask.
        $maskPartner = fn (array $row) => array_merge($row, [
            'name' => \App\Support\ContactGuard::mask($row['name'] ?? null),
            'country' => \App\Support\ContactGuard::mask($row['country'] ?? null),
            'type' => \App\Support\ContactGuard::mask($row['type'] ?? null),
            'contact_note' => \App\Support\ContactGuard::maskText(
                $row['contact_note'] ?? null),
        ]);
        $before = $maskPartner($partner->only(['name', 'country', 'type',
            'contact_note', 'created_by']));
        $partner->update($this->adoptIfOrphan($request, $changes,
            $partner->created_by));
        if ($partner->wasChanged()) {
            Audit::log('bd.partner_updated', $partner,
                before: $before,
                after: $maskPartner($partner->only(['name', 'country', 'type',
                    'contact_note', 'created_by'])),
                actor: $request->user());
        }

        return back()->with('bd_status', 'Partner updated.');
        });
    }

    public function deletePartner(Request $request, BdPartner $partner): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        // V118: locked row te owner/stale check abar.
        return DB::transaction(function () use ($request, $partner) {
        // V156: create er shared lock — delete/create
        // race e already-saved bole draft muche jeto.
        User::query()->orderBy('id')->lockForUpdate()->first();
        $partner = BdPartner::query()->whereKey($partner->id)
            ->lockForUpdate()->first();
        // V156: concurrent delete e raw 404 asto.
        if (! $partner) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        if (! $this->canDelete($request, $partner->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
        }
        if ($this->futureRow($partner)) {
            return back()->with('bd_error',
                'This item is not available yet.');
        }
        if ($this->staleDelete($request, $partner->updated_at)) {
            return back()->with('bd_error', 'This partner changed. Refresh the page, then delete again.');
        }
        Audit::log('bd.partner_deleted', $partner, before: [
            'name' => \App\Support\ContactGuard::maskText($partner->name),
            'country' => \App\Support\ContactGuard::mask($partner->country),
            'type' => \App\Support\ContactGuard::mask($partner->type),
            'status' => $partner->status,
            'contact_note' => \App\Support\ContactGuard::maskText($partner->contact_note),
        ], actor: $request->user());
        $partner->delete();

        return back()->with('bd_status', 'Partner deleted.');
        });
    }

    public function storeTarget(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'country' => ['required', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()], // V160
            'month' => ['required', 'date_format:Y-m'],
            // V115: 0 target mane progress bujha jeto na.
            'target_enquiries' => ['required', 'integer', \App\Support\TextGuard::integerValue(), 'min:1', 'max:100000'],
        ]);
        if ($error = $this->contactDetailError($validated['country'])) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V149: fragment country (01712) target baniye actual
        // count diye lukano half confirm kora jeto.
        // V151: page filter er motoi letter-wala fragment
        // ("London 01712") target diye actual count oracle.
        if (preg_match('/\p{L}/u', $validated['country']) !== 1
            || str_contains($validated['country'], '@')
            || str_starts_with(trim($validated['country']), '.')
            // V195: 'U.K.'/'U.S.A.' asol desh, fragment na.
            || (str_ends_with(trim($validated['country']), '.')
                && \App\Support\TextGuard::countryAliases($validated['country']) === [])
            || preg_match('/\p{Nd}{4,}/u', $validated['country']) === 1
            || \App\Support\ContactGuard::spelledDigitCount(
                $validated['country']) >= 3
            || preg_match('/\b(?:at|dot)\b/iu',
                $validated['country']) === 1) {
            return back()->withInput()->with('bd_error',
                'Write a real country name for the target.');
        }
        // V101: onek ager month er target save hole list e
        // dekhai jeto na (last month theke show), delete o
        // unreachable. Last month er age na.
        // V118: 31 Mar e subMonth overflow — February target
        // "too old" hoye jeto. Month er suru theke pichao.
        if ($validated['month'] < now('Asia/Dhaka')->startOfMonth()->subMonth()->format('Y-m')) {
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
        // V119: lookup+save lock chara chilo — concurrent
        // norm-variant target duita row banato. Shared lock.
        return DB::transaction(function () use ($request, $validated) {
        User::query()->orderBy('id')->lockForUpdate()->first();

        // V160: note title "john@" + target country
        // "gmail.com" — cross-section split target diyeo
        // hoto, check chilo na. Shared lock er vitorei.
        if ($this->crossRecordSplit([$validated['country']])) {
            return back()->withInput()->with('bd_error',
                'Write a real country name for the target.');
        }

        // V92: "United Kingdom" ar " united  kingdom " alada row
        // hoto — target split, actual count o ek row tei asto.
        // Space trim kore case-insensitive khuje ek-i row update.
        $country = trim(preg_replace('/[\s\p{Z}\p{Cf}]+/u', ' ', $validated['country']));
        // V111: legacy "United  Kingdom" row LOWER match e porto
        // na, duplicate target banto. Normalized khujo.
        // V131: future-created target unique index e ache kintu
        // lookup e chilo na — false already-saved / chiro error.
        // Row tai adopt hobe (niche created_at ekhon bosbe).
        // V145: padded legacy month lookup e porto na.
        // V194: NBSP/tab padded month o sqlNormKey diye.
        // V207: '2027-01;' punctuation month o sqlMonthKey diye.
        // V156: norm-twin (double-space legacy) thakle
        // unordered first() onno jon er row dhore owner
        // error dito. Nijer twin age, na hole sobcheye
        // purono; muche fela jay emon extra twin save er
        // pore merge-delete hobe.
        // V215: Bengali/fullwidth-digit month PHP monthKey
        // fold kore, SQL sqlMonthKey pare na — duplicate
        // target banto. Target table choto, PHP filter.
        $twins = BdTarget::orderBy('id')->get()
            ->filter(fn ($t) => \App\Support\TextGuard::monthKey((string) $t->month)
                === $validated['month'])
            // V165: UK / United Kingdom alias twin-o ek-i row.
            ->filter(fn ($t) => $this->countryKey($t->country)
                === $this->countryKey($country))
            ->values();
        // V167: nijer twin na thakle orphan twin-i save hobe,
        // active onno BD er twin diye atke jabe na.
        $target = $twins->firstWhere('created_by',
                $request->user()->id)
            ?? $twins->first(
                fn ($t) => $this->canEdit($request, $t->created_by))
            ?? $twins->first()
            ?? new BdTarget([
                'country' => $country, 'month' => $validated['month'],
            ]);
        $extraTwins = $twins->filter(fn ($t) => $t->id !== $target->id
            && $this->canDelete($request, $t->created_by));
        // V94: onno jon er target row overwrite kora jeto (delete
        // e owner rule chilo, save e chilo na). Owner/OM/admin sudhu.
        // V167: orphan target onno BD-o save korte parbe.
        if ($target->exists
            && ! $this->canEdit($request, $target->created_by)) {
            return back()->withInput()
                ->with('bd_error', 'Only the owner or OM can change this target.');
        }
        $before = $target->exists ? (int) $target->target_enquiries : null;
        $monthPadded = $target->exists
            && $target->month !== $validated['month'];
        $target->month = $validated['month'];
        // V116: same value re-save e false audit na.
        // V131: future row same value holeo adopt korte hobe,
        // na hole invisible row ke already-saved bola hoto.
        if ($target->exists && ! $monthPadded
            && $extraTwins->isEmpty()
            && $before === (int) $validated['target_enquiries']
            && (! $target->created_at || $target->created_at->lte(now()))) {
            return back()->with('bd_status', 'Target already saved.');
        }
        $target->target_enquiries = $validated['target_enquiries'];
        // V167: notun/orphan target e actor-i malik (adopt);
        // active malik er row OM save korleo malik bodlabe na.
        $beforeCreator = $target->created_by;
        if ($this->userDeparted($target->created_by, [
            StaffRole::BusinessDevelopment->value,
            StaffRole::OperationManager->value,
        ])) {
            $target->created_by = $request->user()->id;
        }
        if ($target->exists && $target->created_at
            && $target->created_at->gt(now())) {
            $target->created_at = now();
        }
        try {
            $target->save();
        } catch (\Illuminate\Database\QueryException $e) {
            // V117: ek-i target ek sathe save e unique 500 hoto.
            // V118: sudhu unique violation, ar saved value
            // intent er soman holei already-saved; alada value
            // ba onno DB error hole error (input shoho).
            $saved = $this->isUniqueViolation($e)
                ? BdTarget::all()
                    ->filter(fn ($t) => \App\Support\TextGuard::monthKey((string) $t->month)
                        === $validated['month'])
                    ->first(fn ($t) => $this->countryKey($t->country)
                        === $this->countryKey($country))
                : null;
            if ($saved && (int) $saved->target_enquiries
                    === (int) $validated['target_enquiries']) {
                return back()->with('bd_status', 'Target already saved.');
            }
            report($e);

            return back()->withInput()->with('bd_error',
                'Target could not be saved. Refresh the page, then try again.');
        }
        // V156: extra norm-twin merge — ek country+month e
        // ek-i row thakbe (OM/owner er muche fela jay sudhu).
        foreach ($extraTwins as $extraTwin) {
            $extraTwin->delete();
        }
        Audit::log('bd.target_saved', $target,
            before: ['target_enquiries' => $before,
                'created_by' => $beforeCreator],
            after: ['country' => $target->country, 'month' => $target->month,
                'target_enquiries' => (int) $target->target_enquiries,
                'created_by' => $target->created_by,
                'twins_removed' => $extraTwins->count()],
            actor: $request->user());

        return back()->with('bd_status', 'Target saved.');
        });
    }

    public function deleteTarget(Request $request, BdTarget $target): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        // V118: locked row te owner/stale check abar.
        // V120: save er shared lock age — save/delete race e
        // delete er pore save row ferot banato ba ulta hoto.
        return DB::transaction(function () use ($request, $target) {
        User::query()->orderBy('id')->lockForUpdate()->first();
        $target = BdTarget::query()->whereKey($target->id)
            ->lockForUpdate()->first();
        // V156: concurrent delete e raw 404 asto.
        if (! $target) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        if (! $this->canDelete($request, $target->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
        }
        if ($this->futureRow($target)) {
            return back()->with('bd_error',
                'This item is not available yet.');
        }
        if ($this->staleDelete($request, $target->updated_at)) {
            return back()->with('bd_error', 'This target changed. Refresh the page, then delete again.');
        }
        Audit::log('bd.target_deleted', $target, before: [
            'country' => \App\Support\ContactGuard::mask($target->country),
            'month' => $target->month,
            'target_enquiries' => $target->target_enquiries,
            'created_by' => $target->created_by,
        ], actor: $request->user());
        $target->delete();

        return back()->with('bd_status', 'Target deleted.');
        });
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
        // V117: lock chara duijon ek sathe save korle stale/
        // owner check purono snapshot e pass kore overwrite
        // hoto. Locked row te sob check abar.
        return DB::transaction(function () use ($request, $quote) {
        $quote = QuoteRequest::query()->whereKey($quote->id)
            ->lockForUpdate()->first();
        // V156: concurrent delete e raw 404 asto.
        if (! $quote) {
            return back()->with('bd_error',
                'Already deleted. Refresh the page.');
        }
        // V94: closed enquiry BD bodlate parbe na, OM/admin parbe.
        $user = $request->user();
        // V124: future enquiry direct POST e assign na.
        if ($quote->created_at && $quote->created_at->gt(now())) {
            return back()->withInput()
                ->with('bd_error', 'This enquiry is not available yet.');
        }
        if ($quote->isClosed() // V129: legacy "Closed" BD lock bypass korto
            && ! $user->is_admin
            // V189: legacy OM role e enum cast 500 dito.
            && ! $user->isOperationManager()) {
            return back()->withInput()
                ->with('bd_error', 'Closed quote is locked; ask OM.');
        }
        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', \App\Support\TextGuard::integerValue(), 'bail', 'exists:users,id'], // V158: nested array id te exists 500 dito (Sales V154 motoi)
            'follow_up_at' => ['nullable', DateInput::dayOrSame(
                $quote->follow_up_at?->toDateString())], // V136 legacy date
            // V175: legacy buyer_type hubhu pathale Rule::in
            // agei reject korto — niche V112 unchanged
            // exemption kokhonoi pouchato na. Bodlano
            // legacy type ekhono niche atke jabe.
            'buyer_type' => ['nullable', Rule::in(array_values(
                array_filter([...BdPartner::TYPES,
                    $quote->buyer_type],
                    fn ($v) => $v !== null && $v !== '')))],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        // V99: stale page theke save korle Sales er notun assign/
        // follow-up chupchap muche jeto. Form render er por
        // enquiry bodle gele refresh korte bolbe, write hobe na.
        // V140: faka stamp + row te stamp ache holeo stale;
        // already-same value hole niche success-i thakbe.
        if ($this->staleStamp($validated, $quote->updated_at)) {
            // V112: double submit e second click "changed" error
            // dito, othocho value already save. Pathano value
            // current er soman hole already-saved dhoro.
            $already = true;
            foreach (['assigned_to', 'follow_up_at', 'buyer_type'] as $field) {
                if (! array_key_exists($field, $validated)) {
                    continue;
                }
                $current = $field === 'follow_up_at'
                    ? $quote->follow_up_at?->toDateString()
                    : $quote->{$field};
                $same = $field === 'assigned_to'
                    ? (int) ($validated[$field] ?? 0) === (int) ($current ?? 0)
                    : ($validated[$field] ?? null) === $current
                        || (empty($validated[$field]) && empty($current));
                $already = $already && $same;
            }
            if ($already) {
                return back()->with('bd_status', 'Enquiry updated.');
            }

            return back()->withInput()
                ->with('bd_error', 'This enquiry changed. Refresh the page, then save again.');
        }
        // V153: closed quote er owner BD endpoint diye OM
        // bodlate parto — Sales path e credit lock (V146)
        // chilo, ekhane chilo na. Reopen age, tarpor assign.
        if ($quote->isClosed()
            && array_key_exists('assigned_to', $validated)
            && (int) ($validated['assigned_to'] ?? 0)
                !== (int) ($quote->assigned_to ?? 0)) {
            return back()->withInput()->with('bd_error',
                'Closed quote owner cannot change. Reopen it first, then assign.');
        }
        // V112: legacy buyer_type ("set by Sales") blade e select
        // nai, kintu crafted POST e BD bodle/muche dite parto.
        // V144: ' Importer ' normalized known type — BD canonical
        // value save kore heal korte parbe; unknown legacy ek-i.
        if (array_key_exists('buyer_type', $validated)
            // V195: NBSP-only buyer_type blank-i.
            && \App\Support\TextGuard::statusKey((string) $quote->buyer_type) !== ''
            && ! in_array(\App\Support\TextGuard::statusKey((string) $quote->buyer_type),
                BdPartner::TYPES, true)
            && ($validated['buyer_type'] ?? null) !== $quote->buyer_type
            && ! $user->is_admin
            // V189: legacy OM role e enum cast 500 dito.
            && ! $user->isOperationManager()) {
            return back()->withInput()
                ->with('bd_error', 'Buyer type is set by Sales. Ask OM to change it.');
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
        // V111: 2036 typo follow-up due list theke hariye jeto.
        if (! empty($validated['follow_up_at'])
            && $validated['follow_up_at'] > now('Asia/Dhaka')->addYears(2)->toDateString()
            && $validated['follow_up_at'] !== $quote->follow_up_at?->toDateString()) {
            return back()->withInput()
                ->with('bd_error', 'Follow-up date is too far. Check the year.');
        }
        // V102: owner lock — assigned enquiry BD onno jon ke
        // dite ba unassign korte parbe na, OM/admin parbe.
        // Unassigned BD assign korte parbe; same owner pathano
        // ba assigned_to na pathano (follow-up clear) cholbe.
        // V167: owner chole gele (trashed/inactive/Sales-OM
        // role e nai) BD reassign/unassign korte parbe, na
        // hole enquiry chirodin mrito owner er kache atke thakto.
        if (! empty($quote->assigned_to)
            && ! $user->is_admin
            && ! $user->isOperationManager() // V189 enum-cast crash
            && array_key_exists('assigned_to', $validated)
            && (empty($validated['assigned_to'])
                || (int) $validated['assigned_to'] !== (int) $quote->assigned_to)
            && ! $this->userDeparted((int) $quote->assigned_to, [
                StaffRole::SalesManager->value,
                StaffRole::OperationManager->value,
            ])) {
            return back()->withInput()
                ->with('bd_error', 'Already assigned. Ask OM to change owner.');
        }
        // Current assignee inactive/role-bodle geleo unchanged
        // pathano cholbe (form e selected dekhay) — na hole
        // follow-up date save korte gelei owner muche jeto ba
        // error kheto. Notun assignee hole ager check-i.
        if (! empty($validated['assigned_to'])
            && (int) $validated['assigned_to'] !== (int) $quote->assigned_to) {
            $assignee = User::find($validated['assigned_to']);
            // V139: legacy invalid role assignee te enum cast
            // 500 dito; raw role diyei check.
            if (! $assignee || $assignee->is_active === false
                || (! $assignee->is_admin
                && ! in_array($this->rawRole($assignee), [
                    StaffRole::SalesManager->value,
                    StaffRole::OperationManager->value,
                ], true))) {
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
        // V116: kichu na bodle Save dile false audit row hoto.
        $unchanged = true;
        foreach ($changes as $field => $value) {
            $same = $field === 'assigned_to'
                ? (int) ($value ?? 0) === (int) ($before[$field] ?? 0)
                : (($value ?? null) === $before[$field]
                    || (empty($value) && empty($before[$field])));
            $unchanged = $unchanged && $same;
        }
        if ($unchanged) {
            return back()->with('bd_status', 'Enquiry already saved.');
        }
        $quote->update($changes);
        Audit::log('bd.quote_assigned', $quote, before: $before,
            after: [
                'assigned_to' => $quote->assigned_to,
                'follow_up_at' => $quote->follow_up_at?->toDateString(),
                'buyer_type' => $quote->buyer_type,
            ], actor: $request->user());

        return back()->with('bd_status', 'Enquiry updated.');
        });
    }

    /** Simple task create from the BD market page (title + person). */
    public function storeTask(Request $request): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            'assigned_to' => ['nullable', 'integer', \App\Support\TextGuard::integerValue(), 'bail', 'exists:users,id'], // V158: nested array id te exists 500 dito (Sales V154 motoi)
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
        if (! empty($validated['due_at'])
            && $validated['due_at'] > now('Asia/Dhaka')->addYear()->toDateString()) {
            return back()->withInput()
                ->with('bd_error', 'Task due date is too far. Check the year.');
        }
        // V90: inactive / non-staff ke task na (Sales quick task e
        // guard chilo, BD te chilo na).
        if (! empty($validated['assigned_to'])) {
            $assignee = User::find($validated['assigned_to']);
            // V139: legacy invalid role wala user select e nai,
            // kintu crafted POST e task peye jeto (panel khulte
            // pare na) / enum cast e 500 hoto. Valid role lagbe.
            if (! $assignee || $assignee->is_active === false
                || (! $assignee->is_admin
                && ! in_array($this->rawRole($assignee), array_map(
                    fn (StaffRole $r) => $r->value,
                    array_filter(StaffRole::cases(),
                        fn (StaffRole $r) => $r !== StaffRole::Viewer)), true))) {
                return back()->withInput()
                    ->with('bd_error', 'Choose an active staff member.');
            }
        }
        // V97: double submit e ek-i task duibar banto (Sales quick
        // task eo same fix). Open task same title+person+due hole
        // badha; done hole abar deya jabe.
        // V120: norm-variant title diye ek sathe double submit
        // duplicate check pass kore duita task banto. Actor row
        // lock kore check + assign ek transaction e.
        return DB::transaction(function () use ($request, $validated) {
        // V122: shared lock + global duplicate — duijon BD
        // ek-i task ek-i manush ke dile duplicate hoto.
        User::query()->orderBy('id')->lockForUpdate()->first();
        // V162: task title ager note/partner er fragment er
        // sathe bhag kore phone/email banaleo save hoto —
        // note/partner er motoi cross-record check.
        if ($this->crossRecordSplit([$validated['title']])) {
            return back()->withInput()->with('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        $assigneeId = $validated['assigned_to'] ?? $request->user()->id;
        // V197: task title punctuation variant-o duplicate.
        $titleKey = \App\Support\TextGuard::nameKey($validated['title']);
        $duplicate = Task::where('assigned_to', $assigneeId)
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            // V136: legacy 'New'/'Submitted' casing duplicate
            // guard bypass korto.
            // V158: unknown/null status IN-list e porto na —
            // ek-i task abar banto. Approved/cancelled chara
            // sob-i open (submitted/qa_review shoho).
            ->get()
            // V215: fullwidth approved SQL NOT IN e open
            // dhora hoto — PHP statusKey diye open check.
            ->filter(fn ($t) => ! in_array(
                \App\Support\TextGuard::statusKey((string) $t->status),
                ['approved', 'cancelled'], true))
            ->contains(fn ($t) => \App\Support\TextGuard::nameKey($t->title) === $titleKey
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
        });
    }
}
