<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V181 Sales: AE alias, AT/HR intl length, blank quote status. */
class V181SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Alpha Trading V181',
            'email' => 'buyer181@example.com',
            'country' => 'Austria', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v181_ae_country_alias(): void
    {
        $this->assertSame('united arab emirates',
            TextGuard::countryKey('AE'));
        $this->assertSame(TextGuard::countryKey('United Arab Emirates'),
            TextGuard::countryKey('AE'));
        $this->assertSame(TextGuard::countryKey('UAE'),
            TextGuard::countryKey('ae'));
        $this->assertContains('ae',
            TextGuard::countryAliases('United Arab Emirates'));
    }

    public function test_v181_austria_croatia_intl_length(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Length V181');
        // Austria mot 11-12, Croatia mot 12-13 digit.
        $rows = [
            ['Austria Ok11 V181', 'Austria', '+43 664123456', '43664123456'],
            ['Austria Ok12 V181', 'Austria', '+43 6641234567', '436641234567'],
            ['Croatia Ok12 V181', 'Croatia', '+385 981234567', '385981234567'],
            ['Croatia Ok13 V181', 'Croatia', '+385 9812345678', '3859812345678'],
        ];
        foreach ($rows as $i => [$company, $country, $phone, $wa]) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $country,
                'phone' => $phone,
                'email' => 'len181-'.$i.'@example.com']);
        }
        // Ek digit kom/beshi: onno subscriber, button na.
        foreach ([
            ['Austria Short V181', 'Austria', '+43 66412345'],
            ['Austria Long V181', 'Austria', '+43 66412345678'],
            ['Croatia Short V181', 'Croatia', '+385 98123456'],
            ['Croatia Long V181', 'Croatia', '+385 98123456789'],
        ] as $i => [$company, $country, $phone]) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $country,
                'phone' => $phone,
                'email' => 'len181-bad-'.$i.'@example.com']);
        }

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($rows as [$company, $country, $phone, $wa]) {
            $response->assertSee('https://wa.me/'.$wa);
        }
        $response->assertDontSee('https://wa.me/4366412345"')
            ->assertDontSee('https://wa.me/4366412345678"')
            ->assertDontSee('https://wa.me/38598123456"')
            ->assertDontSee('https://wa.me/38598123456789"');
    }

    public function test_v181_blank_quote_status_is_new(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Blank V181');
        $blank = $this->quote(['assigned_to' => $sales->id,
            'company' => 'Blank Status V181',
            'email' => 'blank181@example.com']);
        $blank->forceFill(['status' => ''])->save();
        $spaces = $this->quote(['assigned_to' => $sales->id,
            'company' => 'Spaces Status V181',
            'email' => 'spaces181@example.com']);
        $spaces->forceFill(['status' => '   '])->save();
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Closed Status V181', 'status' => 'closed',
            'email' => 'closed181@example.com']);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        // Display + count: blank/space duitai new.
        $byCompany = array_column($page->quotes, 'status', 'company');
        $this->assertSame('new', $byCompany['Blank Status V181']);
        $this->assertSame('new', $byCompany['Spaces Status V181']);
        $this->assertSame(2, $page->counts['new']);
        $this->assertSame(1, $page->counts['closed']);

        // Filter: status=new te blank asbe, closed asbe na.
        request()->query->set('status', 'new');
        $filtered = new SalesQuotes;
        $filtered->mount();
        request()->query->remove('status');
        $names = array_column($filtered->quotes, 'company');
        $this->assertContains('Blank Status V181', $names);
        $this->assertContains('Spaces Status V181', $names);
        $this->assertNotContains('Closed Status V181', $names);
    }
}
