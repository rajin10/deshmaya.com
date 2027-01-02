<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V144 BD/Quality: tick split, legacy casing, empty status, twin columns. */
class V144BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Hidden Imports Ltd',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new', ...$extra,
        ]);
    }

    protected function shipment(User $by, array $extra = []): Shipment
    {
        return Shipment::create([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $by->id, ...$extra,
        ]);
    }

    public function test_v144_tick_note_split_across_sibling_notes_rejected(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V144');
        $shipment = $this->shipment($quality);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
            'note' => '01712',
        ]);

        // Second half onno tick note e dile reject hobe.
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'packing',
                'note' => '345678',
            ])->assertSessionHas('quality_error');
        $this->assertDatabaseMissing('shipment_checks', [
            'shipment_id' => $shipment->id, 'item_key' => 'packing',
        ]);

        // Ulta order eo (age second half, pore first half).
        $second = $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana',
        ]);
        ShipmentCheck::create([
            'shipment_id' => $second->id, 'kind' => 'document',
            'item_key' => 'invoice', 'is_done' => false,
            'note' => '345678',
        ]);
        $this->post(route('export.shipments.check', $second->id), [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => '01712',
        ])->assertSessionHas('quality_error');

        // Done-by naam e second half thakleo note e first half na.
        $third = $this->shipment($quality, [
            'product' => 'Litchi', 'product_name' => 'Litchi',
        ]);
        $doneBy = $this->staff(StaffRole::QualityExport, '345678 Person');
        ShipmentCheck::create([
            'shipment_id' => $third->id, 'kind' => 'document',
            'item_key' => 'invoice', 'is_done' => true,
            'done_by' => $doneBy->id, 'done_at' => now(),
        ]);
        $this->post(route('export.shipments.check', $third->id), [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => '01712',
        ])->assertSessionHas('quality_error');

        // Nirdosh note ekhono save hobe.
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'packing',
            'note' => 'Packed well',
        ])->assertSessionHas('quality_status');
        $this->assertDatabaseHas('shipment_checks', [
            'shipment_id' => $shipment->id, 'item_key' => 'packing',
            'note' => 'Packed well',
        ]);
    }

    public function test_v144_tick_notes_and_done_by_group_masked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Mask V144');
        $shipment = $this->shipment($quality);
        $grading = ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
            'note' => '01712',
        ]);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'document',
            'item_key' => 'invoice', 'is_done' => false,
            'note' => '345678',
        ]);

        // Note + done-by naam bhag kora shipment o.
        $second = $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana',
        ]);
        ShipmentCheck::create([
            'shipment_id' => $second->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
            'note' => '01712',
        ]);
        $doneBy = $this->staff(StaffRole::QualityExport, '345678 Person');
        ShipmentCheck::create([
            'shipment_id' => $second->id, 'kind' => 'step',
            'item_key' => 'packing', 'is_done' => true,
            'done_by' => $doneBy->id, 'done_at' => now(),
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $row = collect($page->shipments)->firstWhere('id', $shipment->id);
        $this->assertNotNull($row);
        $step = collect($row['steps'])->firstWhere('key', 'grading');
        $doc = collect($row['documents'])->firstWhere('key', 'invoice');
        $this->assertSame('Hidden', $step['note']);
        $this->assertSame('', $step['note_input']);
        $this->assertSame('Hidden', $doc['note']);
        $this->assertSame('', $doc['note_input']);
        $this->assertArrayNotHasKey('note_raw', $step);
        $this->assertArrayNotHasKey('by_raw', $step);

        $row2 = collect($page->shipments)->firstWhere('id', $second->id);
        $this->assertNotNull($row2);
        $this->assertSame('Hidden',
            collect($row2['steps'])->firstWhere('key', 'grading')['note']);
        $this->assertSame('Hidden',
            collect($row2['steps'])->firstWhere('key', 'packing')['by']);
        $this->assertStringNotContainsString('01712',
            json_encode($page->shipments));
        $this->assertStringNotContainsString('345678',
            json_encode($page->shipments));

        // Split-masked note faka input e save hole keep hobe.
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'grading', 'note' => '',
            'expected_updated_at' => $grading->updated_at
                ?->toDateTimeString(),
        ])->assertSessionHas('quality_status');
        $this->assertSame('01712', $grading->fresh()->note);
    }

    public function test_v144_legacy_buyer_type_casing_normalized(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V144');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V144');
        $followUp = now('Asia/Dhaka')->addDays(2)->toDateString();
        $quote = $this->quote([
            'buyer_type' => ' Importer ', 'assigned_to' => $sales->id,
            'follow_up_at' => $followUp,
        ]);

        $this->app->instance('request', Request::create(
            '/business-development/market?buyer_type=importer'));
        Auth::login($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertContains('importer', $page->buyerTypes);
        $this->assertNotContains(' Importer ', $page->buyerTypes);
        $row = collect($page->latest)->firstWhere('id', $quote->id);
        $this->assertNotNull($row);
        $this->assertSame('importer', $row['buyer_type_value']);
        $this->assertTrue($row['buyer_type_known']);
        $this->assertFalse($row['buyer_type_split']);
        $this->assertSame(1, $page->latestTotal);
        $this->assertNotNull(collect($page->followUps)
            ->firstWhere('id', $quote->id));

        // BD canonical value save kore heal korte parbe.
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id, 'follow_up_at' => $followUp,
            'buyer_type' => 'importer',
            'expected_updated_at' => $quote->updated_at
                ?->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame('importer', $quote->fresh()->buyer_type);

        // Unknown legacy type ager motoi BD bodlate parbe na.
        $legacy = $this->quote([
            'product_name' => 'Okra', 'buyer_type' => ' Retailer ',
        ]);
        $this->post(route('bd.quotes.assign', $legacy->id), [
            'buyer_type' => 'importer',
        ])->assertSessionHas('bd_error');
        $this->assertSame(' Retailer ', $legacy->fresh()->buyer_type);
    }

    public function test_v144_empty_status_shipment_planned_like(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Empty V144');
        $shipment = $this->shipment($quality, ['status' => '']);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $row = collect($page->shipments)->firstWhere('id', $shipment->id);
        $this->assertNotNull($row);
        $this->assertSame('', $row['status']);

        // Blade: faka/null status e hold button + planned/
        // packing/held option enable (legacy list e '' ache).
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/quality-export-ops.blade.php'));
        $this->assertStringContainsString(
            "['', 'planned', 'packing', 'held']", $blade);
        $this->assertStringContainsString(
            "['', 'planned', 'packing', 'shipped', 'in_transit', 'delivered', 'held']",
            $blade);

        // Server eo faka status theke planned/packing cholbe.
        $this->post(route('export.shipments.update', $shipment->id), [
            'product' => 'Papaya', 'destination' => 'Malaysia',
            'status' => 'planned',
            'expected_updated_at' => $shipment->updated_at
                ?->toDateTimeString(),
        ])->assertSessionHas('quality_status');
        $this->assertSame('planned', $shipment->fresh()->status);

        $second = $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana',
            'status' => '',
        ]);
        $this->post(route('export.shipments.update', $second->id), [
            'product' => 'Banana', 'destination' => 'Malaysia',
            'status' => 'packing',
        ])->assertSessionHas('quality_status');
        $this->assertSame('packing', $second->fresh()->status);

        // Non-empty unknown legacy ager motoi already-left.
        $legacy = $this->shipment($quality, [
            'product' => 'Okra', 'product_name' => 'Okra',
            'status' => 'dispatched',
        ]);
        $this->post(route('export.shipments.update', $legacy->id), [
            'product' => 'Okra', 'destination' => 'Malaysia',
            'status' => 'planned',
        ])->assertSessionHas('quality_error');
        $this->assertSame('dispatched', $legacy->fresh()->status);
    }

    public function test_v144_bd_shipment_twin_column_empty_fallback(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Twin V144');
        $papaya = $this->shipment($bd);
        $this->shipment($bd, [
            'product' => 'Banana', 'product_name' => 'Mango',
            'destination' => 'United Kingdom', 'country' => 'Malaysia',
        ]);
        // Masked row teo twin fallback: faka product_name er
        // pichone bhag kora contact lukiye thakbe na.
        $split = $this->shipment($bd, [
            'product' => 'Mango 01712', 'product_name' => 'Mango 01712',
            'country' => '345678 road',
        ]);
        // Model save e twin sync kore; legacy faka twin DB tei bosao.
        DB::table('shipments')->whereIn('id', [$papaya->id, $split->id])
            ->update(['product_name' => '', 'destination' => '']);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $papaya = collect($page->shipments)->firstWhere('product', 'Papaya');
        $this->assertNotNull($papaya);
        $this->assertSame('Malaysia', $papaya['destination']);
        $mango = collect($page->shipments)->firstWhere('product', 'Mango');
        $this->assertNotNull($mango);
        $this->assertSame('United Kingdom', $mango['destination']);
        $hidden = collect($page->shipments)->firstWhere('product', 'Hidden');
        $this->assertNotNull($hidden);
        $this->assertSame('Hidden', $hidden['destination']);
        $this->assertStringNotContainsString('01712',
            json_encode($page->shipments));
        $this->assertStringNotContainsString('345678',
            json_encode($page->shipments));
    }

    public function test_v144_legacy_note_type_casing_sections(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V144');
        $market = BdNote::create([
            'type' => 'market', 'title' => 'Legacy market',
            'body' => 'Meet buyers', 'country' => 'United Kingdom',
            'status' => 'open', 'created_by' => $bd->id,
            'event_date' => now('Asia/Dhaka')->addDays(2)->toDateString(),
        ]);
        DB::table('bd_notes')->where('id', $market->id)
            ->update(['type' => ' Market ']);
        $old = BdNote::create([
            'type' => 'legacy_type', 'title' => 'Old unknown',
            'body' => 'Old', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $old->forceFill(['created_at' => now()->subDays(3)])->save();
        $new = BdNote::create([
            'type' => 'legacy_type', 'title' => 'New unknown',
            'body' => 'New', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $new->forceFill(['created_at' => now()->subDay()])->save();

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(['Legacy market'],
            array_column($page->notesByType['market'], 'title'));
        $this->assertSame(1, $page->noteTotals['market']);
        // Other bucket e sudhu unknown, purono age (typed motoi).
        $this->assertSame(['Old unknown', 'New unknown'],
            array_column($page->notesByType['_other'], 'title'));
        $this->assertSame(2, $page->noteTotals['_other']);
        $this->assertSame(BdNote::count(),
            array_sum($page->noteTotals));
        $this->assertSame('Market note: Legacy market',
            $page->calendar[0]['label']);
    }
}
