<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Support\Audit;
use App\Support\ContactGuard;
use App\Support\DateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Export operation system (Fahad, 30 Dec 2026): shipment create/edit,
 * step + document checklist ticks, quality check form. Quality & Export
 * and Operation Manager only. Payment / salary / delete stay OM only —
 * there is no delete here at all.
 */
class ExportOpsController extends Controller
{
    /** V189: 'in transit'/'cold chain' separator variant
     *  canonical key-i — casing/space/hyphen ek hisab. */
    protected static function keyNorm($value): string
    {
        // V190: NBSP separator-o ("in\u{00A0}transit").
        return \App\Support\TextGuard::statusKey((string) $value);
    }

    protected function guard(Request $request): void
    {
        $user = $request->user();
        // V130: deactivated account purono session diye direct
        // POST e write korte parto (BD guard/page e badha chilo).
        // V139: legacy invalid role string e enum cast 500 dito,
        // raw role diyei check (403 hobe, crash na).
        // V189: legacy 'quality export' known role-i
        // (BdMarket V188 er moto normalize); unknown deny.
        $rawRole = \App\Models\User::normalizeRoleValue(
            $user?->getAttributes()['role'] ?? null);
        abort_unless($user && $user->is_active !== false && ($user->is_admin
            || in_array($rawRole, [
                StaffRole::QualityExport->value,
                StaffRole::OperationManager->value,
            ], true)), 403);
    }

    /**
     * V139: phone/email field e bhag kore dile (product+grade,
     * destination+note) prottek field alada pass korto, kintu
     * page e eksathe dekhaito (BD V137 er motoi). Jora o check.
     * Ekta field nijei contact-like hole display masked thake,
     * tai legacy masked-keep edit atke jabe na.
     */
    /** V147: whitespace twin fallback atkato — trim-aware. */
    protected function twin($primary, $fallback)
    {
        // V190: NBSP-only twin asol twin atkato.
        return trim((string) $primary) !== ''
            && ! \App\Support\TextGuard::invisibleOnly((string) $primary)
            ? $primary : $fallback;
    }

    protected function splitContact(array $texts): bool
    {
        // V162: ekhane stale copy chilo — sudhu full/reverse/
        // pair, tai tin field er permutation (com / john /
        // @gmail.) QC te save hoye jeto. Shared guard ei
        // triple/quad/five shoho sob check kore.
        return ContactGuard::splitContains($texts);
    }

    /** V150: fragment moto field kina — cross-record guard. */
    protected function fragmentShaped(string $value): bool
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
     * V150: notun/bodlano shipment field ager visible
     * shipment er field er sathe bhag kore phone/email
     * banay kina (ek product Mango 01712, onno destination
     * 345678). Bounded: sesh 500 shipment er choto field,
     * @/at ba mot 9+ digit prefilter, kompokkhe ekta
     * fragment moto field — sadharon shipment atke na.
     */
    protected function crossShipmentSplit(array $newTexts, ?int $excludeId = null): bool
    {
        $newFields = [];
        foreach ($newTexts as $text) {
            $text = trim((string) $text);
            // V153: lomba field er fragment o check hobe.
            $candidates = mb_strlen($text) > 80
                ? ContactGuard::fragments($text) : [$text];
            foreach ($candidates as $candidate) {
                if ($candidate !== ''
                    && ! ContactGuard::contains($candidate)) {
                    $newFields[] = $candidate;
                }
            }
        }
        if ($newFields === []) {
            return false;
        }
        $existing = [];
        foreach (Shipment::query()
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->orderByDesc('id')->limit(500)->get() as $shipment) {
            // V188: hidden twin fragment pool e chilo na — BD
            // block korto, Quality diye half save hoto.
            $existing[] = $shipment->product_name;
            $existing[] = $shipment->product;
            $existing[] = $shipment->destination;
            $existing[] = $shipment->country;
            $existing[] = $shipment->origin;
            $existing[] = $shipment->note;
            // V187: displayed legacy status pool e chilo na.
            $existing[] = $shipment->status;
        }
        // V153: tick/QC note e fragment thakle shipment product
        // e onno half save hoto — pool e seguloo.
        // V175: tick/QC pool 50 chilo, baki sob pool 500 —
        // 51st purono fragment er sathe half save hoto.
        // BD cross pool er motoi 500.
        foreach (ShipmentCheck::query()->whereNotNull('note')
            ->orderByDesc('id')->limit(500)->pluck('note') as $note) {
            $existing[] = $note;
        }
        foreach (QualityCheck::query()->orderByDesc('id')->limit(500)
            ->get(['product', 'grade', 'note']) as $check) {
            $existing[] = $check->product;
            $existing[] = $check->grade;
            $existing[] = $check->note;
        }
        // V183: QA task title/reviewer naam ar QC/tick
        // done-by naam pool e chilo na — QA title e 01712
        // thakle shipment product e 345678 save hoto, Quality
        // page e duita section mile full number hoto.
        if (Schema::hasTable('qa_reviews')) {
            foreach (\App\Models\QaReview::query()
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->with(['task:id,title', 'reviewer:id,name'])
                ->orderByDesc('id')->limit(500)->get() as $review) {
                $existing[] = $review->task?->title;
                $existing[] = $review->reviewer?->name;
            }
        }
        foreach (QualityCheck::query()->with('checkedBy:id,name')
            ->orderByDesc('id')->limit(500)->get() as $check) {
            $existing[] = $check->checkedBy?->name;
        }
        foreach (ShipmentCheck::query()->with('doneBy:id,name')
            ->orderByDesc('id')->limit(500)->get() as $tick) {
            $existing[] = $tick->doneBy?->name;
        }
        // V186: BD assign picker er sob active staff naam,
        // inactive/trashed quote owner naam ar active
        // product naam BD page e dekhay, kintu Export pool
        // e chilo na — shipment field e onno half save hoye
        // BD page e jora lege jeto (BD pool eo V186).
        foreach (\App\Models\User::query()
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
            $ownerIds = \App\Models\QuoteRequest::query()
                ->where(fn ($w) => $w->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->whereNotNull('assigned_to')
                ->orderByDesc('id')->limit(500)
                ->pluck('assigned_to')->unique();
            foreach (\App\Models\User::withTrashed()
                ->whereIn('id', $ownerIds)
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
        // V161: BD note/partner/target e fragment thakle
        // Quality shipment e onno half save hoto (BD page e
        // duita ekshathe dekha jeto). Pool e seguloo.
        if (\Illuminate\Support\Facades\Schema::hasTable('bd_notes')) {
            foreach (\App\Models\BdNote::query()->orderByDesc('id')
                ->limit(500)->get(['title', 'body', 'country', 'type', 'status']) as $note) {
                $existing[] = $note->title;
                $existing[] = $note->body;
                $existing[] = $note->country;
                $existing[] = $note->type;
                $existing[] = $note->status;
            }
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('bd_partners')) {
            foreach (\App\Models\BdPartner::query()->orderByDesc('id')
                ->limit(500)->get(['name', 'country', 'contact_note', 'type', 'status']) as $partner) {
                $existing[] = $partner->name;
                $existing[] = $partner->country;
                $existing[] = $partner->contact_note;
                $existing[] = $partner->type;
                $existing[] = $partner->status;
            }
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('bd_targets')) {
            foreach (\App\Models\BdTarget::query()->orderByDesc('id')
                ->limit(500)->pluck('country') as $country) {
                $existing[] = $country;
            }
        }
        // V164: contact/quote/BD-OM task field pool e chilo
        // na — contact country 01712 thakle shipment
        // destination e 345678 save hoto, BD page e duita
        // half eksathe dekha jeto (BD pool e V156/V162).
        $notFuture = fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('created_at')->orWhere('created_at', '<=', now()));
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
        if (Schema::hasTable('quote_requests')) {
            foreach (\App\Models\QuoteRequest::query()
                ->tap($notFuture)->orderByDesc('id')->limit(500)
                ->get(array_values(array_filter(
                    ['country', 'product_name', 'status', 'buyer_type'],
                    fn ($c) => Schema::hasColumn('quote_requests', $c)))) as $quote) {
                $existing[] = $quote->country;
                $existing[] = $quote->product_name;
                $existing[] = $quote->status ?? null;
                $existing[] = $quote->buyer_type ?? null;
            }
        }
        if (Schema::hasTable('tasks')) {
            foreach (\App\Models\Task::query()->tap($notFuture)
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
                $oldCandidates = mb_strlen(trim((string) $oldRaw)) > 80
                    ? ContactGuard::fragments($oldRaw) : [$oldRaw];
                foreach ($oldCandidates as $old) {
                $old = trim((string) $old);
                if ($old === ''
                    || (! $this->fragmentShaped($new)
                        && ! $this->fragmentShaped($old))
                    || ContactGuard::contains($old)) {
                    continue;
                }
                $oldAt = str_contains($old, '@')
                    || preg_match('/\b(?:at|dot)\b/iu', $old) === 1;
                if (! $newAt && ! $oldAt
                    && $newDigits + \App\Support\ContactGuard::digitCount($old) < 9) {
                    continue;
                }
                if (ContactGuard::splitContains([$new, $old])) {
                    return true;
                }
                }
            }
        }
        // V162: tin record e bhag (BD note 01712 / partner
        // 345 save, tarpor shipment destination 678) pair e
        // mile na bole sesh tukro save hoto — BD crossRecord
        // er motoi bounded triple pass (pool cap 40).
        $pool = [];
        $poolCounts = [];
        foreach ($existing as $old) {
            $old = trim((string) $old);
            if ($old === '' || mb_strlen($old) > 30
                || ContactGuard::contains($old)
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
            $newDigits = ContactGuard::digitCount($new);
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
                        + ContactGuard::digitCount($pool[$a])
                        + ContactGuard::digitCount($pool[$b]);
                    if (! $at && $digits < 9) {
                        continue;
                    }
                    // Ager duita tukro nijei contact hole
                    // nirdosh notun lekha atke jeto — pair
                    // pass ei notun+ekta tukro dhora porbe.
                    if (ContactGuard::splitContains(
                        [$pool[$a], $pool[$b]])) {
                        continue;
                    }
                    if (ContactGuard::splitContains(
                        [$new, $pool[$a], $pool[$b]])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * V176: tick/QC cross check sudhu pair chilo — tin
     * record e bhag kora contact (01712 / 345, tarpor
     * notun note 678) pair e mile na bole sesh tukro
     * save hoto. BD/shipment cross er motoi bounded
     * triple pass (fragment pool cap 40).
     */
    protected function crossTripleSplit(array $newTexts,
        array $existing): bool
    {
        $pool = [];
        $poolCounts = [];
        foreach ($existing as $old) {
            $old = trim((string) $old);
            if ($old === '' || mb_strlen($old) > 30
                || ContactGuard::contains($old)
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
        foreach ($newTexts as $new) {
            $new = trim((string) $new);
            if ($new === '' || ContactGuard::contains($new)) {
                continue;
            }
            $newDigits = ContactGuard::digitCount($new);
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
                        + ContactGuard::digitCount($pool[$a])
                        + ContactGuard::digitCount($pool[$b]);
                    if (! $at && $digits < 9) {
                        continue;
                    }
                    // Ager duita tukro nijei contact hole
                    // nirdosh notun lekha atke jeto — pair
                    // pass ei notun+ekta tukro dhora porbe.
                    if (ContactGuard::splitContains(
                        [$pool[$a], $pool[$b]])) {
                        continue;
                    }
                    if (ContactGuard::splitContains(
                        [$new, $pool[$a], $pool[$b]])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** V118: sudhu unique violation-i already-saved hote pare. */
    protected function isUniqueViolation(\Illuminate\Database\QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        // MySQL 1062; sqlite 19 (extended 2067/1555 o).
        return $sqlState === '23000'
            || in_array($driverCode, [1062, 19, 2067, 1555], true);
    }

    /** V168: shipped/delivered date chara save hoye lock
     *  hoye jeto (0% step, tick bondho). */
    protected function shipmentDateError(?string $status,
        $departure, $arrival, $eta): ?string
    {
        // V189: 'in transit' holeo departure date lagbe.
        $status = self::keyNorm($status);
        if (in_array($status, ['shipped', 'in_transit', 'delivered'], true)
            && ! filled($departure)) {
            return 'Add the departure date for a shipped shipment.';
        }
        if ($status === 'delivered' && ! filled($arrival) && ! filled($eta)) {
            return 'Add the arrival date or ETA for a delivered shipment.';
        }

        return null;
    }

    public function storeShipment(Request $request): RedirectResponse
    {
        $this->guard($request);
        $data = $this->shipmentData($request);
        if ($error = $this->shipmentDateError($data['status'] ?? 'planned',
            $data['departure_date'] ?? null,
            $data['arrival_date'] ?? null, $data['eta'] ?? null)) {
            return back()->withInput()->with('quality_error', $error);
        }

        // V119: duplicate check + create lock chara — duijon
        // ek sathe submit korle duita row. Shared lock row.
        return DB::transaction(function () use ($request, $data) {
        \App\Models\User::query()->orderBy('id')->lockForUpdate()->first();

        // V106: double submit e ek-i shipment duibar banto
        // (Sales side e V93 guard chilo, ekhane chilo na).
        if ($this->shipmentDuplicate(
            $data['product'],
            $data['destination'] ?? '',
            $data['status'] ?? 'planned',
            $data['eta'] ?? null,
            null,
            $data['origin'] ?? null,
            $data['departure_date'] ?? null,
            $data['arrival_date'] ?? null,
            $data['note'] ?? null,
        )) {
            return back()->withInput()->with('quality_error',
                'This shipment is already saved. Change ETA or destination for a new one.');
        }

        // V150: ager shipment er sathe bhag kora contact.
        if ($this->crossShipmentSplit([
            $data['product'], $data['destination'] ?? null,
            $data['origin'] ?? null, $data['note'] ?? null])) {
            return back()->withInput()->with('quality_error',
                'Do not add phone or email in shipment details.');
        }

        $shipment = Shipment::create($data + [
            'created_by' => $request->user()->id,
            'status' => $data['status'] ?? 'planned',
        ]);

        Audit::log('export.shipment_created', $shipment,
            after: ['product' => $shipment->product_name, 'destination' => $shipment->destination, 'status' => $shipment->status],
            actor: $request->user());

        // V118: create ei held hole hold audit chilo na —
        // release e packing hoye jeto, othocho packing shuru-i
        // hoy ni. Pre-hold planned dhore audit rakho.
        if ($shipment->status === 'held') {
            Audit::log('shipment.quality_hold', $shipment,
                before: ['status' => 'planned'],
                after: ['status' => 'held'], actor: $request->user());
        }

        return back()->with('quality_status', 'Shipment added. Now tick the export steps.');
        });
    }

    public function updateShipment(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->guard($request);

        // V118: lock chara duijon ek sathe edit korle stale/
        // status/duplicate check purono snapshot e pass hoto.
        // V120: create er shared lock age — edit duplicate
        // check er sathe create race e duita same shipment hoto.
        return DB::transaction(function () use ($request, $shipment) {
        \App\Models\User::query()->orderBy('id')->lockForUpdate()->first();
        $shipment = Shipment::query()->whereKey($shipment->id)
            ->lockForUpdate()->firstOrFail();

        // V126: future-created shipment page e lukano, kintu
        // direct POST e edit hoto.
        if ($shipment->created_at && $shipment->created_at->gt(now())) {
            return back()->with('quality_error', 'Shipment not found. Refresh the page.');
        }

        // V109: Sales shipment V107 er motoi stale guard —
        // purono page theke save korle onner notun edit chupchap
        // muche jeto. Stamp na pathale purono form ager motoi
        // cholbe; blade sobsomoy pathay.
        $expected = $request->input('expected_updated_at');
        // V137: legacy null updated_at row prothom edit e stamp
        // bose; purono tab er faka stamp tokhon no-check hoye
        // notun edit overwrite korto (tick V123 er motoi).
        // Faka stamp + row stamp ache = stale; stamp ekebare
        // na pathale (null) purono form ager motoi cholbe.
        // V152: array/non-string stamp stale check bypass
        // kore concurrent edit overwrite korto — non-null
        // non-string manei stale.
        // Hash stamp hole same-second field change o stale;
        // bare timestamp purono form er motoi compare.
        $stale = ($expected !== null && ! is_string($expected))
            || (is_string($expected)
            && (($expected !== ''
                    && \App\Support\StaleStamp::isStale($expected,
                        $shipment,
                        \App\Support\StaleStamp::EXPORT_SHIPMENT))
                || ($expected === '' && $shipment->updated_at !== null)));

        $data = $this->shipmentData($request, partial: true, existing: $shipment);

        // V149: double-click Save e second POST stale stamp
        // niye error dito, user mone korto save hoy nai.
        // Submitted value current row er soman hole already
        // saved; alada holei stale error.
        if ($stale) {
            $normValue = fn ($v) => $v instanceof \DateTimeInterface
                ? $v->format('Y-m-d')
                : (($v === '' || $v === null) ? null : (string) $v);
            $same = true;
            foreach ($data as $field => $value) {
                if ($normValue($value) !== $normValue($shipment->{$field})) {
                    $same = false;
                    break;
                }
            }
            if ($same) {
                return back()->with('quality_status',
                    'Shipment already saved — nothing changed.');
            }

            return back()->withInput()->with('quality_error',
                'This shipment changed. Refresh the page, then save again.');
        }

        // Edit diye hold/delivered guard bypass hoto: held
        // shipment edit e shipped/delivered kore deya jeto,
        // delivered abar packing, shipped/in-transit abar held.
        // Held theke ber hote Release hold button (packing);
        // same status rekhe baki field edit cholbe.
        $newStatus = $data['status'] ?? $shipment->status;
        // V133: form canonical 'held', DB legacy 'Held' — note-only edit
        // 'Use Release hold first' e atke jeto.
        // V189: 'in transit' vs canonical 'in_transit' ek-i
        // status — separator variant e status-change guard na.
        $newNorm = self::keyNorm($newStatus);
        if ($newNorm !== self::keyNorm($shipment->status)) {
            // V115: pipeline pichone jabe na (in_transit ->
            // planned hole ticks abar editable hoye jeto).
            $order = ['planned' => 0, 'packing' => 1, 'shipped' => 2,
                'in_transit' => 3, 'delivered' => 4];
            // V118: legacy unknown status (jemon dispatched)
            // mane already left — held/pichoner status na,
            // same-status edit ar shamner status cholbe.
            // V129: legacy case/space variant lock bypass korto.
            $curStatus = self::keyNorm($shipment->status);
            $legacyStatus = ! in_array($curStatus,
                Shipment::STATUSES, true);
            $blocked = match (true) {
                $curStatus === 'delivered' =>
                    'Delivered shipment status cannot change.',
                $curStatus === 'held' =>
                    'Shipment is on quality hold. Use Release hold first.',
                // V140: faka status legacy "already left" na —
                // planned/packing er motoi hold hobe.
                $newNorm === 'held'
                    && (in_array($curStatus, ['shipped', 'in_transit'], true)
                        || ($legacyStatus && $curStatus !== '')) =>
                    'This shipment already left — quality hold is not possible now.',
                // V144: faka status planned-er motoi — edit
                // select e planned/packing enable, server eo cholbe.
                $legacyStatus && $curStatus !== ''
                    && in_array($newNorm, ['planned', 'packing'], true) =>
                    'Shipment cannot move back to '.str_replace('_', ' ', $newNorm).'.',
                isset($order[$curStatus], $order[$newNorm])
                    && $order[$newNorm] < $order[$curStatus] =>
                    'Shipment cannot move back to '.str_replace('_', ' ', $newNorm).'.',
                default => null,
            };
            if ($blocked !== null) {
                return back()->withInput()->with('quality_error', $blocked);
            }
        }

        // Create er duplicate guard edit eo: onno shipment er
        // product/destination/status/ETA copy kore duplicate
        // banano jeto. Nijer row bad diye check.
        $eta = array_key_exists('eta', $data)
            ? $data['eta'] : $shipment->eta?->format('Y-m-d');
        $arrival = array_key_exists('arrival_date', $data)
            ? $data['arrival_date'] : $shipment->arrival_date?->format('Y-m-d');
        $keyProduct = $data['product'] ?? $this->twin($shipment->product_name, $shipment->product);
        $keyDestination = array_key_exists('destination', $data)
            ? $data['destination']
            : $this->twin($shipment->destination, $shipment->country);
        $keyOrigin = array_key_exists('origin', $data) ? $data['origin'] : $shipment->origin;
        $keyDeparture = array_key_exists('departure_date', $data)
            ? $data['departure_date']
            : $shipment->departure_date?->format('Y-m-d');
        // V168: status shipped/delivered e gele date lagbe;
        // same-status legacy edit (note) ager motoi cholbe.
        // V169: same-status edit e date faka kore dileo guard
        // cholbe — age shipped row er departure muche fela
        // jeto. Date untouched legacy note edit ek-i cholbe.
        $dateTouched = $keyDeparture
                !== $shipment->departure_date?->format('Y-m-d')
            || $arrival !== $shipment->arrival_date?->format('Y-m-d')
            || $eta !== $shipment->eta?->format('Y-m-d');
        if ((self::keyNorm($newStatus)
                !== self::keyNorm($shipment->status)
                || $dateTouched)
            && ($error = $this->shipmentDateError($newStatus,
                $keyDeparture, $arrival, $eta))) {
            return back()->withInput()->with('quality_error', $error);
        }
        // V116: key field sob unchanged hole duplicate check na —
        // legacy duplicate pair thakle note/date er unrelated
        // edit o atke jeto.
        // V123: status duplicate key te nai (V122), kintu
        // keyUnchanged e chilo — legacy identical pair er
        // status-only edit atke jeto. Note key te ache, kintu
        // keyUnchanged e chilo na — note bodle duplicate
        // banano jeto. Status bad, note jog.
        $keyNote = array_key_exists('note', $data)
            ? $data['note'] : $shipment->note;
        $norm = fn ($v) => \App\Support\TextGuard::normKey($v);
        $keyUnchanged = $norm($keyProduct) === $norm($this->twin($shipment->product_name, $shipment->product))
            && $norm($keyDestination) === $norm($this->twin($shipment->destination, $shipment->country))
            && $norm($keyOrigin) === $norm($shipment->origin)
            && $eta === $shipment->eta?->format('Y-m-d')
            && $keyDeparture === $shipment->departure_date?->format('Y-m-d')
            && $arrival === $shipment->arrival_date?->format('Y-m-d')
            && $norm($keyNote) === $norm($shipment->note);
        if (! $keyUnchanged && $this->shipmentDuplicate(
            $keyProduct, $keyDestination, $newStatus, $eta,
            $shipment->id, $keyOrigin, $keyDeparture, $arrival,
            array_key_exists('note', $data) ? $data['note'] : $shipment->note,
        )) {
            return back()->withInput()->with('quality_error',
                'This shipment is already saved. Change ETA or destination for a new one.');
        }

        // V116: kichu na bodle Save dile false audit row hoto.
        $normValue = fn ($v) => $v instanceof \DateTimeInterface
            ? $v->format('Y-m-d')
            : (($v === '' || $v === null) ? null : (string) $v);
        $unchanged = true;
        foreach ($data as $field => $value) {
            if ($normValue($value) !== $normValue($shipment->{$field})) {
                $unchanged = false;
                break;
            }
        }
        if ($unchanged) {
            return back()->with('quality_status',
                'Shipment already saved — nothing changed.');
        }

        // V115: origin/date/note edit audit e asto na.
        // V155: product twin audit e chilo na — correction e
        // purono product hariye jeto.
        $auditFields = ['product', 'product_name', 'destination', 'country', 'origin', 'status',
            'departure_date', 'arrival_date', 'eta', 'note'];
        // V126: delivered record er product/destination pore
        // bodle deya jeto (tick lock chilo, field na).
        // V155: "ask OM" dead-end chilo — OM/admin correction
        // parbe (status delivered-i thakbe, upore status-change
        // guard ache), Quality ekhono parbe na. Audit niche
        // before/after shohoi hobe.
        $actor = $request->user();
        if (\App\Support\TextGuard::statusKey((string) $shipment->status) === 'delivered'
            && ! ($actor && ($actor->is_admin
                || $actor->isOperationManager()))) {
            return back()->withInput()->with('quality_error',
                'Delivered shipment cannot change. Ask OM if a correction is needed.');
        }
        // V170: legacy contact clean edit audit e raw rekhe
        // dito — text field mask, status/date raw-i.
        $maskShipment = function (array $row) {
            foreach (['product', 'product_name', 'destination',
                'country', 'origin'] as $field) {
                $row[$field] = ContactGuard::mask($row[$field] ?? null);
            }
            $row['note'] = ContactGuard::maskText($row['note'] ?? null);

            return $row;
        };
        $before = $maskShipment($shipment->only($auditFields));
        $shipment->fill($data)->save();

        Audit::log('export.shipment_updated', $shipment, before: $before,
            after: $maskShipment($shipment->only($auditFields)),
            actor: $request->user());

        // V118: edit diye held hole hold audit chilo na —
        // release e planned shipment packing hoye jeto.
        // V136: legacy 'Held' note-edit e false hold audit
        // banto, release e planned er bodle packing hoto.
        if (self::keyNorm($before['status'] ?? '') !== 'held'
            && $shipment->status === 'held') {
            Audit::log('shipment.quality_hold', $shipment,
                before: ['status' => $before['status'] ?? null],
                after: ['status' => 'held'], actor: $request->user());
        }

        return back()->with('quality_status', 'Shipment updated.');
        });
    }

    /**
     * Same shipment already saved? V114: origin/departure/
     * arrival o key te — ek-i product/destination/ETA kintu
     * alada consignment age atke jeto, ETA ar arrival ek
     * dhora hoto.
     */
    protected function shipmentDuplicate(
        ?string $product, ?string $destination, ?string $status,
        ?string $eta, ?int $excludeId = null, ?string $origin = null,
        ?string $departure = null, ?string $arrival = null,
        ?string $note = null, bool $checkNote = true,
    ): bool {
        $key = fn ($v) => \App\Support\TextGuard::normKey($v);
        // V174: displayed twin diyei match hoto — legacy
        // divergent twin (product_name Mango/product
        // Banana, destination UK/country Malaysia) thakle
        // hidden twin diye ek-i consignment abar create
        // hoto. Jekono twin milei duplicate; faka twin
        // match na (duita twin-i faka + incoming faka
        // holei faka match).
        $twinMatch = function ($primary, $fallback, $incoming, $keyFn) {
            $incomingKey = $keyFn($incoming);
            foreach ([$primary, $fallback] as $twin) {
                $twinKey = $keyFn($twin);
                if ($twinKey !== '' && $twinKey === $incomingKey) {
                    return true;
                }
            }

            return $incomingKey === ''
                && $keyFn($primary) === ''
                && $keyFn($fallback) === '';
        };

        // V122: status-specific check chilo — planned theke
        // packing e gele ek-i consignment abar create hoto.
        // Hubhu same product/destination/date/note manei ek-i.
        return Shipment::query()
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))
            // V129: future row ajker create duplicate bole atkato.
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->get()
            // V146: whitespace twin ('   ') display e fallback
            // dekhay, kintu duplicate check e faka key hoto —
            // ek-i consignment abar create hoto.
            // V149: delivered consignment sesh — ek-i product/
            // destination e notun shipment legit (Sales V136
            // motoi, ekhane status param use-i hoto na).
            ->contains(fn ($s) => ! (\App\Support\TextGuard::statusKey((string) $status) !== 'delivered'
                    && \App\Support\TextGuard::statusKey((string) $s->status) === 'delivered')
                // V192: "Green-Chilli" / "Green Chilli"
                // hyphen variant duplicate consignment banto.
                && $twinMatch($s->product_name, $s->product,
                    $product,
                    fn ($v) => \App\Support\TextGuard::nameKey($v))
                // V166: UK/United Kingdom ek-i destination.
                && $twinMatch($s->destination, $s->country,
                    $destination,
                    fn ($v) => \App\Support\TextGuard::countryKey($v))
                // V194: origin punctuation variant duplicate
                // consignment banto.
                && \App\Support\TextGuard::nameKey($s->origin)
                    === \App\Support\TextGuard::nameKey($origin)
                && $s->eta?->format('Y-m-d') === $eta
                && $s->departure_date?->format('Y-m-d') === $departure
                && $s->arrival_date?->format('Y-m-d') === $arrival
                // V119: note alada legit consignment atke jeto
                // (Sales duplicate e note key te chilo).
                && (! $checkNote || $key($s->note) === $key($note)));
    }

    /** V162: tick note e letter/digit, unchanged legacy note chara.
     *  V173: visible/singleLine o ek-i — purono multiline ba
     *  invisible-only note hubhu re-save e tick atke jeto,
     *  letterOrDigit exemption thaka sotteo. Bodlale full rule. */
    protected function tickNoteRule(Request $request, Shipment $shipment,
        \Closure $passes, string $message): \Closure
    {
        return function ($attribute, $value, $fail)
            use ($request, $shipment, $passes, $message) {
            if (! is_string($value) || $passes($value)) {
                return;
            }
            // V189: legacy 'cold chain' row canonical
            // 'cold_chain' lookup e porto na.
            $wantKind = self::keyNorm(is_string($request->input('kind'))
                ? $request->input('kind') : '');
            $wantItem = self::keyNorm(is_string($request->input('item_key'))
                ? $request->input('item_key') : '');
            $existing = ShipmentCheck::query()
                ->where('shipment_id', $shipment->id)
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->get()
                ->first(fn ($c) => self::keyNorm($c->kind) === $wantKind
                    && self::keyNorm($c->item_key) === $wantItem);
            if ($existing?->note !== $value) {
                $fail($message);
            }
        };
    }

    public function toggleCheck(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->guard($request);
        abort_unless(Schema::hasTable('shipment_checks'), 503);

        // V189: 'Step'/'Cold Chain'/'cold-chain' canonical
        // kind/item_key-i — validation e atke jabe na, ar
        // legacy separator row tai reopen hobe (duplicate na).
        foreach (['kind', 'item_key'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => self::keyNorm(
                    $request->input($field))]);
            }
        }

        $validated = $request->validate([
            'kind' => ['required', 'string', 'in:step,document'],
            'item_key' => ['required', 'string', 'max:60'],
            // V120: invisible-only note purono note muche dito.
            // V162: symbol-only note (---) asol note muche
            // dito — letter/digit lagbe, hubhu purono note
            // re-save hole tick atke jabe na.
            'note' => ['nullable', 'string', 'max:500',
                $this->tickNoteRule($request, $shipment,
                    fn ($v) => ! \App\Support\TextGuard::invisibleOnly($v),
                    'Write something visible.'),
                $this->tickNoteRule($request, $shipment,
                    fn ($v) => trim($v) === ''
                        || preg_match('/[\p{L}\p{N}]/u', $v) === 1,
                    'Write a real name with letters or numbers.'),
                $this->tickNoteRule($request, $shipment,
                    fn ($v) => preg_match('/[\x00-\x08\x0A-\x1F\x7F\x{0085}\x{2028}\x{2029}]/u', $v) !== 1,
                    'Write it in one line.')],
            // Form desired state pathay: double submit / stale
            // page e tick ulta hoye jeto na. Na pathale toggle.
            'is_done' => ['nullable', 'boolean'],
            'expected_updated_at' => ['nullable', 'string', 'max:30'],
        ]);
        // V136: TrimStrings skipped for this route so
        // visible() sees invisible-only tick note; trim now.
        $validated = \App\Support\TextGuard::trimValidated($validated);

        $items = $validated['kind'] === 'step' ? Shipment::STEPS : Shipment::DOCUMENTS;
        abort_unless(array_key_exists($validated['item_key'], $items), 422);

        // V118: shipment row lock kore status + tick check abar —
        // ek sathe hold/tick hole purono status e tick boshto.
        return DB::transaction(function () use ($request, $shipment, $validated, $items) {
        // V163: baki writer der moto shared lock age — na hole
        // tick note cross-record split check onno writer er
        // sathe race korto, lock order o ulta hoto.
        \App\Models\User::query()->orderBy('id')->lockForUpdate()->first();
        $shipment = Shipment::query()->whereKey($shipment->id)
            ->lockForUpdate()->firstOrFail();

        if ($shipment->created_at && $shipment->created_at->gt(now())) {
            return back()->with('quality_error', 'Shipment not found. Refresh the page.');
        }

        // Held/delivered shipment er tick bodlano jabe na —
        // hold er moddhe step done dekhano, ba delivered er
        // record pore bodle deya, dutai vul record banay.
        // V129: legacy "Delivered"/"Held " tick lock bypass korto.
        // V189: 'in transit' known status-i, legacy-unknown na.
        $curStatus = self::keyNorm($shipment->status);
        if (in_array($curStatus, ['held', 'delivered'], true)) {
            return back()->withInput()->with('quality_error', $curStatus === 'held'
                ? 'Shipment is on quality hold. Release hold before ticking steps.'
                : 'Delivered shipment steps cannot change.');
        }
        // V167: shipment beriye gele (shipped/in_transit) step
        // record ar bodlano jabe na — grading/packing pore
        // ultale vul record hoto. Document tick ekhono cholbe
        // (BL/AWB pore ashte pare).
        // V171: legacy unknown status (dispatched) o already
        // left — step tick/note lock, document khola.
        if ($validated['kind'] === 'step'
            && (in_array($curStatus, ['shipped', 'in_transit'], true)
                || ($curStatus !== ''
                    && ! in_array($curStatus, Shipment::STATUSES, true)))) {
            return back()->withInput()->with('quality_error',
                'Shipment already left — steps cannot change.');
        }

        // V140: legacy 'Step'/' Grading ' row exact match e
        // porto na — notun duplicate row banto, puronota
        // page e done dekhaito.
        // V189: 'cold chain' separator row-o ek-i tick.
        $check = ShipmentCheck::query()
            ->where('shipment_id', $shipment->id)
            // V129: display newest duplicate dekhay, controller
            // oldest edit korto — tick dead-end hoto.
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->lockForUpdate()->get()
            ->first(fn ($c) => self::keyNorm($c->kind) === $validated['kind']
                && self::keyNorm($c->item_key) === $validated['item_key'])
            ?? new ShipmentCheck([
                'shipment_id' => $shipment->id,
                'kind' => $validated['kind'],
                'item_key' => $validated['item_key'],
            ]);
        // V122: stale page theke note save hole notun note
        // chupchap muche jeto — stamp miliye badha dao.
        // V123: row na thakle blade faka stamp pathay; er
        // majhe onno jon note likhle faka stamp e seta
        // chupchap overwrite hoto. Faka stamp + row ache +
        // alada note holeo stale; ek-i note re-save cholbe.
        // Stamp ekebare na pathale purono form ager motoi.
        if (array_key_exists('note', $validated)
            && array_key_exists('expected_updated_at', $validated)
            && $check->exists
            // V127: legacy row updated_at null hole faka stamp
            // chirodin stale bolto — tick/note kokhonoi hoto na.
            && ((filled($validated['expected_updated_at'] ?? null)
                    && $validated['expected_updated_at'] !== $check->updated_at?->toDateTimeString())
                || (! filled($validated['expected_updated_at'] ?? null)
                    && $check->updated_at !== null))
            && trim((string) ($validated['note'] ?? '')) !== trim((string) ($check->note ?? ''))) {
            return back()->withInput()->with('quality_error',
                'This note changed. Refresh the page, then save again.');
        }
        $wasDone = (bool) $check->is_done;
        // V119: note-only save e is_done na pathale tick ulta
        // hoye jeto. Note thakle state jemon ache temon.
        $desiredDone = array_key_exists('is_done', $validated)
            && $validated['is_done'] !== null
            ? (bool) $validated['is_done']
            : (array_key_exists('note', $validated) ? $wasDone : ! $wasDone);
        // V125: tick form e stamp chilo na — stale page click
        // notun tick+note muche dito (ABA). Stamp pathale ar
        // desired current er ulta hole stale badha; same hole
        // already-done/open no-op nichei ache.
        if (array_key_exists('is_done', $validated)
            && $validated['is_done'] !== null
            && array_key_exists('expected_updated_at', $validated)
            && $desiredDone !== $wasDone
            && ((! $check->exists
                    && filled($validated['expected_updated_at'] ?? null))
                || ($check->exists
                    && ((filled($validated['expected_updated_at'] ?? null)
                            && $validated['expected_updated_at']
                                !== $check->updated_at?->toDateTimeString())
                        || (! filled($validated['expected_updated_at'] ?? null)
                            && $check->updated_at !== null))))) {
            return back()->withInput()->with('quality_error',
                'This step changed. Refresh the page, then tap again.');
        }
        // V108: tick note e ContactGuard chilo na, clear o hoto na.
        $newNote = $check->note;
        if (array_key_exists('note', $validated)) {
            if (ContactGuard::contains($validated['note'] ?? null)) {
                return back()->withInput()->with('quality_error',
                    'Do not put a phone number or email in a step note.');
            }
            // V140: tick note shipment field er sathe bhag kore
            // phone/email banano jeto (product "Mango 01712" +
            // note "345678") — page e eksathe dekhaito. Note
            // prothom ba sesh ongsho, duita order ei check.
            $shipmentFields = [
                $this->twin($shipment->product_name, $shipment->product),
                $this->twin($shipment->destination, $shipment->country),
                $shipment->origin, $shipment->note,
            ];
            // V144: onno tick note / done-by naam er satheo bhag
            // kora jeto (ek note "01712", porer note "345678") —
            // page e sob tick eksathe dekhay, sibling shoho check.
            // Nijer row bad (note bodlano hocche); ek-i kind/item
            // er purono duplicate o bad, page e notun tai dekhay.
            $siblings = ShipmentCheck::query()
                ->where('shipment_id', $shipment->id)
                ->with('doneBy:id,name')
                ->orderByDesc('updated_at')->orderByDesc('id')
                ->get()
                ->reject(fn ($c) => self::keyNorm($c->kind)
                        === $validated['kind']
                    && self::keyNorm($c->item_key)
                        === $validated['item_key'])
                ->unique(fn ($c) => self::keyNorm($c->kind)
                    .'|'.self::keyNorm($c->item_key));
            $siblingNotes = $siblings->pluck('note')->all();
            // V145: QC note er sathe bhag koreo tick note e
            // contact banano jeto — ek-i page e duitai dekha jay.
            $qcNotes = QualityCheck::query()
                ->where('shipment_id', $shipment->id)
                ->pluck('note')->all();
            // V152: onno shipment er tick/QC note er satheo
            // bhag kora jeto (du shipment e 01712 / 345678) —
            // recent note pool diye pair check, bounded.
            // V153: pool e sudhu note chilo — onno shipment/QC
            // product e 01712 thakle tick note 345678 save hoto.
            // V175: tick write pool o 50 theke 500 (BD motoi).
            $crossNotes = [
                ...ShipmentCheck::query()
                    ->where('shipment_id', '!=', $shipment->id)
                    ->whereNotNull('note')
                    ->orderByDesc('id')->limit(500)
                    ->pluck('note')->all(),
                ...QualityCheck::query()
                    ->orderByDesc('id')->limit(500)
                    ->get(['product', 'grade', 'note'])
                    ->flatMap(fn ($c) => [$c->product, $c->grade, $c->note])
                    ->all(),
                ...Shipment::query()
                    ->whereKeyNot($shipment->id)
                    ->orderByDesc('id')->limit(500)->get()
                    // V188: hidden twin-o pool e.
                    ->flatMap(fn ($s) => [
                        $s->product_name, $s->product,
                        $s->destination, $s->country,
                        $s->origin, $s->note])
                    ->all(),
            ];
            $byNames = $siblings
                ->filter(fn ($c) => $c->is_done)
                ->map(fn ($c) => $c->doneBy?->name)->all();
            if ($check->is_done) {
                $byNames[] = $check->doneBy?->name;
            }
            // Note ta page er baki lekhar sathe bhag kora kina:
            // shipment field + sibling note jora, ar prottek
            // sibling note / done-by naam er sathe alada jorao
            // (majhe onno lekha thakleo duita ongsho dekha jay).
            $noteSplit = function (?string $note) use (
                $shipment, $shipmentFields, $siblingNotes, $byNames,
                $qcNotes, $crossNotes) {
                if (! filled($note)) {
                    return false;
                }
                // Ekta ongsho nijei contact-like hole display
                // masked; seta bad diye baki jora check koro,
                // na hole splitContact puro check-i skip korto.
                $parts = array_values(array_filter(
                    [...$shipmentFields, ...$siblingNotes, ...$qcNotes],
                    fn ($t) => ! ContactGuard::contains(
                        $t === null ? null : (string) $t)));
                if ($this->splitContact([...$parts, $note])
                    || $this->splitContact([$note, ...$parts])) {
                    return true;
                }
                foreach ([...$siblingNotes, ...$byNames, ...$qcNotes,
                    ...$crossNotes] as $other) {
                    if ($this->splitContact([$other, $note])
                        || $this->splitContact([$note, $other])) {
                        return true;
                    }
                }
                // V176: cross pool er dui fragment + notun
                // note mile tin tukro contact holeo badha
                // (purono note masked-blank keep eo ek-i).
                if ($this->crossTripleSplit([$note], $crossNotes)) {
                    return true;
                }
                // V184: tick write pool e QA/BD/contact/quote/
                // task chilo na — QA title e 01712 thakle tick
                // note e 345678 save hoto, Quality page e duita
                // section mile full number hoto. Shipment
                // write er ek-i guard pool (pair + triple).
                if ($this->crossShipmentSplit([$note],
                    $shipment->id)) {
                    return true;
                }

                return false;
            };
            if (filled($validated['note'] ?? null)
                && $noteSplit($validated['note'])) {
                return back()->withInput()->with('quality_error',
                    'Do not put a phone number or email in a step note.');
            }
            $newNote = filled($validated['note'] ?? null)
                ? trim($validated['note']) : null;
            // V119: masked legacy note input faka dekhay —
            // faka save e asol note muche jeto.
            // V143: split-masked tick note o faka input e ashe
            // (note nije contact na, shipment field er sathe
            // jora) — faka save e keep, muche jabe na.
            // V144: sibling note / done-by naam er karone
            // split-masked holeo ek-i keep.
            if ($newNote === null && (ContactGuard::contains($check->note)
                || $noteSplit($check->note))) {
                $newNote = $check->note;
            }
        }
        // V116: same state + same note abar pathale (double
        // submit) save/audit hobe na — false audit row hoto.
        if ($desiredDone === $wasDone
            && ($newNote === $check->note || (empty($newNote) && empty($check->note)))) {
            // V182: ek-i note abar save hole note kotha-i
            // flash e, done/open na.
            $noteOnlySame = array_key_exists('note', $validated)
                && ! array_key_exists('is_done', $validated)
                && filled($newNote);

            return back()->with('quality_status',
                $items[$validated['item_key']].($noteOnlySame
                    ? ' note already saved.'
                    : ($desiredDone ? ' already done.' : ' already open.')));
        }
        // V157: note edit/reopen e purono note hariye jeto,
        // audit eo chilo na — before snapshot rakho.
        $oldTickNote = $check->note;
        $tickBefore = [
            'done' => (bool) $check->is_done,
            'note' => \App\Support\ContactGuard::maskText($check->note),
            'done_by' => $check->done_by,
        ];
        $check->is_done = $desiredDone;
        // V140: legacy casing save ei canonical hoye heal hobe.
        $check->kind = $validated['kind'];
        $check->item_key = $validated['item_key'];
        $check->note = $newNote;
        // V117: reopen e purono note theke jeto, pore onno
        // jon re-tick korle note tar name e dekhaito.
        if (! $desiredDone && $wasDone
            && ! array_key_exists('note', $validated)) {
            $check->note = null;
        }
        // Same state abar pathale (double submit) ke/kokhon
        // done koreche seta bodlabe na.
        if ($check->is_done && ! $wasDone) {
            $check->done_by = $request->user()->id;
            $check->done_at = now();
        } elseif (! $check->is_done) {
            $check->done_by = null;
            $check->done_at = null;
        }
        try {
            // V146: canonical row + legacy padded duplicate
            // duitai thakle padded ta canonical kore save
            // unique index e atke jeto — refresh eo hoto na.
            // Onno duplicate row muche ekta-i rakho.
            if ($check->exists) {
                // V189: separator duplicate-o ekta-i thakbe.
                $duplicateIds = ShipmentCheck::query()
                    ->where('shipment_id', $shipment->id)
                    ->whereKeyNot($check->id)
                    ->get(['id', 'kind', 'item_key'])
                    ->filter(fn ($c) => self::keyNorm($c->kind)
                            === $validated['kind']
                        && self::keyNorm($c->item_key)
                            === $validated['item_key'])
                    ->pluck('id');
                if ($duplicateIds->isNotEmpty()) {
                    ShipmentCheck::query()
                        ->whereIn('id', $duplicateIds)->delete();
                }
            }
            $check->save();
        } catch (\Illuminate\Database\QueryException $e) {
            // V117: ek-i step duijon prothom tick korle unique
            // violation e 500 hoto.
            // V118: sudhu unique violation, ar saved row er
            // state/note intent er soman holei already-saved;
            // na hole error (input shoho), onno DB error lukano na.
            $saved = $this->isUniqueViolation($e)
                ? ShipmentCheck::query()
                    ->where('shipment_id', $shipment->id)
                    ->orderByDesc('updated_at')->orderByDesc('id')
                    ->get()
                    ->first(fn ($c) => self::keyNorm($c->kind)
                            === $validated['kind']
                        && self::keyNorm($c->item_key)
                            === $validated['item_key'])
                : null;
            if ($saved && (bool) $saved->is_done === $desiredDone
                && (empty($saved->note) && empty($check->note)
                    || $saved->note === $check->note)) {
                return back()->with('quality_status',
                    $items[$validated['item_key']].' already saved by someone else.');
            }
            report($e);

            return back()->withInput()->with('quality_error',
                $items[$validated['item_key']].' could not be saved. Refresh the page, then try again.');
        }

        Audit::log('export.check_toggled', $shipment,
            before: $tickBefore,
            after: ['kind' => $validated['kind'], 'item' => $validated['item_key'],
                'done' => $check->is_done,
                'note' => \App\Support\ContactGuard::maskText($check->note),
                'done_by' => $check->done_by],
            actor: $request->user());

        // V181: note-only save e done/reopened flash vul
        // bujhaito — tick bodlay nai, sudhu note save.
        $noteOnly = array_key_exists('note', $validated)
            && ! array_key_exists('is_done', $validated);

        // V182: note clear hole 'saved' na, 'cleared'.
        $noteCleared = $noteOnly && empty($check->note)
            && filled($oldTickNote ?? null);

        return back()->with('quality_status',
            $items[$validated['item_key']].($noteCleared
                ? ' note cleared.'
                : ($noteOnly
                    ? ' note saved.'
                    : ($check->is_done ? ' done.' : ' reopened.'))));
        });
    }

    public function storeQualityCheck(Request $request): RedirectResponse
    {
        $this->guard($request);
        abort_unless(Schema::hasTable('quality_checks'), 503);

        $validated = $request->validate([
            // V154: bool/float shipment_id/score 1 hoye jeto.
            'shipment_id' => ['nullable', 'integer', \App\Support\TextGuard::integerValue(), 'bail', 'exists:shipments,id'], // V158: nested array id te exists 500 dito
            // V117: shipment pick korle product page-i jane,
            // hubohu type korte hoto. Faka hole shipment theke.
            // V119: Sales shipment product 180 — QC 160 te
            // derived product crash/reject hoto.
            'product' => ['nullable', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            // V120: invisible-only grade/note blank record hoto.
            'grade' => ['nullable', 'string', 'max:60', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit(), \App\Support\TextGuard::singleLine()],
            // V146: hold er karon chara team bujhto na ki
            // thik korte hobe — hold hole note lagbei.
            // V150: symbol-only note (./---) hold er karon
            // hote pare na — letter/digit lagbei.
            'note' => ['nullable', 'string', 'max:1000',
                \App\Support\TextGuard::visible(),
                \App\Support\TextGuard::letterOrDigit(),
                \App\Support\TextGuard::singleLine(), // V160
                Rule::requiredIf(fn () => $request->input('decision') === 'hold')],
            'decision' => ['required', 'string', 'in:pass,hold'],
            'score' => ['nullable', 'integer', \App\Support\TextGuard::integerValue(), 'min:1', 'max:5'],
        ]);
        // TrimStrings skipped for this route (bootstrap/app.php)
        // so visible() sees invisible-only grade; trim now.
        $validated = \App\Support\TextGuard::trimValidated($validated);

        // V105: Sales/BD shipment guard er moto ekhaneo — phone/
        // email likhle Sales page e sobai dekhto.
        foreach (['product', 'grade', 'note'] as $field) {
            if (ContactGuard::contains($validated[$field] ?? null)) {
                throw ValidationException::withMessages([
                    $field => 'Do not add phone or email in quality details.',
                ]);
            }
        }

        // V118: actor + linked shipment lock kore duplicate/
        // hold check abar — ek sathe double submit/hold race
        // purono snapshot e pass hoto.
        // V123: duplicate check ekhon cross-user, tai nijer
        // row lock e hobe na — shipment create er moto shared
        // first-user lock, duijon ek sathe submit korle serial.
        return DB::transaction(function () use ($request, $validated) {
        \App\Models\User::query()->orderBy('id')->lockForUpdate()->first();
        $lockedShipment = ! empty($validated['shipment_id'])
            ? Shipment::query()->whereKey($validated['shipment_id'])
                ->lockForUpdate()->first()
            : null;

        // V126: future shipment e QC link hole product/
        // destination history label e beriye jeto.
        if ($lockedShipment && $lockedShipment->created_at
            && $lockedShipment->created_at->gt(now())) {
            throw ValidationException::withMessages([
                'shipment_id' => 'Shipment not found. Refresh the page.',
            ]);
        }

        // V128: blade delivered bad dito, kintu stale form /
        // direct POST e delivered shipment eo QC save hoto.
        if ($lockedShipment
            && \App\Support\TextGuard::statusKey((string) $lockedShipment->status)
                === 'delivered') {
            throw ValidationException::withMessages([
                'shipment_id' => 'Delivered shipment cannot take a new quality check. Refresh the page.',
            ]);
        }

        // V156: twin ekta '---'/contact-like hole bhalo twin
        // thakleo QC dead-end loop hoto — usable twin age.
        $usableProduct = function ($shipment) {
            foreach ([$shipment?->product_name,
                    $shipment?->product] as $candidate) {
                // V163: CRLF/control wala legacy twin typed
                // product er singleLine guard bypass kore QC
                // te dhukto — bhalo twin nao, trim kore dao.
                if (trim((string) $candidate) !== ''
                    && ! ContactGuard::contains($candidate)
                    && ! \App\Support\TextGuard::invisibleOnly($candidate)
                    && preg_match('/[\x00-\x08\x0A-\x1F\x7F\x{0085}\x{2028}\x{2029}]/u',
                        (string) $candidate) !== 1
                    && preg_match('/[\p{L}\p{N}]/u',
                        (string) $candidate) === 1) {
                    return preg_replace(
                        '/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u',
                        '', (string) $candidate)
                        ?? trim((string) $candidate);
                }
            }

            return null;
        };

        if (empty($validated['product'])) {
            // V146: whitespace product_name derive hole QC
            // dead-end hoto — trim kore fallback nao.
            $validated['product'] = $usableProduct($lockedShipment)
                ?? (trim((string) $lockedShipment?->product_name) !== ''
                    ? $lockedShipment->product_name
                    : $lockedShipment?->product);
            if (empty($validated['product'])) {
                throw ValidationException::withMessages([
                    'product' => 'Write the product, or pick a shipment.',
                ]);
            }
            // V118: derived product e guard chilo na — legacy
            // shipment product contact-like hole QC te save hoye
            // sob page e beriye jeto. Derive er pore abar check.
            // V131: '---'/invisible derived product o blank QC
            // row banato — typed product er guard ekhaneo.
            // V163: duita twin-i CRLF/control hole fallback
            // malformed tai nito — fix-first error dao.
            if (ContactGuard::contains($validated['product'])
                || \App\Support\TextGuard::invisibleOnly($validated['product'])
                || preg_match('/[\x00-\x08\x0A-\x1F\x7F\x{0085}\x{2028}\x{2029}]/u',
                    (string) $validated['product']) === 1
                || ! preg_match('/[\p{L}\p{N}]/u', (string) $validated['product'])) {
                throw ValidationException::withMessages([
                    'product' => 'Fix the shipment product first, then save the quality check.',
                ]);
            }
        }

        // V110: product ar linked shipment alada hole bhul
        // shipment hold hoye jeto. Mismatch hole reject.
        if (! empty($validated['shipment_id'])) {
            $linked = $lockedShipment;
            $norm = fn ($v) => \App\Support\TextGuard::normKey($v);
            // V115: page product_name dekhay, check product diye
            // hoto — displayed name copy korlei reject hoto.
            // V156: usable twin diyei mismatch check.
            $linkedProduct = $usableProduct($linked)
                ?? (trim((string) $linked?->product_name) !== ''
                    ? $linked->product_name : $linked?->product);
            // V131: linked product faka hole typed product-i
            // cholbe — age mismatch bole dead end hoto.
            // V193: hyphen/punctuation variant ek-i product.
            if ($linked && $norm($linkedProduct) !== ''
                && \App\Support\TextGuard::nameKey($linkedProduct)
                    !== \App\Support\TextGuard::nameKey($validated['product'])) {
                throw ValidationException::withMessages([
                    // V118: legacy linked product contact-like
                    // hole error message ei beriye jeto.
                    // V155: masked hole user janto na ki likhbe —
                    // Product faka korlei linked product bosbe,
                    // seta bole dao.
                    'product' => 'Product does not match the linked shipment ('.ContactGuard::mask($linkedProduct).'). Clear Product to use the linked shipment product, or fix one of them.',
                ]);
            }
        }

        // V139: product/grade/note e bhag kora phone/email.
        // V140: linked shipment er destination/origin o jora
        // check e — QC history te shipment label shoho
        // dekhay, bhag kora contact jora lege jeto.
        $qcFields = [$validated['product'],
            $validated['grade'] ?? null, $validated['note'] ?? null];
        // V145: shipment note + tick note er satheo QC note
        // bhag kora jeto — linked field e seguloo.
        $linkedFields = [
            $this->twin($lockedShipment?->destination, $lockedShipment?->country),
            $lockedShipment?->origin,
            $lockedShipment?->note,
            ...($lockedShipment ? ShipmentCheck::query()
                ->where('shipment_id', $lockedShipment->id)
                ->pluck('note')->all() : []),
            ...($lockedShipment ? QualityCheck::query()
                ->where('shipment_id', $lockedShipment->id)
                ->pluck('note')->all() : []),
        ];
        if ($this->splitContact([...$qcFields, ...$linkedFields])
            || $this->splitContact([...$linkedFields, ...$qcFields])) {
            throw ValidationException::withMessages([
                'note' => 'Do not add phone or email in quality details.',
            ]);
        }
        // V152: duita unlinked QC note e bhag (01712 /
        // 345678) Latest QC list e eksathe full number
        // hoto — recent QC/tick note pool diye pair check.
        // V153: sudhu note na — product/grade fragment o cross
        // check, pool e QC product/grade + shipment field o.
        // V175: QC write pool o 50 theke 500 (BD motoi).
        $crossNotes = [
            ...QualityCheck::query()
                ->orderByDesc('id')->limit(500)
                ->get(['product', 'grade', 'note'])
                ->flatMap(fn ($c) => [$c->product, $c->grade, $c->note])
                ->all(),
            ...ShipmentCheck::query()->whereNotNull('note')
                ->orderByDesc('id')->limit(500)
                ->pluck('note')->all(),
            ...Shipment::query()
                ->when($lockedShipment,
                    fn ($q) => $q->whereKeyNot($lockedShipment->id))
                ->orderByDesc('id')->limit(500)->get()
                // V188: hidden twin-o pool e.
                ->flatMap(fn ($s) => [
                    $s->product_name, $s->product,
                    $s->destination, $s->country,
                    $s->origin, $s->note])
                ->all(),
        ];
        foreach ($qcFields as $field) {
            if (! filled($field)) {
                continue;
            }
            foreach ($crossNotes as $other) {
                if ($this->splitContact([$other, $field])
                    || $this->splitContact([$field, $other])) {
                    throw ValidationException::withMessages([
                        'note' => 'Do not add phone or email in quality details.',
                    ]);
                }
            }
        }
        // V176: tick er motoi cross triple — dui purono
        // fragment + notun QC field mile contact hole badha.
        if ($this->crossTripleSplit($qcFields, $crossNotes)) {
            throw ValidationException::withMessages([
                'note' => 'Do not add phone or email in quality details.',
            ]);
        }
        // V184: QC write pool eo QA/BD/contact/quote/task
        // chilo na — QA title e 01712 thakle QC note e
        // 345678 save hoto. Shipment write er ek-i guard
        // pool (pair + triple), tick er motoi.
        if ($this->crossShipmentSplit($qcFields,
            $lockedShipment?->id)) {
            throw ValidationException::withMessages([
                'note' => 'Do not add phone or email in quality details.',
            ]);
        }

        // V106: double submit e ek-i quality check duibar record
        // hoto, hold o duibar. Sesh 10 minute e same user +
        // product + shipment + decision hole badha.
        // V123: checked_by scope chilo — onno jon ek-i check
        // dile duplicate hoto (OM + Quality duijonei submit).
        // Scope bad: hubhu ek-i check ke dileo duplicate.
        $duplicates = QualityCheck::query()
            // V143: legacy 'Pass'/' Hold ' exact match e porto
            // na — duplicate QC save hoye jeto.
            // V215: fullwidth pass SQL prefilter miss korto —
            // 10-min scope choto, PHP statusKey filter niche.
            // V125: future QC identical check atke rakhto.
            ->whereBetween('created_at', [now()->subMinutes(10), now()])
            ->when($validated['shipment_id'] ?? null,
                fn ($q, $id) => $q->where('shipment_id', $id),
                fn ($q) => $q->whereNull('shipment_id'))
            ->get()
            // V114: grade/score/note alada hole notun check
            // (score 2 -> fix -> 5) atke jeto; double-space
            // product abar duplicate bypass korto.
            ->filter(fn ($c) => \App\Support\TextGuard::statusKey((string) $c->decision)
                    === $validated['decision']
                && \App\Support\TextGuard::nameKey($c->product)
                    === \App\Support\TextGuard::nameKey($validated['product'])
                && \App\Support\TextGuard::normKey($c->grade)
                    === \App\Support\TextGuard::normKey($validated['grade'] ?? null)
                && (int) ($c->score ?? 0) === (int) ($validated['score'] ?? 0)
                && \App\Support\TextGuard::normKey($c->note)
                    === \App\Support\TextGuard::normKey($validated['note'] ?? null));
        // V151: hold -> OM release -> 10 minute er moddhe ek-i
        // hold abar dile "already saved" bolto, kintu shipment
        // held hoto na. Shipment ekhon planned/packing/faka
        // hole duplicate na, notun check save hoye hold bosbe.
        $reHold = $validated['decision'] === 'hold'
            && $lockedShipment
            && in_array(self::keyNorm($lockedShipment->status),
                ['planned', 'packing', ''], true);
        // V158: pass -> hold -> release -> hubohu pass abar
        // dile ager pass duplicate bole atke jeto, othocho
        // majhe hold decision hoyeche. Duplicate tai sesh QC
        // na hole (majhe onno decision) notun check cholbe;
        // hubohu double-submit e duplicate-i sesh, badha thakbe.
        $intervening = false;
        if ($duplicates->isNotEmpty()) {
            $latestQc = QualityCheck::query()
                ->where(fn ($q) => $q->whereNull('created_at')
                    ->orWhere('created_at', '<=', now()))
                ->when($validated['shipment_id'] ?? null,
                    fn ($q, $id) => $q->where('shipment_id', $id),
                    fn ($q) => $q->whereNull('shipment_id'))
                ->orderByDesc('id')->get()
                ->first(fn ($c) => ! empty($validated['shipment_id'])
                    || \App\Support\TextGuard::nameKey($c->product)
                        === \App\Support\TextGuard::nameKey($validated['product']));
            $intervening = $latestQc
                && ! $duplicates->contains('id', $latestQc->id);
            // V159: hold button (toggleHold) QC row
            // banay na, sudhu audit — pass -> hold ->
            // release -> hubhu pass duplicate bole
            // atke jeto. Majhe release audit thakle
            // notun check cholbe.
            // V174: sudhu hold audit intervening na —
            // prothom hold QC nijei oi audit lekhe,
            // tai hubhu hold resubmit duplicate QC
            // baniye dito. Release-i asol majher ghotona.
            if (! $intervening && ! empty($validated['shipment_id'])) {
                $dupAt = $duplicates->max('created_at');
                $intervening = $dupAt && \App\Models\AuditLog::query()
                    ->where('action', 'shipment.quality_hold_released')
                    ->where('subject_type',
                        \App\Models\Shipment::class)
                    ->where('subject_id', $validated['shipment_id'])
                    // Same-second hold/release o dhora
                    // hobe — timestamp second precision.
                    ->where('created_at', '>=', $dupAt)
                    ->exists();
            }
        }
        if ($duplicates->isNotEmpty() && ! $reHold && ! $intervening) {
            return back()->withInput()->with('quality_error',
                'This quality check is already saved.');
        }

        $check = QualityCheck::create($validated + ['checked_by' => $request->user()->id]);

        // Hold decision linked shipment e o boshe — packing/planned
        // holei, delivered/shipped status noshto na kore.
        $holdApplied = false;
        $alreadyHeld = false;
        if ($validated['decision'] === 'hold' && $check->shipment_id) {
            $shipment = $lockedShipment;
            $shipStatus = self::keyNorm($shipment?->status);
            if ($shipment && $shipStatus === 'held') {
                $alreadyHeld = true;
            // V140: faka legacy status eo hold bosbe
            // (planned/packing er motoi, ber hoy ni).
            } elseif ($shipment && in_array($shipStatus, ['planned', 'packing', ''], true)) {
                $preHoldStatus = $shipment->status;
                $shipment->status = 'held';
                $shipment->save();
                $holdApplied = true;
                // V117: release e pre-hold status ferot pete
                // toggleHold er motoi audit.
                Audit::log('shipment.quality_hold', $shipment,
                    before: ['status' => $preHoldStatus],
                    after: ['status' => 'held'], actor: $request->user());
            }
        }

        // V117: audit e shipment/hold chilo na — status
        // bodol audit theke bojha jeto na.
        Audit::log('export.quality_check', $check,
            after: ['product' => $check->product, 'decision' => $check->decision,
                'score' => $check->score, 'shipment_id' => $check->shipment_id,
                'hold_applied' => $holdApplied, 'already_held' => $alreadyHeld],
            actor: $request->user());

        // V108: shipment chole gele hold boshe na, kintu age
        // "on hold" bolto — vul bishwas.
        // V109: age thekei held hole "already left" bolto, ar
        // shipment link na thakleo "on hold" claim korto.
        // V115: held shipment e pass dileo hold theke jay —
        // age sudhu "pass" bolto, user mone korto clear.
        $passStillHeld = $check->decision === 'pass' && $check->shipment_id
            && Shipment::whereKey($check->shipment_id)
                ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'held'")->exists();

        return back()->with('quality_status', match (true) {
            $passStillHeld =>
                'Quality check saved — pass. Shipment is still on quality hold; use Release hold to clear it.',
            $check->decision === 'pass' => 'Quality check saved — pass.',
            $holdApplied => 'Quality check saved — on hold.',
            $alreadyHeld => 'Quality check saved — shipment already on hold.',
            ! $check->shipment_id =>
                'Quality check saved — hold decision, no shipment linked.',
            default =>
                'Quality check saved — shipment already left, hold not applied.',
        });
        });
    }

    protected function shipmentData(Request $request, bool $partial = false, ?Shipment $existing = null): array
    {
        $req = $partial ? 'sometimes' : 'required';
        // V174: page displayed twin prefill kore
        // (product_name/destination, faka hole
        // product/country), kintu exemption hidden
        // twin er sathe milto — legacy multiline/
        // symbol-only displayed value hubhu pathaleo
        // ETA-only edit atke jeto. Displayed value-i
        // exemption er vitti; bodlano value te full rule.
        $displayed = $existing ? [
            'product' => $this->twin($existing->product_name,
                $existing->product),
            'destination' => $this->twin($existing->destination,
                $existing->country),
            'origin' => $existing->origin,
            'note' => $existing->note,
        ] : [];
        $sameAsDisplayed = fn (string $field) => $partial && $existing
            && is_string($request->input($field))
            && $request->input($field) === ($displayed[$field] ?? null);
        // V150: legacy destination 101-120 char (column
        // 120, country sync 100) unchanged rekhe ETA edit
        // korte gelei max:100 e puro save atke jeto.
        // Hubhu ek-i value ele validation relax, pore field
        // bad diye keep — country sync o hobe na. Bodlano
        // destination e max:100 ek-i thakbe.
        $keepLongDestination = $sameAsDisplayed('destination')
            && mb_strlen((string) $displayed['destination']) > 100;
        // V159: single-line field e CRLF/control dhukto.
        // Legacy CRLF value hubhu unchanged ele edit
        // atke jabe na (keepLongDestination pattern).
        $singleLineUnlessSame = fn (string $field) => $sameAsDisplayed($field)
            ? [] : [\App\Support\TextGuard::singleLine()];
        // V162: symbol-only note asol note muche dito;
        // hubhu purono note unchanged ele edit cholbe.
        $letterOrDigitUnlessSame = fn (string $field) => $sameAsDisplayed($field)
            ? [] : [\App\Support\TextGuard::letterOrDigit()];
        // V174: invisible-only legacy origin/note hubhu
        // re-save eo visible() e atke jeto.
        $visibleUnlessSame = fn (string $field) => $sameAsDisplayed($field)
            ? [] : [\App\Support\TextGuard::visible()];
        $validated = $request->validate([
            // V119: edit e product masked-blank hole required
            // validation e atke jeto, kono edit-i hoto na.
            // Faka product mane keep (niche keep logic).
            'product' => $partial
                ? ['sometimes', 'nullable', 'string', 'max:180', ...$visibleUnlessSame('product'), ...$letterOrDigitUnlessSame('product'), ...$singleLineUnlessSame('product')]
                : [$req, 'string', 'max:180', ...$visibleUnlessSame('product'), ...$letterOrDigitUnlessSame('product'), ...$singleLineUnlessSame('product')],
            // V106: destination country (varchar 100) te sync hoy —
            // 101-120 char hole MySQL strict 500 crash hoto.
            // V120: invisible-only destination/origin/note
            // purono lekha muche dito; faka clear cholbe.
            'destination' => $keepLongDestination
                ? ['nullable', 'string', 'max:1000']
                : ['nullable', 'string', 'max:100', ...$visibleUnlessSame('destination'), ...$letterOrDigitUnlessSame('destination'), ...$singleLineUnlessSame('destination')],
            'origin' => ['nullable', 'string', 'max:120', ...$visibleUnlessSame('origin'), ...$letterOrDigitUnlessSame('origin'), ...$singleLineUnlessSame('origin')],
            // V136: legacy out-of-range date unchanged rekhe
            // note/status edit cholbe (create e strict).
            'departure_date' => ['nullable', DateInput::dayOrSame(
                $partial ? $existing?->departure_date?->format('Y-m-d') : null)],
            'arrival_date' => ['nullable', DateInput::dayOrSame(
                $partial ? $existing?->arrival_date?->format('Y-m-d') : null)],
            'eta' => ['nullable', DateInput::dayOrSame(
                $partial ? $existing?->eta?->format('Y-m-d') : null)],
            'note' => ['nullable', 'string', 'max:500', ...$visibleUnlessSame('note'), ...$letterOrDigitUnlessSame('note'), ...$singleLineUnlessSame('note')], // V160
            // V116: legacy status unchanged rekhe edit cholbe
            // (blade current status option dekhay, kintu save
            // validation e atke jeto).
            'status' => ['nullable', 'string', Rule::in(array_values(array_filter(
                [...Shipment::STATUSES, $existing?->status,
                    ContactGuard::statusToken($existing?->status, Shipment::STATUSES)])))],
        ]);
        // TrimStrings skipped on shipment update (bootstrap/app.php)
        // so visible() sees invisible-only destination; trim now.
        $validated = \App\Support\TextGuard::trimValidated($validated);
        // V150: unchanged lomba destination keep — field
        // bad, tai country (varchar 100) sync o hobe na.
        if ($keepLongDestination) {
            unset($validated['destination']);
        }
        // V174: hubhu displayed value field bad — na hole
        // trim e invisible-only null hoye hidden twin
        // (country) sync e muche jeto, origin/note o
        // clear hoto. V155 twin-keep er-i bistar.
        foreach (['product', 'destination', 'origin', 'note'] as $field) {
            if ($sameAsDisplayed($field)) {
                unset($validated[$field]);
            }
        }

        // V119: legacy status token ele current status-i thakbe.
        if ($existing && ContactGuard::statusMatches(
            $validated['status'] ?? null, $existing->status, Shipment::STATUSES)) {
            $validated['status'] = $existing->status;
        }

        // V119: masked edit input faka dekhay (contact-like
        // legacy value) — unrelated save e destination/origin/
        // note chupchap muche jeto. Faka + existing contact-like
        // hole field ta pathano hoyni dhore nao.
        // V143: split-masked row (field e bhag kora contact)
        // te destination/origin/note input faka ashe, kintu
        // field nije contact-like na bole keep hoto na —
        // ETA-only save e asol value muche jeto. Row split
        // hole faka mane keep (page maskSplitRow order ei,
        // ulta order shoho).
        $existingFields = $existing ? [
            $this->twin($existing->product_name, $existing->product),
            $this->twin($existing->destination, $existing->country),
            $existing->origin, $existing->note,
        ] : [];
        // V148: tick note check er baire chilo — tick e
        // '345678' thakle product 'Mango 01712' edit save hoye
        // page e Hidden/blank dekhaito. QC note er moto tick
        // note o related note hishebe check e dhoro.
        $relatedNotes = $existing ? [
            ...QualityCheck::query()
                ->where('shipment_id', $existing->id)
                ->pluck('note')->all(),
            ...ShipmentCheck::query()
                ->where('shipment_id', $existing->id)
                ->orderByDesc('id')->limit(100)
                ->pluck('note')->all(),
            // V157: tick done-by naam er karone split-masked
            // destination/origin/note input faka asto, kintu
            // keep check e naam chilo na — ETA-only save e
            // asol value muche jeto.
            ...ShipmentCheck::query()
                ->where('shipment_id', $existing->id)
                ->where('is_done', true)
                ->with('doneBy:id,name')
                ->orderByDesc('id')->limit(100)
                ->get()
                ->map(fn ($c) => $c->doneBy?->name)->all(),
        ] : [];
        $splitExisting = $existing
            && ($this->splitContact([...$existingFields, ...$relatedNotes])
                || $this->splitContact([...$relatedNotes, ...$existingFields]));
        if ($partial && $existing) {
            foreach (['destination', 'origin', 'note'] as $field) {
                if (! array_key_exists($field, $validated)
                    || filled($validated[$field] ?? null)) {
                    continue;
                }
                // V154: onno shipment/QC/tick record er sathe
                // bhag kora half hole page input faka dekhay
                // (cross-mask), kintu keep sudhu nijer row
                // split holei hoto — ETA-only save e asol
                // destination/origin/note muche jeto. Product
                // er moto cross-pair holeo faka mane keep.
                $existingValue = $field === 'destination'
                    ? $this->twin($existing->destination,
                        $existing->country)
                    : $existing->{$field};
                if ($splitExisting
                    || ContactGuard::contains($existing->{$field})
                    // V136: destination faka, country te
                    // contact-like legacy value — blank save
                    // e country sync hoye muche jeto.
                    || ($field === 'destination'
                        && ContactGuard::contains($existing->country))
                    || (filled($existingValue)
                        && $this->crossShipmentSplit(
                            [$existingValue], $existing->id))) {
                    unset($validated[$field]);
                }
            }
            // Product masked hole input faka — required bole
            // validation ei atke jeto; faka product keep hobe
            // (niche product/status keep logic ache, kintu
            // validation agei fail korto tai ekhane pouchay na
            // jodi product pathano hoy faka).
        }

        // V105: shipment field e buyer phone/email na (Sales guard
        // V102) — ekhan theke likhle Sales/BD page e dekha jeto,
        // ar Sales update o atke jeto.
        foreach (['product', 'destination', 'origin', 'note'] as $field) {
            if (ContactGuard::contains($validated[$field] ?? null)) {
                throw ValidationException::withMessages([
                    $field => 'Do not add phone or email in shipment details.',
                ]);
            }
        }
        // V139: field e bhag kora phone/email — effective value
        // (pathano na hole purono row) miliye check. Masked-keep
        // legacy field nijei contact-like hole splitContact skip
        // kore, tai unrelated edit atke jabe na.
        $effectiveFields = [
            filled($validated['product'] ?? null)
                ? $validated['product']
                : $this->twin($existing?->product_name, $existing?->product),
            array_key_exists('destination', $validated)
                ? $validated['destination']
                : $this->twin($existing?->destination, $existing?->country),
            array_key_exists('origin', $validated)
                ? $validated['origin'] : $existing?->origin,
            array_key_exists('note', $validated)
                ? $validated['note'] : $existing?->note,
        ];
        // V143: unchanged legacy split row (ETA-only edit,
        // split field faka-keep) atke jabe na; notun kore
        // split banale ba bodle split thakle badha ek-i.
        $unchangedSplit = $existing && collect($effectiveFields)
            ->map(fn ($v) => trim((string) $v))->all()
            === collect($existingFields)
                ->map(fn ($v) => trim((string) $v))->all();
        // V145: QC note er sathe bhag kore shipment note eo
        // contact banano jeto (unchanged legacy ETA edit cholbe).
        // V148: tick note o ek-i check e ($relatedNotes upore);
        // unchanged legacy split (ETA-only edit) ekhono pass.
        if (! $unchangedSplit
            && ($this->splitContact([...$effectiveFields, ...$relatedNotes])
                || $this->splitContact([...$relatedNotes, ...$effectiveFields]))) {
            throw ValidationException::withMessages([
                'note' => 'Do not add phone or email in shipment details.',
            ]);
        }
        // V150: bodlano field onno shipment er field er
        // sathe bhag kora contact banale badha; unchanged
        // legacy row er ETA-only edit atke jabe na bole
        // sudhu bodlano field-i check.
        if ($existing) {
            $changedFields = [];
            foreach ($effectiveFields as $index => $value) {
                if (trim((string) $value)
                    !== trim((string) ($existingFields[$index] ?? ''))) {
                    $changedFields[] = $value;
                }
            }
            if ($changedFields !== []
                && $this->crossShipmentSplit($changedFields, $existing->id)) {
                throw ValidationException::withMessages([
                    'note' => 'Do not add phone or email in shipment details.',
                ]);
            }
        }

        // V104: arrival departure er age hole route ulta dekhay —
        // create/edit dutotei atkai. Edit e ekta date pathale
        // onnota purono row theke miliye check kori.
        $departure = array_key_exists('departure_date', $validated)
            ? $validated['departure_date']
            : $existing?->departure_date?->format('Y-m-d');
        $arrival = array_key_exists('arrival_date', $validated)
            ? $validated['arrival_date']
            : $existing?->arrival_date?->format('Y-m-d');
        // V117: legacy ulta date thakle note-only edit o
        // atke jeto; date na bodlale ordering check na.
        $datesChanged = ! $existing
            || $departure !== $existing->departure_date?->format('Y-m-d')
            || $arrival !== $existing->arrival_date?->format('Y-m-d');
        if ($datesChanged && $departure && $arrival && $arrival < $departure) {
            throw ValidationException::withMessages([
                'arrival_date' => 'Arrival date cannot be before departure date.',
            ]);
        }

        // V114: Quality shipment date sanity (Sales V112 er
        // moto ekhaneo): ETA departure er age na, delivered
        // future ETA/arrival na, ETA/arrival 2 bochorer beshi
        // na. Purono unchanged value atke jabe na.
        $eta = array_key_exists('eta', $validated)
            ? $validated['eta'] : $existing?->eta?->format('Y-m-d');
        // V165: create e status na pathale planned hisebe save
        // hoto, kintu date check e status faka thakay past
        // departure/ETA badha skip hoye jeto.
        $status = $validated['status'] ?? $existing?->status ?? 'planned';
        $today = now('Asia/Dhaka')->toDateString();
        $far = now('Asia/Dhaka')->addYears(2)->toDateString();
        // V130: 2006 typo departure/ETA/arrival save hoto.
        $tooOld = now('Asia/Dhaka')->subYears(2)->toDateString();
        if (($datesChanged || ! $existing
                || $eta !== $existing->eta?->format('Y-m-d'))
            && $departure && $eta && $eta < $departure) {
            throw ValidationException::withMessages([
                'eta' => 'ETA cannot be before departure date.',
            ]);
        }
        // V115: departure nijei check hoto na — delivered +
        // kal departure, planned + 2037 departure save hoto.
        // V117: status-only planned->shipped e future
        // departure check bypass hoto.
        // V137: legacy 'Shipped' vs posted 'shipped' exact
        // compare e statusChanged hoye note-only edit future
        // departure e atke jeto; ulta dike legacy token pathale
        // date check skip hoto. Norm status diyei sob check.
        // V189: legacy 'in transit' date guard eo canonical —
        // future departure / past-date check bypass hobe na.
        $statusNorm = self::keyNorm($status);
        $statusChanged = $existing
            && $statusNorm !== self::keyNorm($existing->status);
        if ($departure && ($departure !== $existing?->departure_date?->format('Y-m-d')
                || $statusChanged)) {
            if ($departure > $far
                && $departure !== $existing?->departure_date?->format('Y-m-d')) {
                throw ValidationException::withMessages([
                    'departure_date' => 'Departure date is too far. Check the year.',
                ]);
            }
            if ($departure < $tooOld
                && $departure !== $existing?->departure_date?->format('Y-m-d')) {
                throw ValidationException::withMessages([
                    'departure_date' => 'Departure date is too old. Check the year.',
                ]);
            }
            // V193: unknown legacy status = already left —
            // future departure hobe na.
            if ((in_array($statusNorm, ['shipped', 'in_transit', 'delivered'], true)
                    || ($statusNorm !== ''
                        && ! in_array($statusNorm, Shipment::STATUSES, true)))
                && $departure > $today) {
                throw ValidationException::withMessages([
                    'departure_date' => 'Departure date cannot be in future for a shipped shipment.',
                ]);
            }
            // V123: planned/packing e past departure save hoto
            // (ETA/arrival e V122 badha chilo, departure e na).
            // Sudhu notun/bodlano date — legacy unchanged pass.
            // V127: held eo past departure badha (ber hoy ni).
            if (in_array($statusNorm, ['planned', 'packing', 'held'], true)
                && $departure < $today
                && $departure !== $existing?->departure_date?->format('Y-m-d')) {
                throw ValidationException::withMessages([
                    'departure_date' => 'Check the date. Planned shipment departure cannot be in past.',
                ]);
            }
        }
        foreach (['eta' => $eta, 'arrival_date' => $arrival] as $field => $date) {
            if (! $date) continue;
            $old = $existing?->{$field}?->format('Y-m-d');
            // V117: status-only ->delivered e future ETA/
            // arrival check bypass hoto.
            if ($date === $old && ! $statusChanged) continue;
            if ($date > $far && $date !== $old) {
                throw ValidationException::withMessages([
                    $field => 'Date is too far. Check the year.',
                ]);
            }
            if ($date < $tooOld && $date !== $old) {
                throw ValidationException::withMessages([
                    $field => 'Date is too old. Check the year.',
                ]);
            }
            if ($statusNorm === 'delivered' && $date > $today) {
                throw ValidationException::withMessages([
                    $field => 'Delivered shipment date cannot be in future.',
                ]);
            }
            // V122: planned/packing e past ETA/arrival Sales
            // badha dito, Quality dito na — instantly overdue
            // hoye list er mathay boshto.
            // V123: held eo ek-i — hold mane ber hoy ni, past
            // ETA/arrival vul date. Legacy unchanged pass
            // ($date !== $old), shipped past ETA ager motoi.
            if ($date < $today && $date !== $old
                && in_array($statusNorm, ['planned', 'packing', 'held'], true)) {
                throw ValidationException::withMessages([
                    $field => 'Check the date. Planned shipment date cannot be in past.',
                ]);
            }
        }

        // Sales/BD shared columns: keep both names in sync.
        // V155: twin duita alada thakle (product_name display,
        // product legacy) unchanged displayed value save korlei
        // onno twin muche jeto, ar no-op save o change dekhaito.
        // Displayed twin hubhu ele duita field-i bad — purono
        // duitai thakbe; asol bodol holei sync hobe.
        if ($partial && $existing && isset($validated['product'])
            && trim((string) $validated['product']) === trim((string) $this->twin(
                $existing->product_name, $existing->product))) {
            unset($validated['product']);
        } elseif (isset($validated['product'])) {
            $validated['product_name'] = $validated['product'];
        }
        if ($partial && $existing
            && array_key_exists('destination', $validated)
            && trim((string) $validated['destination']) === trim((string) $this->twin(
                $existing->destination, $existing->country))) {
            unset($validated['destination']);
        } elseif (array_key_exists('destination', $validated)) {
            $validated['country'] = $validated['destination'];
        }

        if (! $partial) {
            return array_filter($validated, fn ($v) => $v !== null);
        }

        // V104: edit e faka field mane clear — age array_filter
        // null fele dito, tai vul destination/ETA/note muche
        // "Shipment updated" dekhaleo puronotai theke jeto.
        // Product/status faka hole puronotai thakbe (null bosbe na).
        foreach (['product', 'status'] as $keep) {
            if (($validated[$keep] ?? null) === null) {
                unset($validated[$keep]);
            }
        }

        return $validated;
    }
}
