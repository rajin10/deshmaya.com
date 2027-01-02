<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V178 BD: partner-vs-note cross-section split mask. */
class V178BdTest extends TestCase
{
    use RefreshDatabase;

    public function test_v178_partner_note_cross_section_split_hidden(): void
    {
        $bd = User::factory()->create(['name' => 'BD Cross V178']);
        $bd->forceFill(['role' => StaffRole::BusinessDevelopment,
            'is_active' => true])->save();

        // Ek tukro partner country te, arek tukro note title e —
        // ek page e du section ei dekhay, jora laglei phone.
        BdPartner::create([
            'name' => 'Partner V178', 'country' => '01712',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Good buyer V178', 'created_by' => $bd->id,
        ]);
        BdNote::create([
            'type' => 'market', 'title' => '345678',
            'body' => 'Market body V178', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();

        $partners = json_encode($page->partners);
        $notes = json_encode($page->notesByType);
        $this->assertStringNotContainsString('01712', $partners);
        $this->assertStringNotContainsString('345678', $notes);
        $this->assertSame('Hidden', $page->partners[0]['country']);
        $this->assertSame('', $page->partners[0]['country_input']);
        $this->assertSame('Hidden',
            $page->notesByType['market'][0]['title']);
        $this->assertSame('',
            $page->notesByType['market'][0]['title_input']);
    }
}
