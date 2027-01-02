<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdPartner;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V173 BD/Quality: edit invisible guard, tick legacy note, cross mask. */
class V173BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v173_partner_edit_invisible_note_not_silent_clear(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Edit V173');
        $partner = BdPartner::create([
            'name' => 'Acme V173', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'lead',
            'contact_note' => 'Old note V173', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(
            route('bd.partners.update', $partner->id), [
                'name' => 'Acme V173', 'country' => 'Malaysia',
                'type' => 'importer',
                'contact_note' => "\u{00A0}\u{200B}",
                'expected_updated_at' => $partner->updated_at
                    ->toDateTimeString(),
            ])->assertSessionHasErrors('contact_note');
        $this->assertSame('Old note V173',
            $partner->fresh()->contact_note);
    }

    public function test_v173_tick_note_legacy_multiline_unchanged(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick V173');
        $shipment = Shipment::create([
            'product' => 'Mango Tick V173',
            'product_name' => 'Mango Tick V173',
            'destination' => 'UK', 'country' => 'UK',
            'status' => 'planned', 'created_by' => $quality->id,
        ]);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
            'note' => "Line1\nLine2",
        ]);
        // Hubhu purono note re-save e tick atke jabe na.
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'is_done' => 1, 'note' => "Line1\nLine2",
            ])->assertSessionMissing('errors');
        // Bodle multiline dile ekhono badha.
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'is_done' => 1, 'note' => "New1\nNew2",
            ])->assertSessionHasErrors('note');
    }

    public function test_v173_tick_notes_cross_shipment_masked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Cross V173');
        foreach ([['Mango Cross A V173', '01712'],
            ['Mango Cross B V173', '345678']] as [$product, $note]) {
            $shipment = Shipment::create([
                'product' => $product, 'product_name' => $product,
                'destination' => 'UK', 'country' => 'UK',
                'status' => 'planned', 'created_by' => $quality->id,
            ]);
            ShipmentCheck::create([
                'shipment_id' => $shipment->id, 'kind' => 'step',
                'item_key' => 'grading', 'is_done' => false,
                'note' => $note,
            ]);
        }
        $this->actingAs($quality)
            ->get('/quality-export/quality-export-ops')->assertOk()
            ->assertDontSee('01712')->assertDontSee('345678');
    }
}
