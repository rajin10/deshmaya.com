<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V176 BD/Quality: split-masked keep, edit wildcard
 *  duplicate, tick/QC cross triple, departed owner flag. */
class V176BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v176_split_masked_note_partner_blank_keeps_value(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Mask V176');
        // Onno note er title fragment er karone ei note er
        // body page e Hidden, edit input faka ashe.
        BdNote::create([
            'type' => 'market', 'title' => '01712',
            'body' => 'Trade talk', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $note = BdNote::create([
            'type' => 'meeting', 'title' => 'Visit V176',
            'body' => '345678', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);

        // Sudhu country bodol — faka body input e asol
        // body muche jabe na.
        $this->actingAs($bd)->post(
            route('bd.notes.update', $note->id), [
                'title' => 'Visit V176', 'body' => '',
                'country' => 'Malaysia', 'event_date' => '',
                'expected_updated_at' => $note->updated_at
                    ->toDateTimeString(),
            ])->assertSessionMissing('errors')
            ->assertSessionHas('bd_status', 'Note updated.');
        $this->assertSame('Malaysia', $note->fresh()->country);
        $this->assertSame('345678', $note->fresh()->body);
    }

    public function test_v176_split_masked_partner_blank_keeps_value(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Mask P V176');
        // Partner eo ek-i: onno partner er naam fragment,
        // ei partner er contact_note masked-blank.
        BdPartner::create([
            'name' => '01712', 'country' => 'UK',
            'type' => 'importer', 'status' => 'talking',
            'created_by' => $bd->id,
        ]);
        $partner = BdPartner::create([
            'name' => 'Acme V176', 'country' => 'UK',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => '345678', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(
            route('bd.partners.update', $partner->id), [
            'name' => 'Acme V176', 'country' => 'Malaysia',
            'type' => 'importer', 'contact_note' => '',
            'expected_updated_at' => $partner->updated_at
                ->toDateTimeString(),
        ])->assertSessionMissing('errors')
            ->assertSessionHas('bd_status', 'Partner updated.');
        $this->assertSame('Malaysia', $partner->fresh()->country);
        $this->assertSame('345678', $partner->fresh()->contact_note);
    }

    public function test_v176_edit_blank_country_wildcard_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Wild V176');
        BdPartner::create([
            'name' => 'Acme V176', 'country' => 'UK',
            'type' => 'importer', 'status' => 'talking',
            'created_by' => $bd->id,
        ]);
        $partner = BdPartner::create([
            'name' => 'Beta V176', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'created_by' => $bd->id,
        ]);

        // Naam twin er + country muche dile create er
        // wildcard duplicate-i hobe, edit e cholbe na.
        $this->actingAs($bd)->post(
            route('bd.partners.update', $partner->id), [
                'name' => 'Acme V176', 'country' => '',
                'type' => 'importer', 'contact_note' => '',
                'expected_updated_at' => $partner->updated_at
                    ->toDateTimeString(),
            ])->assertSessionHas('bd_error',
                'This partner is already saved.');
        $this->assertSame('Beta V176', $partner->fresh()->name);
        $this->assertSame('Malaysia', $partner->fresh()->country);

        BdNote::create([
            'type' => 'meeting', 'title' => 'Visit V176',
            'body' => 'Talk', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $note = BdNote::create([
            'type' => 'meeting', 'title' => 'Other V176',
            'body' => 'Talk', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $this->post(route('bd.notes.update', $note->id), [
            'title' => 'Visit V176', 'body' => 'Talk',
            'country' => '', 'event_date' => '',
            'expected_updated_at' => $note->updated_at
                ->toDateTimeString(),
        ])->assertSessionHas('bd_error',
            'This note is already saved.');
        $this->assertSame('Other V176', $note->fresh()->title);
        $this->assertSame('Malaysia', $note->fresh()->country);
    }

    public function test_v176_tick_cross_triple_split_blocked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick V176');
        // Dui purono tick note e phone er prothom dui
        // tukro; pair e notun tukro mile na.
        foreach (['01712', '345'] as $fragment) {
            $old = Shipment::create([
                'product' => 'Mango '.$fragment,
                'destination' => 'Malaysia', 'status' => 'planned',
                'created_by' => $quality->id,
            ]);
            ShipmentCheck::create([
                'shipment_id' => $old->id, 'kind' => 'step',
                'item_key' => 'grading', 'is_done' => true,
                'note' => $fragment,
            ]);
        }
        $target = Shipment::create([
            'product' => 'Papaya V176', 'destination' => 'Malaysia',
            'status' => 'planned', 'created_by' => $quality->id,
        ]);

        // Sesh tukro 678 dile tin tukro mile full number.
        $this->actingAs($quality)->post(
            route('export.shipments.check', $target->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => '678', 'is_done' => true,
            ])->assertSessionHas('quality_error',
                'Do not put a phone number or email in a step note.');
        $this->assertSame(0, ShipmentCheck::query()
            ->where('shipment_id', $target->id)->count());
    }

    public function test_v176_qc_cross_triple_split_blocked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Qc V176');
        foreach (['01712', '345'] as $fragment) {
            QualityCheck::create([
                'product' => 'Mango V176', 'decision' => 'pass',
                'note' => $fragment, 'checked_by' => $quality->id,
            ]);
        }

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Papaya V176', 'decision' => 'pass',
                'note' => '678',
            ])->assertSessionHasErrors('note');
        $this->assertSame(2, QualityCheck::count());
    }

    public function test_v176_departed_owner_flag_on_bd_page(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Page V176');
        // Owner ekhon BD role e — Sales/OM na, controller
        // departed dhore reassign dey, page eo flag lagbe.
        $departed = $this->staff(
            StaffRole::BusinessDevelopment, 'Departed V176');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V176');
        $followUp = now('Asia/Dhaka')->addDay()->toDateString();
        $quote = QuoteRequest::create([
            'name' => 'Buyer V176', 'company' => 'Imports V176',
            'email' => 'buyer176@example.com',
            'country' => 'United Kingdom',
            'product_name' => 'Green chilli V176',
            'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
            'assigned_to' => $departed->id,
            'follow_up_at' => $followUp,
        ]);
        $normal = QuoteRequest::create([
            'name' => 'Buyer Two V176', 'company' => 'Imports Two V176',
            'email' => 'buyer176b@example.com',
            'country' => 'Malaysia',
            'product_name' => 'Okra V176',
            'quantity' => 50, 'unit' => 'kg', 'status' => 'new',
            'assigned_to' => $sales->id,
            'follow_up_at' => $followUp,
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();

        $latest = collect($page->latest)->keyBy('id');
        $this->assertTrue($latest[$quote->id]['assignee_inactive']);
        $this->assertFalse($latest[$normal->id]['assignee_inactive']);
        $followUps = collect($page->followUps)->keyBy('id');
        $this->assertTrue($followUps[$quote->id]['assignee_inactive']);
        $this->assertFalse($followUps[$normal->id]['assignee_inactive']);
    }
}
