<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V162 BD/Quality: split permutation/triple, task split, type, symbol note. */
class V162BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v162_qc_three_field_email_permutation_blocked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Split');
        $this->actingAs($quality)
            ->post(route('export.quality-checks.store'), [
                'product' => 'com', 'grade' => 'john',
                'note' => '@gmail.', 'decision' => 'pass',
            ])->assertSessionHasErrors('note');
        $this->assertSame(0, QualityCheck::count());
    }

    public function test_v162_shipment_triple_split_against_bd_records(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Triple');
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Triple');
        BdNote::create(['type' => 'market', 'title' => '01712',
            'status' => 'open', 'created_by' => $bd->id]);
        BdPartner::create(['name' => '345', 'status' => 'lead',
            'created_by' => $bd->id]);

        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango', 'destination' => '678',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
        ])->assertSessionHas('quality_error');
        $this->assertSame(0, Shipment::count());
    }

    public function test_v162_bd_task_title_cross_split_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Task Split');
        BdNote::create(['type' => 'market', 'title' => '01712',
            'status' => 'open', 'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => '345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, Task::count());
    }

    public function test_v162_partner_readd_fills_empty_type(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Type');
        BdPartner::create(['name' => 'Acme Foods', 'country' => 'Malaysia',
            'status' => 'lead', 'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Foods', 'country' => 'Malaysia',
            'type' => 'importer',
        ])->assertSessionHas('bd_status', 'Partner updated.');
        $this->assertSame(1, BdPartner::count());
        $this->assertSame('importer', BdPartner::first()->type);
    }

    public function test_v162_partner_symbol_note_rejected_old_kept(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note');
        BdPartner::create(['name' => 'Acme Foods', 'country' => 'Malaysia',
            'status' => 'lead', 'contact_note' => 'Real note',
            'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Foods', 'country' => 'Malaysia',
            'contact_note' => '---',
        ])->assertSessionHasErrors('contact_note');
        $this->assertSame('Real note', BdPartner::first()->contact_note);
    }

    public function test_v162_tick_symbol_note_rejected_old_kept(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick');
        $shipment = Shipment::create(['product' => 'Mango',
            'destination' => 'Malaysia', 'status' => 'planned',
            'created_by' => $quality->id]);
        ShipmentCheck::create(['shipment_id' => $shipment->id,
            'kind' => 'step', 'item_key' => 'grading',
            'note' => 'Real note']);

        $this->actingAs($quality)
            ->post(route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => '---', 'is_done' => true,
            ])->assertSessionHasErrors('note');
        $this->assertSame('Real note', ShipmentCheck::first()->note);
    }

    public function test_v162_shipment_symbol_note_rejected_old_kept(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Ship');
        $shipment = Shipment::create(['product' => 'Mango',
            'destination' => 'Malaysia', 'status' => 'planned',
            'note' => 'Real note', 'created_by' => $quality->id]);

        $this->actingAs($quality)
            ->post(route('export.shipments.update', $shipment->id), [
                'note' => '---',
            ])->assertSessionHasErrors('note');
        $this->assertSame('Real note', $shipment->fresh()->note);
    }
}
