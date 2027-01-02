<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V175 BD/Quality: legacy unchanged edit, tick/QC pool, buyer type. */
class V175BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v175_legacy_note_unchanged_fields_body_edit(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V175');
        $invisible = "\u{00A0}\u{200B}";
        $note = BdNote::create([
            'type' => 'market', 'title' => "Market\nV175",
            'body' => $invisible, 'country' => '---',
            'event_date' => '1999-01-05', 'status' => 'open',
            'created_by' => $bd->id,
        ]);
        $payload = [
            'title' => "Market\nV175", 'body' => 'New body V175',
            'country' => '---', 'event_date' => '1999-01-05',
            'expected_updated_at' => $note->updated_at
                ->toDateTimeString(),
        ];

        // Hubhu legacy title/country/date rekhe body edit cholbe,
        // purono value-i thakbe.
        $this->actingAs($bd)->post(
            route('bd.notes.update', $note->id), $payload)
            ->assertSessionMissing('errors')
            ->assertSessionHas('bd_status', 'Note updated.');
        $fresh = $note->fresh();
        $this->assertSame('New body V175', $fresh->body);
        $this->assertSame("Market\nV175", $fresh->title);
        $this->assertSame('---', $fresh->country);
        $this->assertSame('1999-01-05',
            $fresh->event_date->toDateString());

        // Bodle symbol-only title dile ekhono badha.
        $this->post(route('bd.notes.update', $note->id), [
            ...$payload, 'title' => '--',
            'expected_updated_at' => $fresh->updated_at
                ->toDateTimeString(),
        ])->assertSessionHasErrors('title');
        $this->assertSame("Market\nV175", $note->fresh()->title);
    }

    public function test_v175_legacy_partner_unchanged_fields_note_edit(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Partner V175');
        $invisible = "\u{00A0}\u{200B}";
        $partner = BdPartner::create([
            'name' => "Partner\nV175", 'country' => $invisible,
            'type' => 'legacy_type_v175', 'status' => 'lead',
            'contact_note' => '---', 'created_by' => $bd->id,
        ]);
        $payload = [
            'name' => "Partner\nV175", 'country' => $invisible,
            'type' => 'legacy_type_v175',
            'contact_note' => 'Met at fair V175',
            'expected_updated_at' => $partner->updated_at
                ->toDateTimeString(),
        ];

        // Hubhu legacy name/country/type rekhe note edit cholbe.
        $this->actingAs($bd)->post(
            route('bd.partners.update', $partner->id), $payload)
            ->assertSessionMissing('errors')
            ->assertSessionHas('bd_status', 'Partner updated.');
        $fresh = $partner->fresh();
        $this->assertSame('Met at fair V175', $fresh->contact_note);
        $this->assertSame("Partner\nV175", $fresh->name);
        $this->assertSame($invisible, $fresh->country);
        $this->assertSame('legacy_type_v175', $fresh->type);

        // Bodle symbol-only name dile ekhono badha.
        $this->post(route('bd.partners.update', $partner->id), [
            ...$payload, 'name' => '--',
            'expected_updated_at' => $fresh->updated_at
                ->toDateTimeString(),
        ])->assertSessionHasErrors('name');
        $this->assertSame("Partner\nV175", $partner->fresh()->name);
    }

    public function test_v175_tick_pool_beyond_fifty_blocks_split(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick V175');
        $old = Shipment::create([
            'product' => 'Mango Old V175', 'destination' => 'Malaysia',
            'status' => 'planned', 'created_by' => $quality->id,
        ]);
        ShipmentCheck::create([
            'shipment_id' => $old->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'note' => '01712',
        ]);
        // 60 notun tick note purono fragment ke 50-pool er
        // baire thele dito — ekhon 500 pool e dhora porbe.
        foreach (range(1, 60) as $i) {
            $filler = Shipment::create([
                'product' => 'Filler V175 '.$i,
                'destination' => 'Malaysia', 'status' => 'planned',
                'created_by' => $quality->id,
            ]);
            ShipmentCheck::create([
                'shipment_id' => $filler->id, 'kind' => 'step',
                'item_key' => 'grading', 'is_done' => true,
                'note' => 'Filler tick '.$i,
            ]);
        }
        $target = Shipment::create([
            'product' => 'Papaya Target V175',
            'destination' => 'Malaysia', 'status' => 'planned',
            'created_by' => $quality->id,
        ]);

        $this->actingAs($quality)->post(
            route('export.shipments.check', $target->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => '345678', 'is_done' => true,
            ])->assertSessionHas('quality_error',
                'Do not put a phone number or email in a step note.');
        $this->assertSame(0, ShipmentCheck::query()
            ->where('shipment_id', $target->id)->count());
    }

    public function test_v175_qc_pool_beyond_fifty_blocks_split(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Qc V175');
        QualityCheck::create([
            'product' => 'Mango V175', 'decision' => 'pass',
            'note' => '01712', 'checked_by' => $quality->id,
        ]);
        foreach (range(1, 60) as $i) {
            QualityCheck::create([
                'product' => 'Filler QC V175 '.$i,
                'decision' => 'pass', 'note' => 'Checked ok '.$i,
                'checked_by' => $quality->id,
            ]);
        }

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Papaya V175', 'decision' => 'pass',
                'note' => '345678',
            ])->assertSessionHasErrors('note');
        $this->assertSame(61, QualityCheck::count());
    }

    public function test_v175_legacy_buyer_type_unchanged_assign(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Quote V175');
        $quote = QuoteRequest::create([
            'name' => 'Buyer V175', 'company' => 'Imports V175',
            'email' => 'buyer175@example.com',
            'country' => 'United Kingdom',
            'product_name' => 'Green chilli V175',
            'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
            'buyer_type' => 'legacy_buyer_v175',
        ]);
        $followUp = now('Asia/Dhaka')->addDays(2)->toDateString();

        // Hubhu legacy buyer_type rekhe follow-up save cholbe.
        $this->actingAs($bd)->post(
            route('bd.quotes.assign', $quote->id), [
                'buyer_type' => 'legacy_buyer_v175',
                'follow_up_at' => $followUp,
            ])->assertSessionMissing('errors')
            ->assertSessionHas('bd_status');
        $fresh = $quote->fresh();
        $this->assertSame('legacy_buyer_v175', $fresh->buyer_type);
        $this->assertSame($followUp,
            $fresh->follow_up_at->toDateString());

        // Legacy buyer_type bodlano BD ekhono parbe na.
        $this->post(route('bd.quotes.assign', $quote->id), [
            'buyer_type' => 'importer',
        ])->assertSessionHas('bd_error',
            'Buyer type is set by Sales. Ask OM to change it.');
        $this->assertSame('legacy_buyer_v175',
            $quote->fresh()->buyer_type);
    }
}
