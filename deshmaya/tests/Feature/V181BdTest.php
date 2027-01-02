<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V181 BD/Quality: note flash, print clone, note-edit date bounds. */
class V181BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v181_tick_note_only_flash(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V181');
        $shipment = Shipment::create([
            'product' => 'Papaya V181', 'product_name' => 'Papaya V181',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);
        $url = route('export.shipments.check', $shipment->id);

        // Note-only save: tick bodlay na, flash e note saved.
        $this->actingAs($quality)->post($url, [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => 'Grading note V181',
        ])->assertSessionHas('quality_status', 'Grading note saved.');
        $check = ShipmentCheck::firstOrFail();
        $this->assertFalse((bool) $check->is_done);
        $this->assertSame('Grading note V181', $check->note);

        // Asol tick e done flash-i thakbe.
        $this->post($url, [
            'kind' => 'step', 'item_key' => 'grading', 'is_done' => true,
        ])->assertSessionHas('quality_status', 'Grading done.');
        $this->assertTrue((bool) $check->fresh()->is_done);

        // Done obosthay note edit eo note saved, reopened na.
        $this->post($url, [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => 'Grading note V181 edited',
        ])->assertSessionHas('quality_status', 'Grading note saved.');
        $this->assertTrue((bool) $check->fresh()->is_done);
        $this->assertSame('Grading note V181 edited', $check->fresh()->note);

        // Reopen e reopened flash-i thakbe.
        $this->post($url, [
            'kind' => 'step', 'item_key' => 'grading', 'is_done' => false,
        ])->assertSessionHas('quality_status', 'Grading reopened.');
        $this->assertFalse((bool) $check->fresh()->is_done);
    }

    public function test_v181_print_summary_clone_without_button(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));

        // Clone theke Print button bad diye print window te jay.
        $this->assertStringContainsString(
            'var clone=section.cloneNode(true);', $blade);
        $this->assertStringContainsString(
            "clone.querySelector('#dm-print-monthly')", $blade);
        $this->assertStringContainsString('cloneBtn.remove()', $blade);
        $this->assertStringContainsString('clone.innerHTML', $blade);
        $this->assertStringNotContainsString('section.innerHTML', $blade);

        // Popup block hole puro page print na, chhoto note.
        $this->assertStringNotContainsString('window.print()', $blade);
        $this->assertStringContainsString(
            'Popup blocked. Allow popups, then tap Print summary again.',
            $blade);
    }

    public function test_v181_note_edit_date_bounds(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));

        // Create er moto min/max, legacy date_value shoho widen.
        $this->assertStringContainsString(
            "min(now('Asia/Dhaka')->subYear()->toDateString(), \$note['date_value'])",
            $blade);
        $this->assertStringContainsString(
            "max(now('Asia/Dhaka')->addYears(2)->toDateString(), \$note['date_value'] ?? '')",
            $blade);
        $this->assertStringContainsString(
            'aria-label="Edit note date"', $blade);
    }
}
