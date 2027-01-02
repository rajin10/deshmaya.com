<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V174 BD/Quality: QC hold dup, legacy twin edit, hidden-twin duplicate. */
class V174BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v174_identical_hold_qc_twice_second_already_saved(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Hold V174');
        $shipment = Shipment::create([
            'product' => 'Mango Hold V174',
            'product_name' => 'Mango Hold V174',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'created_by' => $quality->id,
        ]);
        $hold = ['shipment_id' => $shipment->id,
            'product' => 'Mango Hold V174', 'decision' => 'hold',
            'grade' => 'Grade A', 'score' => 3,
            'note' => 'Bruised fruit V174'];

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), $hold)
            ->assertSessionHas('quality_status');
        $this->assertSame('held', $shipment->fresh()->status);
        $this->assertSame(1, QualityCheck::count());

        // Hubhu hold resubmit: prothom hold er nijer audit
        // intervening na — duplicate QC banna jabe na.
        $this->post(route('export.quality-checks.store'), $hold)
            ->assertSessionHas('quality_error',
                'This quality check is already saved.');
        $this->assertSame(1, QualityCheck::count());
    }

    public function test_v174_legacy_displayed_twin_eta_only_edit(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Legacy V174');
        $invisibleOrigin = "\u{00A0}\u{200B}";
        $shipment = Shipment::create([
            'product' => 'Mango Legacy V174',
            'product_name' => "Mango Fresh\nV174",
            'destination' => '', 'country' => '---',
            'origin' => $invisibleOrigin, 'note' => '---',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'created_by' => $quality->id,
        ]);
        $prefilled = [
            'product' => "Mango Fresh\nV174",
            'destination' => '---',
            'origin' => $invisibleOrigin,
            'note' => '---',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(9)->toDateString(),
            'expected_updated_at' => $shipment->updated_at
                ->toDateTimeString(),
        ];

        // Hubhu prefilled legacy value rekhe ETA-only edit cholbe,
        // hidden twin shoho sob purono value-i thakbe.
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), $prefilled)
            ->assertSessionMissing('errors')
            ->assertSessionHas('quality_status', 'Shipment updated.');
        $fresh = $shipment->fresh();
        $this->assertSame($prefilled['eta'], $fresh->eta->format('Y-m-d'));
        $this->assertSame("Mango Fresh\nV174", $fresh->product_name);
        $this->assertSame('Mango Legacy V174', $fresh->product);
        $this->assertSame('', $fresh->destination);
        $this->assertSame('---', $fresh->country);
        $this->assertSame($invisibleOrigin, $fresh->origin);
        $this->assertSame('---', $fresh->note);

        // Bodle symbol-only product dile ekhono badha.
        $this->post(route('export.shipments.update', $shipment->id), [
            ...$prefilled,
            'product' => '--',
            'eta' => now('Asia/Dhaka')->addDays(10)->toDateString(),
            'expected_updated_at' => $fresh->updated_at
                ->toDateTimeString(),
        ])->assertSessionHasErrors('product');
        $this->assertSame($prefilled['eta'],
            $shipment->fresh()->eta->format('Y-m-d'));
        $this->assertSame('Mango Legacy V174',
            $shipment->fresh()->product);
    }

    public function test_v174_divergent_twin_hidden_match_is_duplicate(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V174');
        $eta = now('Asia/Dhaka')->addDays(7)->toDateString();
        Shipment::create([
            'product' => 'Banana Hidden V174',
            'product_name' => 'Mango Shown V174',
            'destination' => 'UK', 'country' => 'Malaysia',
            'origin' => 'Dhaka V174', 'note' => 'Consignment V174',
            'status' => 'planned', 'eta' => $eta,
            'created_by' => $quality->id,
        ]);

        // Hidden twin (Banana/Malaysia) diye ek-i consignment
        // abar create hobe na.
        $create = [
            'product' => 'Banana Hidden V174',
            'destination' => 'Malaysia',
            'origin' => 'Dhaka V174', 'note' => 'Consignment V174',
            'status' => 'planned', 'eta' => $eta,
        ];
        $this->actingAs($quality)->post(
            route('export.shipments.store'), $create)
            ->assertSessionHas('quality_error',
                'This shipment is already saved. Change ETA or destination for a new one.');
        $this->assertSame(1, Shipment::count());

        // Note alada hole legit notun consignment cholbe.
        $this->post(route('export.shipments.store'), [
            ...$create, 'note' => 'Other consignment V174',
        ])->assertSessionHas('quality_status');
        $this->assertSame(2, Shipment::count());
    }
}
