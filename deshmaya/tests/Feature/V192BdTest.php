<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V192 BD/Quality: sql variant, country alias, punctuation duplicate, overdue date, cap tie-break. */
class V192BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v192_em_space_delivered_not_in_qc_options(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V192');
        $delivered = Shipment::create([
            'product' => 'Delivered QC V192',
            'product_name' => 'Delivered QC V192',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
            'created_by' => $quality->id,
        ]);
        DB::table('shipments')->where('id', $delivered->id)
            ->update(['status' => "\u{2003}delivered\u{200D}"]);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();

        $this->assertNotContains($delivered->id,
            array_column($page->qcShipmentOptions, 'id'));
        $this->assertSame(0, $page->qcShipmentTotal);
    }

    public function test_v192_country_alias_korea_vietnam_burma(): void
    {
        $this->assertSame(TextGuard::countryKey('South Korea'),
            TextGuard::countryKey('Korea'));
        $this->assertSame(TextGuard::countryKey('Vietnam'),
            TextGuard::countryKey('Viet Nam'));
        $this->assertSame(TextGuard::countryKey('Myanmar'),
            TextGuard::countryKey('Burma'));
        $this->assertSame(TextGuard::countryKey('North Macedonia'),
            TextGuard::countryKey('Macedonia'));

        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Korea V192');
        BdTarget::create([
            'country' => 'South Korea',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5, 'created_by' => $bd->id,
        ]);
        QuoteRequest::create([
            'name' => 'Buyer V192', 'company' => 'Seoul Imports V192',
            'email' => 'korea192@example.com', 'country' => 'Korea',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new',
        ]);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();

        $row = collect($page->targets)
            ->firstWhere('country', 'South Korea');
        $this->assertNotNull($row);
        $this->assertSame(1, $row['actual']);
    }

    public function test_v192_punctuation_variant_partner_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Partner V192');

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Fresh Foods Ltd.', 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => 'lead',
        ]);
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Fresh Foods Ltd', 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => 'lead',
        ]);

        $this->assertSame(1, BdPartner::count());
    }

    public function test_v192_arrival_date_overdue_on_quality(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Overdue V192');
        $shipment = Shipment::create([
            'product' => 'Overdue V192', 'product_name' => 'Overdue V192',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'in_transit',
            'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
            'arrival_date' => now('Asia/Dhaka')->subDay()->toDateString(),
            'created_by' => $quality->id,
        ]);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();

        $row = collect($page->shipments)->firstWhere('id', $shipment->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['overdue']);
    }

    public function test_v192_partner_cap_same_second_deterministic(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Cap V192');
        $stamp = now()->subDay();
        foreach (range(1, 51) as $i) {
            $partner = BdPartner::create([
                'name' => 'Partner V192 '.$i, 'country' => 'Malaysia',
                'type' => 'importer', 'status' => 'lead',
                'created_by' => $bd->id,
            ]);
            DB::table('bd_partners')->where('id', $partner->id)
                ->update(['created_at' => $stamp, 'updated_at' => $stamp]);
        }

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();

        $ids = array_column($page->partners, 'id');
        $this->assertCount(50, $ids);
        // Cap-50: prothom 49 + newest pin, majher 50th bad.
        $this->assertSame([...range(1, 49), 51], $ids);
    }
}
