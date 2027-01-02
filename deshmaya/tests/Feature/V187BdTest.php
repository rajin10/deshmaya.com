<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V187 BD/Quality: write pool fields, partner clear, params, QC cap. */
class V187BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v187_bd_write_blocked_by_shipment_product_name(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Twin');
        $shipment = Shipment::create([
            'product' => 'Mango', 'product_name' => '01712',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'in_transit',
            'created_by' => $bd->id,
        ]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());

        // Twin thik hole ek-i note save hobe (control).
        $shipment->forceFill(['product_name' => 'Mango'])->save();
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v187_bd_write_blocked_by_partner_status(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Status V187');
        BdPartner::create([
            'name' => 'Partner V187', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => '01712',
            'contact_note' => 'Good buyer', 'created_by' => $bd->id,
        ]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
    }

    public function test_v187_shipment_write_blocked_by_quote_buyer_type(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V187');
        DB::table('quote_requests')->insert([
            'name' => 'Buyer V187', 'company' => 'Imports V187',
            'email' => 'buyer187@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
            'buyer_type' => '01712',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => '345678', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_error');
        $this->assertSame(0, Shipment::count());
    }

    public function test_v187_partner_legacy_type_clear_and_unknown_kept(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Clear V187');
        $partner = BdPartner::create([
            'name' => 'Partner Clear V187', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Good buyer', 'created_by' => $bd->id,
        ]);
        DB::table('bd_partners')->where('id', $partner->id)
            ->update(['type' => ' Importer ']);

        $this->actingAs($bd)->post(route('bd.partners.update', $partner->id), [
            'name' => 'Partner Clear V187', 'country' => 'Malaysia',
            'type' => '', 'status' => 'talking',
            'contact_note' => 'Good buyer',
        ])->assertSessionHas('bd_status');
        $this->assertNull($partner->fresh()->type);

        // Unknown legacy type blank e muchbe na (V169 intent).
        $unknown = BdPartner::create([
            'name' => 'Partner Unknown V187', 'country' => 'Malaysia',
            'type' => 'custom_type', 'status' => 'talking',
            'contact_note' => 'Other buyer', 'created_by' => $bd->id,
        ]);
        $this->post(route('bd.partners.update', $unknown->id), [
            'name' => 'Partner Unknown V187', 'country' => 'Malaysia',
            'type' => '', 'status' => 'talking',
            'contact_note' => 'Other buyer',
        ]);
        $this->assertSame('custom_type', $unknown->fresh()->type);
    }

    public function test_v187_query_param_casing(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Param V187');

        $this->actingAs($bd)
            ->get('/business-development/market?source=QUOTE&buyer_type=IMPORTER&notes=ALL')
            ->assertOk();

        // Mount props direct check (same request query).
        request()->query->replace([
            'source' => ' QUOTE ', 'buyer_type' => 'IMPORTER',
            'notes' => 'ALL', 'partners' => 'All',
        ]);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame('quote', $page->source);
        $this->assertSame('importer', $page->buyerType);
        $this->assertTrue($page->showAllNotes);
        $this->assertTrue($page->showAllPartners);
    }

    public function test_v187_qc_shipment_select_show_more(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Cap V187');
        $rows = [];
        for ($i = 1; $i <= 501; $i++) {
            $rows[] = [
                'product' => 'Mango', 'product_name' => 'Mango',
                'destination' => 'Malaysia', 'country' => 'Malaysia',
                'origin' => 'Dhaka', 'status' => 'in_transit',
                'created_by' => $quality->id,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('shipments')->insert($rows);
        $lastId = (int) DB::table('shipments')->max('id');

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertSame(501, $page->qcShipmentTotal);
        $this->assertCount(500, $page->qcShipmentOptions);
        // V219: notun shipment pin — cap er baire hariye jabe na.
        $this->assertContains($lastId,
            array_column($page->qcShipmentOptions, 'id'));

        request()->query->replace(['qc_shipments' => 'ALL']);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertTrue($page->showAllQcShipments);
        $this->assertCount(501, $page->qcShipmentOptions);
        $this->assertContains($lastId,
            array_column($page->qcShipmentOptions, 'id'));

        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/quality-export-ops.blade.php'));
        $this->assertStringContainsString(
            "['qc_shipments' => 'all']", $blade);
    }
}
