<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V182 BD/Quality: tick note clear/already, date bounds, CSV count. */
class V182BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v182_tick_note_clear_and_already_flash(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V182');
        $shipment = Shipment::create([
            'product' => 'Papaya V182', 'product_name' => 'Papaya V182',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);
        $url = route('export.shipments.check', $shipment->id);

        $this->actingAs($quality)->post($url, [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => 'Grading note V182',
        ])->assertSessionHas('quality_status', 'Grading note saved.');

        // Ek-i note abar: already saved, done/open na.
        $this->post($url, [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => 'Grading note V182',
        ])->assertSessionHas('quality_status',
            'Grading note already saved.');

        // Note clear: cleared flash, DB te note nai.
        $this->post($url, [
            'kind' => 'step', 'item_key' => 'grading', 'note' => '',
        ])->assertSessionHas('quality_status', 'Grading note cleared.');
        $this->assertNull(ShipmentCheck::firstOrFail()->note);
    }

    public function test_v182_shipment_date_bounds(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/quality-export-ops.blade.php'));
        // Create: ±2 bochor.
        $this->assertStringContainsString(
            "now('Asia/Dhaka')->subYears(2)->toDateString()", $blade);
        $this->assertStringContainsString(
            "now('Asia/Dhaka')->addYears(2)->toDateString()", $blade);
        // Edit: legacy stored date shoho widen.
        foreach (['departure_input', 'arrival_input', 'eta_input'] as $f) {
            $this->assertStringContainsString(
                "min(now('Asia/Dhaka')->subYears(2)->toDateString(), \$shipment['".$f."'])",
                $blade);
            $this->assertStringContainsString(
                "max(now('Asia/Dhaka')->addYears(2)->toDateString(), \$shipment['".$f."'] ?? '')",
                $blade);
        }
    }

    public function test_v182_csv_filename_real_count(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            "'desh-maya-market-latest'.count(\$csvRows ?? [])", $blade);
        $this->assertStringNotContainsString('latest15', $blade);
    }
}
