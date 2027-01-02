<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V152 BD/Quality: cross QC note split, Money scientific, stale stamp array, array old-input. */
class V152BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v152_cross_qc_note_split_rejected(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Cross V152');
        QualityCheck::create([
            'product' => 'Mango', 'decision' => 'pass',
            'note' => '01712', 'checked_by' => $quality->id,
        ]);
        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Papaya', 'decision' => 'pass',
                'note' => '345678',
            ])->assertSessionHasErrors('note');
        $this->assertSame(1, QualityCheck::count());

        // Sadharon note ekhono save hobe.
        $this->post(route('export.quality-checks.store'), [
            'product' => 'Papaya', 'decision' => 'pass',
            'note' => 'Seal ok',
        ])->assertSessionHas('quality_status');
        $this->assertSame(2, QualityCheck::count());
    }

    public function test_v152_money_scientific_leading_dot(): void
    {
        $this->assertSame(5000, Money::minor('.5e2'));
        $this->assertSame(-5000, Money::minor('-.5e2'));
        $this->assertSame(5000000, Money::minor('5e4'));
        $this->assertSame(1250, Money::minor('12.50'));
    }

    public function test_v152_shipment_array_stamp_is_stale(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Stamp V152');
        $shipment = Shipment::create([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment), [
                'product' => 'Mango',
                'expected_updated_at' => ['x'],
            ])->assertSessionHas('quality_error');
        $this->assertSame('Papaya', $shipment->fresh()->product);
    }

    public function test_v152_bd_array_old_input_no_500(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Array V152');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            '_form' => 'note', 'type' => 'market', 'title' => ['x'],
        ])->assertRedirect();
        $this->get('/business-development/market')->assertOk();
    }
}
