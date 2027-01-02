<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Website A-Z content batch (Fahad decisions 2 Jan 2027).
 * WEB-08 journal metrics intentionally untouched (Fahad hold).
 */
class WebsiteAzContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_brand_is_two_word_desh_maya_with_buyer_hero(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Fresh Bangladeshi vegetables and fruits, prepared for your market.')
            ->assertSee('Buyer-led specifications')
            ->assertSee('Cold chain')
            ->assertDontSee('Reliably With Confidence');
    }

    public function test_export_markets_lead_with_uk_and_europe(): void
    {
        $this->get(route('export-markets'))
            ->assertOk()
            ->assertSeeInOrder(['United Kingdom', 'Europe', 'Malaysia'])
            ->assertSee('Saudi Arabia');
    }

    public function test_certifications_keep_all_six_with_licence_spelling(): void
    {
        $this->get(route('certifications'))
            ->assertOk()
            ->assertSeeInOrder([
                'Export Registration, EPB',
                'Jute Trade Licence',
                'Food Grain Trade Licence',
                'BFVAPEA Membership',
                'Horticulture Export Registration',
                'DCCI Membership',
            ])
            ->assertSee('available to confirmed buyers on request');
    }

    public function test_journal_moved_and_old_urls_redirect(): void
    {
        $this->get('/journal')->assertOk()->assertSee('The Desh Maya Journal');
        $this->get('/certification')->assertRedirect('/journal');
        $this->get('/certification/some-article')->assertRedirect('/journal/some-article');
    }

    public function test_privacy_page_and_contact_details(): void
    {
        $this->get(route('privacy'))
            ->assertOk()
            ->assertSee('Rampura, Dhaka-1219')
            ->assertSee('Always open')
            ->assertSee('info@deshmaya.com');
        $this->get(route('contact'))
            ->assertOk()
            ->assertSee('Talk to our export team')
            ->assertSee('We use your details only to respond to your inquiry.');
    }

    public function test_terms_page_is_quote_based_and_linked(): void
    {
        $this->get(route('terms'))
            ->assertOk()
            ->assertSee('Terms of Trade')
            ->assertSee('proforma invoice')
            ->assertSee('info@deshmaya.com');
        $this->get(route('home'))->assertOk()->assertSee('Terms of Trade');
    }
}
