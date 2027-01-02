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

/** V168 BD: note/partner edit, show-more, shipment date guard. */
class V168BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v168_note_edit_reschedule_and_country_fix(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V168');
        $other = $this->staff(StaffRole::BusinessDevelopment, 'BD Other V168');
        $note = BdNote::create([
            'type' => 'meeting', 'title' => 'Embassy visit V168',
            'body' => 'Trade desk', 'country' => 'UK',
            'event_date' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $newDate = now('Asia/Dhaka')->addDays(10)->toDateString();
        $this->actingAs($bd)->post(route('bd.notes.update', $note->id), [
            'title' => 'Embassy visit V168', 'body' => 'Trade desk',
            'country' => 'Malaysia', 'event_date' => $newDate,
            'expected_updated_at' => $note->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());
        $this->assertSame('Malaysia', $note->fresh()->country);
        $this->assertSame($newDate,
            $note->fresh()->event_date->toDateString());

        // Onno BD (malik active) edit parbe na.
        $this->actingAs($other)->post(route('bd.notes.update', $note->id), [
            'country' => 'Canada',
        ])->assertSessionHas('bd_error');
        $this->assertSame('Malaysia', $note->fresh()->country);
    }

    public function test_v168_partner_edit_country_no_split(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Partner V168');
        $partner = BdPartner::create([
            'name' => 'Acme V168', 'country' => 'UK',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'First call done', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(
            route('bd.partners.update', $partner->id), [
                'name' => 'Acme V168', 'country' => 'Malaysia',
                'type' => 'importer',
                'contact_note' => 'First call done',
                'expected_updated_at' => $partner->updated_at
                    ->toDateTimeString(),
            ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdPartner::count());
        $this->assertSame('Malaysia', $partner->fresh()->country);
        $this->assertSame('talking', $partner->fresh()->status);
    }

    public function test_v168_notes_show_more_reaches_middle_rows(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Cap V168');
        for ($i = 1; $i <= 12; $i++) {
            BdNote::create([
                'type' => 'meeting', 'title' => "Meeting {$i} V168",
                'status' => 'open', 'created_by' => $bd->id,
            ]);
        }
        Auth::login($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertCount(10, $page->notesByType['meeting']);

        request()->query->set('notes', 'all');
        $more = new BdMarket;
        $more->mount();
        $this->assertCount(12, $more->notesByType['meeting']);
    }

    public function test_v168_shipped_delivered_need_dates(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V168');
        // Date chara delivered create block.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Date Mango V168', 'destination' => 'UK',
            'status' => 'delivered',
        ])->assertSessionHas('quality_error');
        $this->assertSame(0, Shipment::count());

        // Date shoho cholbe.
        $this->post(route('export.shipments.store'), [
            'product' => 'Date Mango V168', 'destination' => 'UK',
            'status' => 'delivered',
            'departure_date' => now('Asia/Dhaka')->subDays(9)
                ->toDateString(),
            'arrival_date' => now('Asia/Dhaka')->subDays(1)
                ->toDateString(),
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, Shipment::count());

        // Planned theke shipped e gele departure lagbe.
        $planned = Shipment::create([
            'product' => 'Planned Papaya V168', 'product_name' => 'Planned Papaya V168',
            'destination' => 'UK', 'country' => 'UK',
            'status' => 'planned', 'created_by' => $quality->id,
        ]);
        $this->post(route('export.shipments.update', $planned->id), [
            'product' => 'Planned Papaya V168', 'destination' => 'UK',
            'status' => 'shipped',
            'expected_updated_at' => $planned->updated_at
                ->toDateTimeString(),
        ])->assertSessionHas('quality_error');
        $this->assertSame('planned', $planned->fresh()->status);
    }
}
