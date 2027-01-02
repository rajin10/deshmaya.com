<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V172 BD: blank-country ambiguity, edit cross split, twin edit. */
class V172BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v172_blank_country_readd_ambiguous(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Country V172');
        foreach (['UK', 'Malaysia'] as $country) {
            BdPartner::create([
                'name' => 'Acme V172', 'country' => $country,
                'type' => 'importer', 'status' => 'talking',
                'created_by' => $bd->id,
            ]);
            BdNote::create([
                'type' => 'meeting', 'title' => 'Visit V172',
                'body' => 'Sample talk', 'country' => $country,
                'status' => 'open', 'created_by' => $bd->id,
            ]);
        }
        // Country faka: UK na Malaysia guess hobe na, notun
        // faka-country row-o banbe na.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme V172', 'type' => 'importer',
            'status' => 'closed', 'contact_note' => 'Stop',
        ])->assertSessionHas('bd_error');
        $this->post(route('bd.notes.store'), [
            'type' => 'meeting', 'title' => 'Visit V172',
            'body' => 'Sample talk', 'status' => 'done',
        ])->assertSessionHas('bd_error');
        $this->assertSame(2, BdPartner::count());
        $this->assertSame(0, BdPartner::where('status', 'closed')->count());
        $this->assertSame(2, BdNote::count());
        $this->assertSame(0, BdNote::where('status', 'done')->count());
        // Country dile sudhu sei desh er row-i bodlabe.
        $this->post(route('bd.partners.store'), [
            'name' => 'Acme V172', 'country' => 'UK',
            'type' => 'importer', 'status' => 'closed',
            'contact_note' => 'Stop',
        ])->assertSessionHas('bd_status')->assertSessionMissing('bd_error');
        $this->assertSame('closed',
            BdPartner::where('country', 'UK')->first()->status);
        $this->assertSame('talking',
            BdPartner::where('country', 'Malaysia')->first()->status);
    }

    public function test_v172_edit_cross_record_split_and_self_rename(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Cross');
        // Self rename: nijer purono fragment pool e thakle
        // 01712 -> 345678 nijer sathei jora lege atke jeto.
        $partner = BdPartner::create([
            'name' => '01712', 'country' => 'UK', 'type' => 'importer',
            'status' => 'talking', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(
            route('bd.partners.update', $partner->id), [
                'name' => '345678',
            ])->assertSessionHas('bd_status')->assertSessionMissing('bd_error');
        $this->assertSame('345678', $partner->fresh()->name);

        $legacy = BdNote::create([
            'type' => 'market', 'title' => '01712', 'body' => 'Trade talk',
            'country' => 'UK', 'status' => 'open', 'created_by' => $bd->id,
        ]);
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Market visit V172',
            'body' => 'Trade talk', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        // Edit diye onno record er fragment er sathe phone
        // banano jabe na (create e check chilo, edit e na).
        $this->post(route('bd.notes.update', $note->id), [
            'title' => '345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame('Market visit V172', $note->fresh()->title);
        // Legacy fragment title resubmit + sudhu country bodol:
        // changed-only check e unrelated edit cholbe.
        $this->post(route('bd.notes.update', $legacy->id), [
            'title' => '01712', 'country' => 'Malaysia',
        ])->assertSessionHas('bd_status')->assertSessionMissing('bd_error');
        $this->assertSame('Malaysia', $legacy->fresh()->country);
    }

    public function test_v172_twin_partner_note_only_edit(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Twin V172');
        $twins = collect(['First note', 'Second note'])->map(
            fn ($note) => BdPartner::create([
                'name' => 'Twin V172', 'country' => 'UK',
                'type' => 'importer', 'status' => 'talking',
                'contact_note' => $note, 'created_by' => $bd->id,
            ]));
        // Identity na bodle sudhu note bodol — twin thakleo cholbe.
        $this->actingAs($bd)->post(
            route('bd.partners.update', $twins[0]->id), [
                'contact_note' => 'Updated note',
            ])->assertSessionHas('bd_status')->assertSessionMissing('bd_error');
        $this->assertSame('Updated note', $twins[0]->fresh()->contact_note);
        $this->assertSame('Second note', $twins[1]->fresh()->contact_note);

        // Terminal note open twin er identity te edit cholbe
        // (closed partner er motoi), kintu reopen atkabe.
        $open = BdNote::create([
            'type' => 'meeting', 'title' => 'Open V172',
            'body' => 'Talk', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $done = BdNote::create([
            'type' => 'meeting', 'title' => 'Done V172',
            'body' => 'Talk', 'country' => 'UK',
            'status' => 'done', 'created_by' => $bd->id,
        ]);
        $this->post(route('bd.notes.update', $done->id), [
            'title' => 'Open V172',
        ])->assertSessionHas('bd_status')->assertSessionMissing('bd_error');
        $this->assertSame('Open V172', $done->fresh()->title);
        $this->post(route('bd.notes.status', $done->id), [
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame('done', $done->fresh()->status);
        $this->assertSame('open', $open->fresh()->status);
    }
}
