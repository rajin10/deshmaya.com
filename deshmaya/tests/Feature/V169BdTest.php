<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** V169 BD: date-clear guard, clear field, double-submit, show-more. */
class V169BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v169_shipped_date_cannot_be_cleared(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V169');
        $departure = now('Asia/Dhaka')->subDays(3)->toDateString();
        $shipment = Shipment::create([
            'product' => 'Clear Mango V169',
            'product_name' => 'Clear Mango V169', 'destination' => 'UK',
            'country' => 'UK', 'status' => 'shipped',
            'departure_date' => $departure,
            'eta' => now('Asia/Dhaka')->addDays(4)->toDateString(),
            'created_by' => $quality->id,
        ]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), [
                'product' => 'Clear Mango V169', 'destination' => 'UK',
                'status' => 'shipped', 'departure_date' => '',
                'expected_updated_at' => $shipment->updated_at
                    ->toDateTimeString(),
            ])->assertSessionHas('quality_error');
        $this->assertSame($departure,
            $shipment->fresh()->departure_date->toDateString());
    }

    public function test_v169_note_partner_clear_and_double_submit(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Clear V169');
        $note = BdNote::create([
            'type' => 'meeting', 'title' => 'Visit V169',
            'body' => 'Trade desk', 'country' => 'UK',
            'event_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(route('bd.notes.update', $note->id), [
            'title' => 'Visit V169', 'body' => '', 'country' => '',
            'event_date' => '',
            'expected_updated_at' => $note->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertNull($note->fresh()->body);
        $this->assertNull($note->fresh()->country);
        $this->assertNull($note->fresh()->event_date);
        $this->assertSame('Visit V169', $note->fresh()->title);

        $partner = BdPartner::create([
            'name' => 'Acme V169', 'country' => 'UK', 'type' => 'importer',
            'status' => 'talking', 'contact_note' => 'First call',
            'created_by' => $bd->id,
        ]);
        $payload = ['name' => 'Acme V169', 'country' => 'Malaysia',
            'type' => '', 'contact_note' => '',
            'expected_updated_at' => $partner->updated_at
                ->toDateTimeString()];
        $this->post(route('bd.partners.update', $partner->id), $payload)
            ->assertSessionHas('bd_status');
        $this->assertSame('Malaysia', $partner->fresh()->country);
        $this->assertNull($partner->fresh()->type);
        $this->assertNull($partner->fresh()->contact_note);

        // Double-submit: stamp purono, kintu value-i current.
        $partner->forceFill(['updated_at' => now()->addHour()])->save();
        $this->post(route('bd.partners.update', $partner->id), $payload)
            ->assertSessionHas('bd_status', 'Partner already saved.');
    }

    public function test_v169_notes_show_more_beyond_fifty(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Cap V169');
        for ($i = 1; $i <= 55; $i++) {
            BdNote::create([
                'type' => 'meeting', 'title' => "Meeting {$i} V169",
                'status' => 'open', 'created_by' => $bd->id,
            ]);
        }
        Auth::login($bd);
        request()->query->set('notes', 'all');
        $page = new BdMarket;
        $page->mount();
        $this->assertCount(55, $page->notesByType['meeting']);
    }
}
