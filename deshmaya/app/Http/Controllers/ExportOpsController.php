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
    protected function guard(Request $request): void
    {
        $user = $request->user();
        // V130: deactivated account purono session diye direct
        // POST e write korte parto (BD guard/page e badha chilo).
        // V139: legacy invalid role string e enum cast 500 dito,
        // raw role diyei check (403 hobe, crash na).
        $rawRole = $user?->getAttributes()['role'] ?? null;
        $rawRole = $rawRole instanceof StaffRole ? $rawRole->value : $rawRole;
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
    protected function splitContact(array $texts): bool
    {
        $parts = array_values(array_filter($texts,
            fn ($t) => $t !== null && trim((string) $t) !== ''));
        if (count($parts) < 2) {
            return false;
        }
        foreach ($parts as $part) {
            if (ContactGuard::contains((string) $part)) {
                return false;
            }
        }

        return ContactGuard::contains(implode('', $parts))
            || ContactGuard::contains(implode(' ', $parts));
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

    public function storeShipment(Request $request): RedirectResponse
    {
        $this->guard($request);
        $data = $this->shipmentData($request);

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
        if (is_string($expected)
            && (($expected !== ''
                    && $expected !== $shipment->updated_at?->toDateTimeString())
                || ($expected === '' && $shipment->updated_at !== null))) {
            return back()->withInput()->with('quality_error',
                'This shipment changed. Refresh the page, then save again.');
        }

        $data = $this->shipmentData($request, partial: true, existing: $shipment);

        // Edit diye hold/delivered guard bypass hoto: held
        // shipment edit e shipped/delivered kore deya jeto,
        // delivered abar packing, shipped/in-transit abar held.
        // Held theke ber hote Release hold button (packing);
        // same status rekhe baki field edit cholbe.
        $newStatus = $data['status'] ?? $shipment->status;
        // V133: form canonical 'held', DB legacy 'Held' — note-only edit
        // 'Use Release hold first' e atke jeto.
        if (strtolower(trim((string) $newStatus))
            !== strtolower(trim((string) $shipment->status))) {
            // V115: pipeline pichone jabe na (in_transit ->
            // planned hole ticks abar editable hoye jeto).
            $order = ['planned' => 0, 'packing' => 1, 'shipped' => 2,
                'in_transit' => 3, 'delivered' => 4];
            // V118: legacy unknown status (jemon dispatched)
            // mane already left — held/pichoner status na,
            // same-status edit ar shamner status cholbe.
            // V129: legacy case/space variant lock bypass korto.
            $curStatus = strtolower(trim((string) $shipment->status));
            $legacyStatus = ! in_array($curStatus,
                Shipment::STATUSES, true);
            $blocked = match (true) {
                $curStatus === 'delivered' =>
                    'Delivered shipment status cannot change.',
                $curStatus === 'held' =>
                    'Shipment is on quality hold. Use Release hold first.',
                $newStatus === 'held'
                    && (in_array($curStatus, ['shipped', 'in_transit'], true)
                        || $legacyStatus) =>
                    'This shipment already left — quality hold is not possible now.',
                $legacyStatus
                    && in_array($newStatus, ['planned', 'packing'], true) =>
                    'Shipment cannot move back to '.str_replace('_', ' ', $newStatus).'.',
                isset($order[$curStatus], $order[$newStatus])
                    && $order[$newStatus] < $order[$curStatus] =>
                    'Shipment cannot move back to '.str_replace('_', ' ', $newStatus).'.',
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
        $keyProduct = $data['product'] ?? ($shipment->product_name ?: $shipment->product);
        $keyDestination = array_key_exists('destination', $data)
            ? $data['destination']
            : ($shipment->destination ?: $shipment->country);
        $keyOrigin = array_key_exists('origin', $data) ? $data['origin'] : $shipment->origin;
        $keyDeparture = array_key_exists('departure_date', $data)
            ? $data['departure_date']
            : $shipment->departure_date?->format('Y-m-d');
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
        $keyUnchanged = $norm($keyProduct) === $norm($shipment->product_name ?: $shipment->product)
            && $norm($keyDestination) === $norm($shipment->destination ?: $shipment->country)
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
        $auditFields = ['product_name', 'destination', 'country', 'origin', 'status',
            'departure_date', 'arrival_date', 'eta', 'note'];
        // V126: delivered record er product/destination pore
        // bodle deya jeto (tick lock chilo, field na).
        if (strtolower(trim((string) $shipment->status)) === 'delivered') {
            return back()->withInput()->with('quality_error',
                'Delivered shipment cannot change. Ask OM if a correction is needed.');
        }
        $before = $shipment->only($auditFields);
        $shipment->fill($data)->save();

        Audit::log('export.shipment_updated', $shipment, before: $before,
            after: $shipment->only($auditFields),
            actor: $request->user());

        // V118: edit diye held hole hold audit chilo na —
        // release e planned shipment packing hoye jeto.
        // V136: legacy 'Held' note-edit e false hold audit
        // banto, release e planned er bodle packing hoto.
        if (strtolower(trim((string) ($before['status'] ?? ''))) !== 'held'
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

        // V122: status-specific check chilo — planned theke
        // packing e gele ek-i consignment abar create hoto.
        // Hubhu same product/destination/date/note manei ek-i.
        return Shipment::query()
            ->when($excludeId, fn ($q) => $q->whereKeyNot($excludeId))
            // V129: future row ajker create duplicate bole atkato.
            ->where(fn ($w) => $w->whereNull('created_at')
                ->orWhere('created_at', '<=', now()))
            ->get()
            ->contains(fn ($s) => $key($s->product_name ?: $s->product) === $key($product)
                && $key($s->destination ?: $s->country) === $key($destination ?? '')
                && $key($s->origin) === $key($origin)
                && $s->eta?->format('Y-m-d') === $eta
                && $s->departure_date?->format('Y-m-d') === $departure
                && $s->arrival_date?->format('Y-m-d') === $arrival
                // V119: note alada legit consignment atke jeto
                // (Sales duplicate e note key te chilo).
                && (! $checkNote || $key($s->note) === $key($note)));
    }

    public function toggleCheck(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->guard($request);
        abort_unless(Schema::hasTable('shipment_checks'), 503);

        $validated = $request->validate([
            'kind' => ['required', 'string', 'in:step,document'],
            'item_key' => ['required', 'string', 'max:60'],
            // V120: invisible-only note purono note muche dito.
            'note' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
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
        $shipment = Shipment::query()->whereKey($shipment->id)
            ->lockForUpdate()->firstOrFail();

        if ($shipment->created_at && $shipment->created_at->gt(now())) {
            return back()->with('quality_error', 'Shipment not found. Refresh the page.');
        }

        // Held/delivered shipment er tick bodlano jabe na —
        // hold er moddhe step done dekhano, ba delivered er
        // record pore bodle deya, dutai vul record banay.
        // V129: legacy "Delivered"/"Held " tick lock bypass korto.
        $curStatus = strtolower(trim((string) $shipment->status));
        if (in_array($curStatus, ['held', 'delivered'], true)) {
            return back()->withInput()->with('quality_error', $curStatus === 'held'
                ? 'Shipment is on quality hold. Release hold before ticking steps.'
                : 'Delivered shipment steps cannot change.');
        }

        $check = ShipmentCheck::query()
            ->where('shipment_id', $shipment->id)
            ->where('kind', $validated['kind'])
            ->where('item_key', $validated['item_key'])
            // V129: display newest duplicate dekhay, controller
            // oldest edit korto — tick dead-end hoto.
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->lockForUpdate()->first()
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
            $newNote = filled($validated['note'] ?? null)
                ? trim($validated['note']) : null;
            // V119: masked legacy note input faka dekhay —
            // faka save e asol note muche jeto.
            if ($newNote === null && ContactGuard::contains($check->note)) {
                $newNote = $check->note;
            }
        }
        // V116: same state + same note abar pathale (double
        // submit) save/audit hobe na — false audit row hoto.
        if ($desiredDone === $wasDone
            && ($newNote === $check->note || (empty($newNote) && empty($check->note)))) {
            return back()->with('quality_status',
                $items[$validated['item_key']].($desiredDone ? ' already done.' : ' already open.'));
        }
        $check->is_done = $desiredDone;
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
                    ->where('kind', $validated['kind'])
                    ->where('item_key', $validated['item_key'])
                    ->first()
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
            after: ['kind' => $validated['kind'], 'item' => $validated['item_key'], 'done' => $check->is_done],
            actor: $request->user());

        return back()->with('quality_status',
            $items[$validated['item_key']].($check->is_done ? ' done.' : ' reopened.'));
        });
    }

    public function storeQualityCheck(Request $request): RedirectResponse
    {
        $this->guard($request);
        abort_unless(Schema::hasTable('quality_checks'), 503);

        $validated = $request->validate([
            'shipment_id' => ['nullable', 'integer', 'exists:shipments,id'],
            // V117: shipment pick korle product page-i jane,
            // hubohu type korte hoto. Faka hole shipment theke.
            // V119: Sales shipment product 180 — QC 160 te
            // derived product crash/reject hoto.
            'product' => ['nullable', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            // V120: invisible-only grade/note blank record hoto.
            'grade' => ['nullable', 'string', 'max:60', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'note' => ['nullable', 'string', 'max:1000', \App\Support\TextGuard::visible()],
            'decision' => ['required', 'string', 'in:pass,hold'],
            'score' => ['nullable', 'integer', 'min:1', 'max:5'],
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
            && mb_strtolower(trim((string) $lockedShipment->status))
                === 'delivered') {
            throw ValidationException::withMessages([
                'shipment_id' => 'Delivered shipment cannot take a new quality check. Refresh the page.',
            ]);
        }

        if (empty($validated['product'])) {
            $validated['product'] = $lockedShipment?->product_name
                ?: $lockedShipment?->product;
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
            if (ContactGuard::contains($validated['product'])
                || \App\Support\TextGuard::invisibleOnly($validated['product'])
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
            $linkedProduct = $linked?->product_name ?: $linked?->product;
            // V131: linked product faka hole typed product-i
            // cholbe — age mismatch bole dead end hoto.
            if ($linked && $norm($linkedProduct) !== ''
                && $norm($linkedProduct) !== $norm($validated['product'])) {
                throw ValidationException::withMessages([
                    // V118: legacy linked product contact-like
                    // hole error message ei beriye jeto.
                    'product' => 'Product does not match the linked shipment ('.ContactGuard::mask($linkedProduct).'). Fix one of them.',
                ]);
            }
        }

        // V139: product/grade/note e bhag kora phone/email.
        if ($this->splitContact([$validated['product'],
            $validated['grade'] ?? null, $validated['note'] ?? null])) {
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
        $duplicate = QualityCheck::query()
            ->where('decision', $validated['decision'])
            // V125: future QC identical check atke rakhto.
            ->whereBetween('created_at', [now()->subMinutes(10), now()])
            ->when($validated['shipment_id'] ?? null,
                fn ($q, $id) => $q->where('shipment_id', $id),
                fn ($q) => $q->whereNull('shipment_id'))
            ->get()
            // V114: grade/score/note alada hole notun check
            // (score 2 -> fix -> 5) atke jeto; double-space
            // product abar duplicate bypass korto.
            ->contains(fn ($c) => \App\Support\TextGuard::normKey($c->product)
                    === \App\Support\TextGuard::normKey($validated['product'])
                && \App\Support\TextGuard::normKey($c->grade)
                    === \App\Support\TextGuard::normKey($validated['grade'] ?? null)
                && (int) ($c->score ?? 0) === (int) ($validated['score'] ?? 0)
                && \App\Support\TextGuard::normKey($c->note)
                    === \App\Support\TextGuard::normKey($validated['note'] ?? null));
        if ($duplicate) {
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
            $shipStatus = strtolower(trim((string) $shipment?->status));
            if ($shipment && $shipStatus === 'held') {
                $alreadyHeld = true;
            } elseif ($shipment && in_array($shipStatus, ['planned', 'packing'], true)) {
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
                ->whereRaw("LOWER(TRIM(status)) = 'held'")->exists();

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
        $validated = $request->validate([
            // V119: edit e product masked-blank hole required
            // validation e atke jeto, kono edit-i hoto na.
            // Faka product mane keep (niche keep logic).
            'product' => $partial
                ? ['sometimes', 'nullable', 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()]
                : [$req, 'string', 'max:180', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            // V106: destination country (varchar 100) te sync hoy —
            // 101-120 char hole MySQL strict 500 crash hoto.
            // V120: invisible-only destination/origin/note
            // purono lekha muche dito; faka clear cholbe.
            'destination' => ['nullable', 'string', 'max:100', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            'origin' => ['nullable', 'string', 'max:120', \App\Support\TextGuard::visible(), \App\Support\TextGuard::letterOrDigit()],
            // V136: legacy out-of-range date unchanged rekhe
            // note/status edit cholbe (create e strict).
            'departure_date' => ['nullable', DateInput::dayOrSame(
                $partial ? $existing?->departure_date?->format('Y-m-d') : null)],
            'arrival_date' => ['nullable', DateInput::dayOrSame(
                $partial ? $existing?->arrival_date?->format('Y-m-d') : null)],
            'eta' => ['nullable', DateInput::dayOrSame(
                $partial ? $existing?->eta?->format('Y-m-d') : null)],
            'note' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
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

        // V119: legacy status token ele current status-i thakbe.
        if ($existing && ContactGuard::statusMatches(
            $validated['status'] ?? null, $existing->status, Shipment::STATUSES)) {
            $validated['status'] = $existing->status;
        }

        // V119: masked edit input faka dekhay (contact-like
        // legacy value) — unrelated save e destination/origin/
        // note chupchap muche jeto. Faka + existing contact-like
        // hole field ta pathano hoyni dhore nao.
        if ($partial && $existing) {
            foreach (['destination', 'origin', 'note'] as $field) {
                if (array_key_exists($field, $validated)
                    && ! filled($validated[$field] ?? null)
                    && (ContactGuard::contains($existing->{$field})
                        // V136: destination faka, country te
                        // contact-like legacy value — blank save
                        // e country sync hoye muche jeto.
                        || ($field === 'destination'
                            && ContactGuard::contains($existing->country)))) {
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
        if ($this->splitContact([
            filled($validated['product'] ?? null)
                ? $validated['product']
                : ($existing?->product_name ?: $existing?->product),
            array_key_exists('destination', $validated)
                ? $validated['destination']
                : ($existing?->destination ?: $existing?->country),
            array_key_exists('origin', $validated)
                ? $validated['origin'] : $existing?->origin,
            array_key_exists('note', $validated)
                ? $validated['note'] : $existing?->note,
        ])) {
            throw ValidationException::withMessages([
                'note' => 'Do not add phone or email in shipment details.',
            ]);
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
        $status = $validated['status'] ?? $existing?->status;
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
        $statusNorm = strtolower(trim((string) $status));
        $statusChanged = $existing
            && $statusNorm !== strtolower(trim((string) $existing->status));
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
            if (in_array($statusNorm, ['shipped', 'in_transit', 'delivered'], true)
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
        if (isset($validated['product'])) {
            $validated['product_name'] = $validated['product'];
        }
        if (array_key_exists('destination', $validated)) {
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
