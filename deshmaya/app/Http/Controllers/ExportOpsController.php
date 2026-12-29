<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Support\Audit;
use App\Support\DateInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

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
        abort_unless($user && ($user->is_admin
            || $user->role === StaffRole::QualityExport
            || $user->role === StaffRole::OperationManager), 403);
    }

    public function storeShipment(Request $request): RedirectResponse
    {
        $this->guard($request);
        $data = $this->shipmentData($request);

        $shipment = Shipment::create($data + [
            'created_by' => $request->user()->id,
            'status' => $data['status'] ?? 'planned',
        ]);

        Audit::log('export.shipment_created', $shipment,
            after: ['product' => $shipment->product_name, 'destination' => $shipment->destination, 'status' => $shipment->status],
            actor: $request->user());

        return back()->with('quality_status', 'Shipment added. Now tick the export steps.');
    }

    public function updateShipment(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->guard($request);
        $data = $this->shipmentData($request, partial: true);

        $before = $shipment->only(['product_name', 'destination', 'status', 'eta']);
        $shipment->fill($data)->save();

        Audit::log('export.shipment_updated', $shipment, before: $before,
            after: $shipment->only(['product_name', 'destination', 'status', 'eta']),
            actor: $request->user());

        return back()->with('quality_status', 'Shipment updated.');
    }

    public function toggleCheck(Request $request, Shipment $shipment): RedirectResponse
    {
        $this->guard($request);
        abort_unless(Schema::hasTable('shipment_checks'), 503);

        $validated = $request->validate([
            'kind' => ['required', 'string', 'in:step,document'],
            'item_key' => ['required', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $items = $validated['kind'] === 'step' ? Shipment::STEPS : Shipment::DOCUMENTS;
        abort_unless(array_key_exists($validated['item_key'], $items), 422);

        $check = ShipmentCheck::firstOrNew([
            'shipment_id' => $shipment->id,
            'kind' => $validated['kind'],
            'item_key' => $validated['item_key'],
        ]);

        $check->is_done = ! $check->is_done;
        $check->done_by = $check->is_done ? $request->user()->id : null;
        $check->done_at = $check->is_done ? now() : null;
        if (filled($validated['note'] ?? null)) {
            $check->note = trim($validated['note']);
        }
        $check->save();

        Audit::log('export.check_toggled', $shipment,
            after: ['kind' => $validated['kind'], 'item' => $validated['item_key'], 'done' => $check->is_done],
            actor: $request->user());

        return back()->with('quality_status',
            $items[$validated['item_key']].($check->is_done ? ' done.' : ' reopened.'));
    }

    public function storeQualityCheck(Request $request): RedirectResponse
    {
        $this->guard($request);
        abort_unless(Schema::hasTable('quality_checks'), 503);

        $validated = $request->validate([
            'shipment_id' => ['nullable', 'integer', 'exists:shipments,id'],
            'product' => ['required', 'string', 'max:160'],
            'grade' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:1000'],
            'decision' => ['required', 'string', 'in:pass,hold'],
            'score' => ['nullable', 'integer', 'min:1', 'max:5'],
        ]);

        $check = QualityCheck::create($validated + ['checked_by' => $request->user()->id]);

        // Hold decision linked shipment e o boshe — packing/planned
        // holei, delivered/shipped status noshto na kore.
        if ($validated['decision'] === 'hold' && $check->shipment_id) {
            $shipment = Shipment::find($check->shipment_id);
            if ($shipment && in_array($shipment->status, ['planned', 'packing'], true)) {
                $shipment->status = 'held';
                $shipment->save();
            }
        }

        Audit::log('export.quality_check', $check,
            after: ['product' => $check->product, 'decision' => $check->decision, 'score' => $check->score],
            actor: $request->user());

        return back()->with('quality_status',
            $check->decision === 'pass' ? 'Quality check saved — pass.' : 'Quality check saved — on hold.');
    }

    protected function shipmentData(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $validated = $request->validate([
            'product' => [$req, 'string', 'max:160'],
            'destination' => ['nullable', 'string', 'max:120'],
            'origin' => ['nullable', 'string', 'max:120'],
            'departure_date' => ['nullable', DateInput::day()],
            'arrival_date' => ['nullable', DateInput::day()],
            'eta' => ['nullable', DateInput::day()],
            'note' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Shipment::STATUSES)],
        ]);

        // Sales/BD shared columns: keep both names in sync.
        if (isset($validated['product'])) {
            $validated['product_name'] = $validated['product'];
        }
        if (array_key_exists('destination', $validated)) {
            $validated['country'] = $validated['destination'];
        }

        return array_filter($validated, fn ($v) => $v !== null);
    }
}
