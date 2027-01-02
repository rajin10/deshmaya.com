<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SustainabilityPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_sustainability_page_is_buyer_ready_and_honest(): void
    {
        $response = $this->get(route('sustainability'));

        $response->assertOk()
            ->assertSee('Sustainable Fresh Produce Exporter from Bangladesh')
            ->assertSee('Less Waste, More Freshness')
            ->assertSee('Seasonal Sourcing')
            ->assertSee('Jute &amp; Responsible Packing', false)
            ->assertSee('Farmer First')
            ->assertSee('দেশের মাটি, বিশ্বের টেবিলে।')
            ->assertSee('https://wa.me/8801577775921')
            ->assertSee(route('request-quote'))
            ->assertSee(route('certifications'))
            ->assertDontSee('100% organic')
            ->assertDontSee('carbon neutral')
            ->assertDontSee('zero waste')
            ->assertDontSee('plastic-free');
    }

    public function test_homepage_and_sitemap_link_to_sustainability(): void
    {
        $this->get(route('home'))->assertOk()->assertSee(route('sustainability'))
            ->assertSee('favicon.ico')->assertSee('apple-touch-icon.png')->assertSee('site.webmanifest');
        $this->get(route('sitemap'))->assertOk()->assertSee(route('sustainability'));
    }
}
