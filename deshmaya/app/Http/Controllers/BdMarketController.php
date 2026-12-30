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
        $raw = $user?->getAttributes()['role'] ?? null;

        return $raw instanceof StaffRole ? $raw->value
            : (is_string($raw) ? $raw : null);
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

    /** V114: stale tab delete — row bodle gele delete na. */
    private function staleDelete(Request $request, $updatedAt): bool
    {
        $expected = $request->input('expected_updated_at');

        return is_string($expected) && $expected !== ''
            && $expected !== $updatedAt?->toDateTimeString();
    }

    private function canDelete(Request $request, ?int $createdBy): bool
    {
        $user = $request->user();

        return (bool) $user && ($user->is_admin
            || $this->rawRole($user) === StaffRole::OperationManager->value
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
        // V137: phone/email title+body ba name+note e bhag kore
        // dile prottek field alada pass korto, kintu page e
        // eksathe dekhaito. Jora ('' ar ' ' diye) o check koro.
        $parts = array_values(array_filter($texts,
            fn ($t) => $t !== null && trim($t) !== ''));
        if (count($parts) > 1
            && (\App\Support\ContactGuard::contains(implode('', $parts))
                || \App\Support\ContactGuard::contains(implode(' ', $parts)))) {
            return 'No phone or email here. Sales keeps buyer contact details.';
        }

        return null;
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
            'title' => ['required', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            // V120: invisible-only body/country purono lekha
            // muche dito; faka (null) clear ekhono cholbe.
            'body' => ['nullable', 'string', 'max:3000', \App\Support\TextGuard::visible()],
            'country' => ['nullable', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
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
        // V93: double submit e ek-i note duibar save hoto.
        // V97: country alada hole same title/date legit (UK sample
        // ar Malaysia sample) — age reject hoto.
        $titleKey = \App\Support\TextGuard::normKey($validated['title']);
        $countryKey = \App\Support\TextGuard::normKey($validated['country'] ?? null);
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
        $duplicate = BdNote::where('type', $validated['type'])
            // V129: future note ajker create atkato, list e dekha jeto na.
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->when($validated['event_date'] ?? null,
                fn ($q, $d) => $q->whereDate('event_date', $d),
                fn ($q) => $q->whereNull('event_date'))
            ->get()
            ->contains(fn ($n) => $norm($n->title) === $titleKey
                && $norm($n->country) === $countryKey
                && $norm($n->body) === $norm($validated['body'] ?? '')
                // V131: legacy 'Done' terminal dhora hoto na.
                // V133: 'received' sample terminal — abar same sample deya jabe.
                && (! in_array(strtolower(trim((string) $n->status)), ['done', 'closed', 'received'], true)
                    || strtolower(trim((string) $n->status)) === $newStatus));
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
            ->lockForUpdate()->firstOrFail();
        if (! $this->canDelete($request, $note->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this note.');
        }
        $validated = $request->validate([
            // V112: legacy current status unchanged pathano cholbe (no-op).
            // V119: legacy status ekhon token e ashe (raw na).
            'status' => ['required', Rule::in([...BdNote::STATUSES, $note->status,
                \App\Support\ContactGuard::statusToken($note->status, BdNote::STATUSES)])],
            'expected_status' => ['nullable', 'string', 'max:80'],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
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
        if (! empty($validated['expected_updated_at'])
            && $validated['expected_updated_at']
                !== $note->updated_at?->toDateTimeString()) {
            return back()->with('bd_error', 'Changed in another tab. Refresh the page.');
        }
        // V120: done/closed note reopen e create er duplicate
        // guard bypass hoto (partner reopen er motoi check).
        // V131: legacy 'Done' reopen duplicate guard bypass korto.
        if (in_array(strtolower(trim((string) $note->status)), ['done', 'closed', 'received'], true)
            && ! in_array($validated['status'], ['done', 'closed', 'received'], true)) {
            $norm = fn ($v) => \App\Support\TextGuard::normKey($v);
            $duplicate = BdNote::where('type', $note->type)
                // V130: future note reopen atkato (create e V129 bad chilo).
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->when($note->event_date,
                    fn ($q, $d) => $q->whereDate('event_date', $d),
                    fn ($q) => $q->whereNull('event_date'))
                ->get()
                ->contains(fn ($n) => $n->id !== $note->id
                    && $norm($n->title) === $norm($note->title)
                    && $norm($n->country) === $norm($note->country)
                    && $norm($n->body) === $norm($note->body)
                    && ! in_array(strtolower(trim((string) $n->status)), ['done', 'closed', 'received'], true));
            if ($duplicate) {
                return back()->withInput()
                    ->with('bd_error', 'This note is already saved.');
            }
        }
        $before = $note->status;
        $note->update(['status' => $validated['status']]);
        Audit::log('bd.note_status', $note,
            before: ['status' => $before], after: ['status' => $note->status],
            actor: $request->user());

        return back()->with('bd_status', 'Note: '.ucfirst((string) \App\Support\ContactGuard::mask($note->status)).'.');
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
        $note = BdNote::query()->whereKey($note->id)
            ->lockForUpdate()->firstOrFail();
        if (! $this->canDelete($request, $note->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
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
            'name' => ['required', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            // V120: invisible-only country/note save hoto.
            'country' => ['nullable', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'type' => ['nullable', Rule::in(BdPartner::TYPES)],
            'status' => ['nullable', Rule::in(BdPartner::STATUSES)],
            'contact_note' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
        ]);
        if ($error = $this->contactDetailError(
            $validated['name'], $validated['country'] ?? null,
            $validated['contact_note'] ?? null)) {
            return back()->withInput()->with('bd_error', $error);
        }
        // V119: note er motoi shared lock (cross-actor race).
        return DB::transaction(function () use ($request, $validated) {
        User::query()->orderBy('id')->lockForUpdate()->first();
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
                || (strtolower(trim((string) $p->status)) === 'closed' && $newStatus !== 'closed')) // V133 legacy 'Closed'
            ->contains(fn ($p) => $key($p->name) === $key($validated['name'])
                && $key($p->country) === $key($validated['country'] ?? '')
                && (empty($p->type) || empty($validated['type'] ?? null)
                    || $p->type === $validated['type']));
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
            ->lockForUpdate()->firstOrFail();
        // V100: note status/delete e owner rule chilo, partner
        // status e chilo na — jekono BD onner partner close/
        // reopen korte parto.
        if (! $this->canDelete($request, $partner->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can change this partner.');
        }
        $validated = $request->validate([
            'status' => ['required', Rule::in([...BdPartner::STATUSES, $partner->status,
                \App\Support\ContactGuard::statusToken($partner->status, BdPartner::STATUSES)])],
            'expected_status' => ['nullable', 'string', 'max:80'],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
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
        if (! empty($validated['expected_updated_at'])
            && $validated['expected_updated_at']
                !== $partner->updated_at?->toDateTimeString()) {
            return back()->with('bd_error', 'Changed in another tab. Refresh the page.');
        }
        // Closed partner abar khulle create er duplicate guard
        // bypass hoto: closed thaka obosthay same name/country
        // notun kore add hoye thakle, puronota reopen korlei
        // duita active duplicate hoye jeto.
        // V131: legacy 'Closed' partner reopen o guard bypass.
        if (strtolower(trim((string) $partner->status)) === 'closed'
            && $validated['status'] !== 'closed') {
            $key = fn ($v) => \App\Support\TextGuard::normKey($v);
            $duplicate = BdPartner::all()
                // V130: future partner reopen atkato.
                ->reject(fn ($p) => $p->id === $partner->id
                    || strtolower(trim((string) $p->status)) === 'closed'
                    || ($p->created_at && $p->created_at->gt(now())))
                ->contains(fn ($p) => $key($p->name) === $key($partner->name)
                    && $key($p->country) === $key($partner->country)
                    // V112: create er motoi type alada hole cholbe.
                    && (empty($p->type) || empty($partner->type)
                        || $p->type === $partner->type));
            if ($duplicate) {
                return back()->withInput()
                    ->with('bd_error', 'This partner is already saved.');
            }
        }
        $before = $partner->status;
        $partner->update(['status' => $validated['status']]);
        Audit::log('bd.partner_status', $partner,
            before: ['status' => $before], after: ['status' => $partner->status],
            actor: $request->user());

        return back()->with('bd_status', 'Partner: '.ucfirst((string) \App\Support\ContactGuard::mask($partner->status)).'.');
        });
    }

    public function deletePartner(Request $request, BdPartner $partner): RedirectResponse
    {
        if ($deny = $this->guard($request)) {
            return $deny;
        }
        // V118: locked row te owner/stale check abar.
        return DB::transaction(function () use ($request, $partner) {
        $partner = BdPartner::query()->whereKey($partner->id)
            ->lockForUpdate()->firstOrFail();
        if (! $this->canDelete($request, $partner->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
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
            'country' => ['required', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'month' => ['required', 'date_format:Y-m'],
            // V115: 0 target mane progress bujha jeto na.
            'target_enquiries' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
        if ($error = $this->contactDetailError($validated['country'])) {
            return back()->withInput()->with('bd_error', $error);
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

        // V92: "United Kingdom" ar " united  kingdom " alada row
        // hoto — target split, actual count o ek row tei asto.
        // Space trim kore case-insensitive khuje ek-i row update.
        $country = trim(preg_replace('/[\s\p{Z}\p{Cf}]+/u', ' ', $validated['country']));
        // V111: legacy "United  Kingdom" row LOWER match e porto
        // na, duplicate target banto. Normalized khujo.
        // V131: future-created target unique index e ache kintu
        // lookup e chilo na — false already-saved / chiro error.
        // Row tai adopt hobe (niche created_at ekhon bosbe).
        $target = BdTarget::where('month', $validated['month'])->get()
            ->first(fn ($t) => \App\Support\TextGuard::normKey($t->country) === \App\Support\TextGuard::normKey($country))
            ?? new BdTarget([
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
        // V116: same value re-save e false audit na.
        // V131: future row same value holeo adopt korte hobe,
        // na hole invisible row ke already-saved bola hoto.
        if ($target->exists && $before === (int) $validated['target_enquiries']
            && (! $target->created_at || $target->created_at->lte(now()))) {
            return back()->with('bd_status', 'Target already saved.');
        }
        $target->target_enquiries = $validated['target_enquiries'];
        $target->created_by ??= $request->user()->id;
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
                ? BdTarget::where('month', $validated['month'])->get()
                    ->first(fn ($t) => \App\Support\TextGuard::normKey($t->country)
                        === \App\Support\TextGuard::normKey($country))
                : null;
            if ($saved && (int) $saved->target_enquiries
                    === (int) $validated['target_enquiries']) {
                return back()->with('bd_status', 'Target already saved.');
            }
            report($e);

            return back()->withInput()->with('bd_error',
                'Target could not be saved. Refresh the page, then try again.');
        }
        Audit::log('bd.target_saved', $target,
            before: ['target_enquiries' => $before],
            after: ['country' => $target->country, 'month' => $target->month,
                'target_enquiries' => (int) $target->target_enquiries],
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
            ->lockForUpdate()->firstOrFail();
        if (! $this->canDelete($request, $target->created_by)) {
            return back()->with('bd_error', 'Only the owner or OM can delete this.');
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
            ->lockForUpdate()->firstOrFail();
        // V94: closed enquiry BD bodlate parbe na, OM/admin parbe.
        $user = $request->user();
        // V124: future enquiry direct POST e assign na.
        if ($quote->created_at && $quote->created_at->gt(now())) {
            return back()->withInput()
                ->with('bd_error', 'This enquiry is not available yet.');
        }
        if ($quote->isClosed() // V129: legacy "Closed" BD lock bypass korto
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager) {
            return back()->withInput()
                ->with('bd_error', 'Closed quote is locked; ask OM.');
        }
        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'follow_up_at' => ['nullable', DateInput::dayOrSame(
                $quote->follow_up_at?->toDateString())], // V136 legacy date
            'buyer_type' => ['nullable', Rule::in(BdPartner::TYPES)],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        // V99: stale page theke save korle Sales er notun assign/
        // follow-up chupchap muche jeto. Form render er por
        // enquiry bodle gele refresh korte bolbe, write hobe na.
        if (! empty($validated['expected_updated_at'])
            && $validated['expected_updated_at']
                !== $quote->updated_at?->toDateTimeString()) {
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
        // V112: legacy buyer_type ("set by Sales") blade e select
        // nai, kintu crafted POST e BD bodle/muche dite parto.
        if (array_key_exists('buyer_type', $validated)
            && ! empty($quote->buyer_type)
            && ! in_array($quote->buyer_type, BdPartner::TYPES, true)
            && ($validated['buyer_type'] ?? null) !== $quote->buyer_type
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager) {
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
        if (! empty($quote->assigned_to)
            && ! $user->is_admin
            && $user->role !== StaffRole::OperationManager
            && array_key_exists('assigned_to', $validated)
            && (empty($validated['assigned_to'])
                || (int) $validated['assigned_to'] !== (int) $quote->assigned_to)) {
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
            'title' => ['required', 'string', 'max:255', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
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
                    fn (StaffRole $r) => $r->value, StaffRole::cases()), true))) {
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
        $assigneeId = $validated['assigned_to'] ?? $request->user()->id;
        $titleKey = \App\Support\TextGuard::normKey($validated['title']);
        $duplicate = Task::where('assigned_to', $assigneeId)
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            // V136: legacy 'New'/'Submitted' casing duplicate
            // guard bypass korto.
            ->whereRaw('LOWER(TRIM(status)) IN ('.implode(',', array_map(
                fn ($st) => "'".$st."'", array_merge(Task::OPEN_STATUSES,
                    ['submitted', 'qa_review']))).')')
            ->get()
            ->contains(fn ($t) => \App\Support\TextGuard::normKey($t->title) === $titleKey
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
