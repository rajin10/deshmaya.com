<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\MyPayslip;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdTarget;
use App\Models\ContactMessage;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V147 BD/Quality: reverse split, whitespace twin, QC seam, pins, labels, payslip month. */
class V147BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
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

    public function test_v147_bd_note_reverse_split_rejected_and_masked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Split V147');

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'body' => 'Mango', 'country' => '01712',
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());

        // Legacy row display teo duita half eksathe na.
        $note = BdNote::create([
            'type' => 'market', 'title' => '345678', 'body' => 'Mango',
            'country' => '01712', 'status' => 'open',
            'created_by' => $bd->id,
        ]);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->notesByType['market'])
            ->firstWhere('id', $note->id);
        $this->assertNotNull($row);
        $json = json_encode($row);
        $this->assertFalse(
            str_contains($json, '345678') && str_contains($json, '01712'),
            'Split phone halves both visible in BD note');
    }

    public function test_v147_whitespace_twin_tick_qc_and_key_unchanged(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V147');
        $shipment = $this->shipment($quality);
        DB::table('shipments')->where('id', $shipment->id)->update([
            'destination' => '   ', 'country' => '01712',
        ]);

        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment), [
                'kind' => 'step', 'item_key' => 'grading',
                'is_done' => 1, 'note' => '345678',
            ])->assertSessionHas('quality_error');
        $this->assertSame(0, ShipmentCheck::count());

        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => 'Papaya',
            'decision' => 'pass', 'note' => '345678',
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, QualityCheck::count());

        // Legacy duplicate pair: status-only edit atke jabe na.
        $a = $this->shipment($quality, ['product' => 'Banana',
            'product_name' => 'Banana']);
        $this->shipment($quality, ['product' => 'Banana',
            'product_name' => 'Banana']);
        DB::table('shipments')->where('id', $a->id)
            ->update(['destination' => '   ']);
        $this->post(route('export.shipments.update', $a), [
            'product' => 'Banana', 'destination' => 'Malaysia',
            'status' => 'shipped',
            'departure_date' => now('Asia/Dhaka')->toDateString(),
        ])->assertSessionHas('quality_status');
        $this->assertSame('shipped', $a->fresh()->status);
    }

    public function test_v147_qc_tick_note_seam_masked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Seam V147');
        $shipment = $this->shipment($quality);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'note' => '345678',
        ]);
        QualityCheck::create([
            'shipment_id' => $shipment->id, 'product' => 'Papaya',
            'decision' => 'pass', 'note' => '01712',
            'checked_by' => $quality->id,
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $json = json_encode([$page->shipments, $page->qualityChecks]);
        $this->assertFalse(
            str_contains($json, '345678') && str_contains($json, '01712'),
            'QC + tick split halves both visible');
    }

    public function test_v147_newest_shipment_and_target_pinned(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Pin V147');
        for ($i = 0; $i < 100; $i++) {
            $this->shipment($quality, [
                'product' => 'Fruit '.$i, 'product_name' => 'Fruit '.$i,
                'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            ]);
        }
        $newest = $this->shipment($quality, [
            'product' => 'NewestFruitV147',
            'product_name' => 'NewestFruitV147', 'status' => 'planned',
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertContains($newest->id,
            array_column($page->shipments, 'id'));
        $this->assertCount(100, $page->shipments);

        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Pin V147');
        $month = now('Asia/Dhaka')->format('Y-m');
        for ($i = 0; $i < 30; $i++) {
            BdTarget::create([
                'country' => 'Country '.$i, 'month' => $month,
                'target_enquiries' => 10, 'created_by' => $bd->id,
            ]);
        }
        $futureMonth = now('Asia/Dhaka')->addYear()->format('Y-m');
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Futureland', 'month' => $futureMonth,
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_status');
        $newTarget = BdTarget::where('country', 'Futureland')->first();
        $this->assertNotNull($newTarget);

        $bdPage = new BdMarket;
        $bdPage->mount();
        $this->assertContains($newTarget->id,
            array_column($bdPage->targets, 'id'));
        $this->assertCount(30, $bdPage->targets);
    }

    public function test_v147_whitespace_label_and_product_subject(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Label V147');
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Label Co V147',
            'email' => 'label147@example.com', 'country' => '   ',
            'product_name' => 'Mango', 'status' => 'new',
        ]);
        ContactMessage::create([
            'name' => 'Buyer', 'company' => 'Label Msg V147',
            'country' => 'Canada', 'email' => 'labelmsg147@example.com',
            'subject' => 'Mango', 'products' => '   ',
            'message' => 'Hello', 'status' => 'new',
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $labels = array_column($page->byCountry, 'label');
        $this->assertContains('Unknown', $labels);
        $this->assertNotContains('   ', $labels);
        $products = array_column($page->byProduct, 'label');
        $this->assertContains('Mango', $products);
        $latestProducts = array_column($page->latest, 'product');
        $this->assertContains('Mango', $latestProducts);
    }

    public function test_v147_padded_payslip_month_order_and_label(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Slip V147');
        $oldRun = PayrollRun::create([
            'month' => now('Asia/Dhaka')->subMonth()->format('Y-m'),
            'status' => 'released', 'total_net' => 1000,
        ]);
        Payslip::create([
            'payroll_run_id' => $oldRun->id, 'user_id' => $bd->id,
            'basic' => 1000, 'net' => 1000, 'status' => 'released',
        ]);
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'released', 'total_net' => 2000,
        ]);
        DB::table('payroll_runs')->where('id', $run->id)->update([
            'month' => ' '.now('Asia/Dhaka')->format('Y-m'),
        ]);
        Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $bd->id,
            'basic' => 2000, 'net' => 2000, 'status' => 'released',
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(now('Asia/Dhaka')->format('Y-m'),
            $page->payslips[0]['month']);

        $slips = new MyPayslip;
        $slips->mount();
        $this->assertSame(now('Asia/Dhaka')->format('M Y'),
            $slips->payslips[0]['month']);
    }
}
