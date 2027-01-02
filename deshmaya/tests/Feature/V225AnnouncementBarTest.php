<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class V225AnnouncementBarTest extends TestCase
{
    use RefreshDatabase;

    public function test_announcement_bar_shows_real_contact_and_licences(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('announcement-bar', false)
            ->assertSee('Dhaka, Bangladesh')
            ->assertSee('Direct Export Desk:')
            ->assertSee('info@deshmaya.com')
            ->assertSee('+880 1577-775921')
            ->assertSee('Exporter Registration')
            ->assertSee('Food Grade License')
            ->assertSee('E-Trade License')
            ->assertSee('Language: EN')
            ->assertDontSee('export@deshmaya.com')
            ->assertDontSee('1XXX');
    }
}
