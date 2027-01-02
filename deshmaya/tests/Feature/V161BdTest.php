<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V161 BD/Quality: unicode line, BD pool in shipment split. */
class V161BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v161_unicode_line_separator_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Line V161');
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => "Acme\u{2028}Fake V161", 'country' => 'Malaysia',
        ])->assertSessionHasErrors('name');
    }

    public function test_v161_quality_shipment_split_against_bd_note(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Pool');
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Pool');
        BdNote::create(['type' => 'market', 'title' => '01712',
            'status' => 'open', 'created_by' => $bd->id]);

        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango', 'destination' => '345678',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
        ])->assertSessionHas('quality_error');
        $this->assertSame(0, Shipment::count());
    }
}
