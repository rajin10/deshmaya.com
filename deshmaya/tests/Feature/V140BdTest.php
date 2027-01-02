<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use App\Services\QualityService;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class V140BdTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(StaffRole $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    private function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Hidden Imports Ltd',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg',
            'status' => 'new', ...$extra,
        ]);
    }

    private function shipment(User $by, array $extra = []): Shipment
    {
        return Shipment::create([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $by->id, ...$extra,
        ]);
    }

    public function test_v140_tick_note_and_qc_split_contact_rejected(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);

        // Shipment product e first half, tick note e second half.
        $shipment = $this->shipment($quality, [
            'product' => 'Mango 01712', 'product_name' => 'Mango 01712',
        ]);
        $this->actingAs($quality)
            ->post(route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => '345678 please',
            ])->assertSessionHas('quality_error');
        $this->assertSame(0, ShipmentCheck::count());

        // Linked shipment destination e first half, QC note e
        // second half — QC save hobe na.
        $linked = $this->shipment($quality, [
            'destination' => '01712 road', 'country' => '01712 road',
        ]);
        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $linked->id, 'product' => 'Papaya',
            'note' => '345678', 'decision' => 'pass',
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, QualityCheck::count());
    }

    public function test_v140_bd_page_split_note_and_shipment_second_half_hidden(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        BdNote::create([
            'type' => 'market', 'title' => 'Call 01712',
            'body' => '345678 please', 'country' => 'United Kingdom',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        BdNote::create([
            'type' => 'market', 'title' => 'London fair',
            'body' => 'Meet importers', 'country' => 'United Kingdom',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $this->shipment($bd, [
            'product' => 'Mango 01712', 'product_name' => 'Mango 01712',
            'destination' => '345678 road', 'country' => '345678 road',
            'status' => 'planned',
        ]);
        $this->shipment($bd, ['status' => 'planned']);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();

        $notes = collect($page->notesByType['market']);
        $splitNote = $notes->firstWhere('body', 'Hidden');
        $this->assertNotNull($splitNote);
        $this->assertSame('Hidden', $splitNote['title']);
        // Normal row ager motoi thakbe.
        $normalNote = $notes->firstWhere('title', 'London fair');
        $this->assertSame('Meet importers', $normalNote['body']);

        $shipments = collect($page->shipments);
        $splitShipment = $shipments->firstWhere('destination', 'Hidden');
        $this->assertNotNull($splitShipment);
        $this->assertSame('Hidden', $splitShipment['product']);
        $normalShipment = $shipments->firstWhere('product', 'Papaya');
        $this->assertSame('Malaysia', $normalShipment['destination']);

        // Second half kono row tei dekha jabe na.
        $this->assertStringNotContainsString('345678',
            json_encode([$page->notesByType, $page->shipments]));
    }

    public function test_v140_mask_text_date_split_email_hidden(): void
    {
        $this->assertSame('Hidden',
            ContactGuard::maskText('john@ 2026-01-01 gmail.com'));
        // Normal partial mask ar date text ager motoi.
        $this->assertSame('Call Hidden soon',
            ContactGuard::maskText('Call 01712 345678 soon'));
        $this->assertSame('Fair 2026-01-01 in London',
            ContactGuard::maskText('Fair 2026-01-01 in London'));
    }

    public function test_v140_legacy_invalid_role_can_access_and_team_stats(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $om = $this->userWithRole(StaffRole::OperationManager);
        $legacy = User::factory()->create();
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => 'old_role']);
        $legacyAdmin = User::factory()->create();
        $legacyAdmin->forceFill(['is_admin' => true])->save();
        DB::table('users')->where('id', $legacyAdmin->id)
            ->update(['role' => 'old_role']);

        // Legacy role: 500 na, canAccess false.
        $this->actingAs($legacy->fresh());
        $this->assertFalse(BdMarket::canAccess());
        $this->assertFalse(QualityExportOps::canAccess());

        $service = app(QualityService::class);
        $this->assertFalse($service->isManager($legacy->fresh()));
        $this->assertTrue($service->isManager($legacyAdmin->fresh()));
        $this->assertTrue($service->isManager($om));

        // Team stats e legacy role thakbe na, total o milbe.
        $ids = $service->teamStats()
            ->map(fn (array $row) => $row['user']->id)->all();
        $this->assertNotContains($legacy->id, $ids);
        $this->assertNotContains($legacyAdmin->id, $ids);
        $this->assertContains($bd->id, $ids);
        $this->assertSame(count($ids), $service->teamStatsTotal());
    }

    public function test_v140_empty_stamp_stale_assign_delete_and_status(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $quote = $this->quote();

        // Faka stamp + row te stamp ache = stale, assign hobe na.
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id, 'expected_updated_at' => '',
        ])->assertSessionHas('bd_error');
        $this->assertNull($quote->fresh()->assigned_to);

        // Stamp chara assign cholbe; ek-i value faka stamp e
        // abar pathale already-saved success thakbe.
        $this->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id, 'expected_updated_at' => '',
        ])->assertSessionHas('bd_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);

        // Note status: faka stamp e bodol na, same-status success.
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Stamp note',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $this->post(route('bd.notes.status', $note->id), [
            'status' => 'planned', 'expected_updated_at' => '',
        ])->assertSessionHas('bd_error');
        $this->assertSame('open', $note->fresh()->status);
        $this->post(route('bd.notes.status', $note->id), [
            'status' => 'open', 'expected_updated_at' => '',
        ])->assertSessionHas('bd_status');

        // Delete: faka stamp e delete na, stamp chara hobe.
        $this->post(route('bd.notes.delete', $note->id), [
            'expected_updated_at' => '',
        ])->assertSessionHas('bd_error');
        $this->assertDatabaseHas('bd_notes', ['id' => $note->id]);
        $this->post(route('bd.notes.delete', $note->id))
            ->assertSessionHas('bd_status');
        $this->assertDatabaseMissing('bd_notes', ['id' => $note->id]);
    }

    public function test_v140_legacy_tick_casing_shows_done_and_percent(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = $this->shipment($quality);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'Step',
            'item_key' => ' Grading ', 'is_done' => true,
            'done_by' => $quality->id, 'done_at' => now(),
        ]);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'DOCUMENT',
            'item_key' => 'Invoice', 'is_done' => true,
            'done_by' => $quality->id, 'done_at' => now(),
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();

        $row = $page->shipments[0];
        $grading = collect($row['steps'])->firstWhere('key', 'grading');
        $this->assertTrue($grading['done']);
        $this->assertSame(17, $row['steps_percent']);
        $this->assertSame(20, $row['documents_percent']);
        $this->assertSame(17, $page->exportProgress['steps_percent']);
        $this->assertSame(20, $page->exportProgress['documents_percent']);

        // Tick save e legacy row tai canonical hoye heal hobe,
        // notun duplicate row bane na.
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'grading', 'is_done' => 0,
        ])->assertSessionHas('quality_status');
        $this->assertSame(2, ShipmentCheck::count());
        $healed = ShipmentCheck::where('shipment_id', $shipment->id)
            ->where('item_key', 'grading')->firstOrFail();
        $this->assertSame('step', $healed->kind);
        $this->assertFalse((bool) $healed->is_done);
    }

    public function test_v140_qc_hold_on_empty_status_shipment(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);

        // QC hold decision faka status eo bosbe.
        $shipment = $this->shipment($quality, ['status' => '']);
        $this->actingAs($quality)
            ->post(route('export.quality-checks.store'), [
                'shipment_id' => $shipment->id, 'product' => 'Papaya',
                'decision' => 'hold', 'note' => 'Bruised fruit',
            ])->assertSessionHas('quality_status');
        $this->assertSame('held', $shipment->fresh()->status);

        // Release e pre-hold faka bole packing ei ferot.
        $page = new QualityExportOps;
        $page->toggleHold($shipment->id, 'held');
        $this->assertSame('packing', $shipment->fresh()->status);

        // Hold button o faka status theke cholbe.
        $second = $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana', 'status' => '',
        ]);
        $page->toggleHold($second->id, '');
        $this->assertSame('held', $second->fresh()->status);
        $page->toggleHold($second->id, 'held');
        $this->assertSame('packing', $second->fresh()->status);

        // Edit diyeo faka status theke held hobe.
        $third = $this->shipment($quality, [
            'product' => 'Litchi', 'product_name' => 'Litchi', 'status' => '',
        ]);
        $this->post(route('export.shipments.update', $third->id), [
            'product' => 'Litchi', 'destination' => 'Malaysia',
            'status' => 'held',
        ])->assertSessionHas('quality_status');
        $this->assertSame('held', $third->fresh()->status);
    }
}
