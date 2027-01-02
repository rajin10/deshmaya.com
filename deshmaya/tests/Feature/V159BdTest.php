<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V159 BD/Quality: singleLine, re-add status, QC toggle intervening, select total. */
class V159BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v159_single_line_fields_reject_crlf(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Line V159');
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Line V159');

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => "Acme\r\nInjected", 'country' => 'Malaysia',
        ])->assertSessionHasErrors('name');
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => "Fair\r\nInjected",
        ])->assertSessionHasErrors('title');
        $this->post(route('bd.tasks.store'), [
            'title' => "Task\r\nInjected",
        ])->assertSessionHasErrors('title');
        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => "Mango\r\nInjected", 'decision' => 'pass',
            ])->assertSessionHasErrors('product');

        $this->assertSame(0, BdPartner::count());
        $this->assertSame(0, BdNote::count());
        $this->assertSame(0, Task::count());
        $this->assertSame(0, QualityCheck::count());

        // Normal naam ager motoi save hobe.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Import V159', 'country' => 'Malaysia',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdPartner::count());
    }

    public function test_v159_partner_readd_applies_status(): void
    {
        $owner = $this->staff(StaffRole::BusinessDevelopment, 'BD ReAdd V159');
        $other = $this->staff(StaffRole::BusinessDevelopment, 'BD Other V159');
        $partner = BdPartner::create([
            'name' => 'Acme Import', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'lead',
            'created_by' => $owner->id,
        ]);
        $payload = ['name' => 'Acme Import', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'active'];

        // Onno BD status bodlate parbe na.
        $this->actingAs($other)->post(route('bd.partners.store'), $payload)
            ->assertSessionHas('bd_error', 'This partner is already saved.');
        $this->assertSame('lead', $partner->fresh()->status);

        $this->actingAs($owner)->post(route('bd.partners.store'), $payload)
            ->assertSessionHas('bd_status', 'Partner updated.');
        $this->assertSame(1, BdPartner::count());
        $this->assertSame('active', $partner->fresh()->status);
    }

    public function test_v159_note_readd_applies_status(): void
    {
        $owner = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V159');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Malaysia fair V159',
            'country' => 'Malaysia', 'status' => 'open',
            'created_by' => $owner->id,
        ]);

        $this->actingAs($owner)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Malaysia fair V159',
            'country' => 'Malaysia', 'status' => 'done',
        ])->assertSessionHas('bd_status', 'Note updated.');
        $this->assertSame(1, BdNote::count());
        $this->assertSame('done', $note->fresh()->status);
    }

    public function test_v159_qc_pass_after_toggle_hold_release(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Toggle V159');
        $shipment = Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
        ]);
        $pass = ['shipment_id' => $shipment->id, 'product' => 'Mango',
            'decision' => 'pass', 'grade' => 'Grade A', 'score' => 5];

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), $pass)
            ->assertSessionHas('quality_status');
        // Hubohu double-submit badha thakbe.
        $this->post(route('export.quality-checks.store'), $pass)
            ->assertSessionHas('quality_error');
        $this->assertSame(1, QualityCheck::count());

        // Hold button -> release -> hubohu pass abar cholbe.
        $page = new QualityExportOps;
        $page->toggleHold($shipment->id, 'packing');
        $this->assertSame('held', $shipment->fresh()->status);
        $page->toggleHold($shipment->id, 'held');
        $this->assertSame('packing', $shipment->fresh()->status);

        $this->post(route('export.quality-checks.store'), $pass)
            ->assertSessionHas('quality_status');
        $this->assertSame(2, QualityCheck::count());
    }

    public function test_v159_qc_select_total_and_qa_label(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Total V159');
        foreach (range(1, 3) as $i) {
            Shipment::create([
                'product' => 'Mango '.$i, 'product_name' => 'Mango '.$i,
                'destination' => 'Malaysia', 'country' => 'Malaysia',
                'origin' => 'Dhaka', 'status' => 'packing',
                'eta' => now('Asia/Dhaka')->addDays($i)->toDateString(),
            ]);
        }
        Shipment::create([
            'product' => 'Done Mango', 'product_name' => 'Done Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'delivered',
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertSame(3, $page->qcShipmentTotal);
        $this->assertCount(3, $page->qcShipmentOptions);

        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/quality-export-ops.blade.php'));
        $this->assertStringContainsString('qcShipmentTotal', $blade);
        $this->assertStringContainsString(
            'QA decisions · 30 days + undated', $blade);
    }
}
