<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V171 BD: type ambiguity, legacy edit, unknown status lock. */
class V171BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v171_blank_type_readd_ambiguous(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Type V171');
        foreach (['importer', 'distributor'] as $type) {
            BdPartner::create([
                'name' => 'Acme V171', 'country' => 'UK', 'type' => $type,
                'status' => 'talking', 'created_by' => $bd->id,
            ]);
        }
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme V171', 'country' => 'UK', 'status' => 'closed',
            'contact_note' => 'Stop',
        ])->assertSessionHas('bd_error');
        // Kono partner-i close/note hobe na.
        $this->assertSame(0, BdPartner::where('status', 'closed')->count());
        $this->assertSame(0, BdPartner::where('contact_note', 'Stop')->count());
    }

    public function test_v171_legacy_contact_note_unrelated_edit(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Legacy V171');
        $oldDate = now('Asia/Dhaka')->subMonths(13)->toDateString();
        $note = BdNote::create([
            'type' => 'meeting', 'title' => 'Visit V171',
            'body' => 'Call 01712345678', 'country' => 'UK',
            'event_date' => $oldDate, 'status' => 'open',
            'created_by' => $bd->id,
        ]);
        // Sudhu country bodol; masked-blank body + purono date
        // resubmit — edit cholbe, body/date muche jabe na.
        $this->actingAs($bd)->post(route('bd.notes.update', $note->id), [
            'title' => 'Visit V171', 'body' => '', 'country' => 'Malaysia',
            'event_date' => $oldDate,
            'expected_updated_at' => $note->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status')->assertSessionMissing('bd_error');
        $this->assertSame('Malaysia', $note->fresh()->country);
        $this->assertSame('Call 01712345678', $note->fresh()->body);
        $this->assertSame($oldDate,
            $note->fresh()->event_date->toDateString());
    }

    public function test_v171_unknown_status_step_locked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V171');
        $shipment = Shipment::create([
            'product' => 'Mango V171', 'product_name' => 'Mango V171',
            'destination' => 'UK', 'country' => 'UK',
            'status' => 'dispatched', 'created_by' => $quality->id,
        ]);
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading', 'is_done' => 1,
            ])->assertSessionHas('quality_error');
        $this->assertDatabaseMissing('shipment_checks', [
            'shipment_id' => $shipment->id, 'item_key' => 'grading',
        ]);
    }
}
