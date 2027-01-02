<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V165 BD: empty-country twins, MY/SA phone dedupe, country alias. */
class V165BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v165_partner_empty_country_readd_fills_not_duplicates(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Partner Country');
        $partner = BdPartner::create(['name' => 'Acme Foods',
            'country' => null, 'type' => 'importer',
            'status' => 'lead', 'created_by' => $bd->id]);

        // Re-add with the country filled in updates the same
        // partner instead of creating a second split row.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Foods', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
        ])->assertSessionHas('bd_status', 'Partner updated.');
        $this->assertSame(1, BdPartner::count());
        $this->assertSame('Malaysia', $partner->fresh()->country);
        $this->assertSame('talking', $partner->fresh()->status);

        // Reverse: re-add without country is the same partner.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Foods', 'type' => 'importer',
        ])->assertSessionHas('bd_error',
            'This partner is already saved.');
        $this->assertSame(1, BdPartner::count());
    }

    public function test_v165_note_empty_country_readd_fills_not_duplicates(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note Country');
        $note = BdNote::create(['type' => 'market',
            'title' => 'Fair demand rising', 'body' => 'Mango demand',
            'country' => null, 'status' => 'open',
            'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Fair demand rising',
            'body' => 'Mango demand', 'country' => 'Malaysia',
            'status' => 'done',
        ])->assertSessionHas('bd_status', 'Note updated.');
        $this->assertSame(1, BdNote::count());
        $this->assertSame('Malaysia', $note->fresh()->country);
        $this->assertSame('done', $note->fresh()->status);

        // Reverse: same note without country is already saved.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Fair demand rising',
            'body' => 'Mango demand', 'status' => 'done',
        ])->assertSessionHas('bd_error', 'This note is already saved.');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v165_partner_reopen_blocked_by_empty_country_twin(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Reopen Country');
        $closed = BdPartner::create(['name' => 'Beta Foods',
            'country' => null, 'type' => 'importer',
            'status' => 'closed', 'created_by' => $bd->id]);
        BdPartner::create(['name' => 'Beta Foods',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $bd->id]);

        // Reopening the blank-country twin would leave two
        // active rows for the same partner.
        $this->actingAs($bd)
            ->post(route('bd.partners.status', $closed->id), [
                'status' => 'talking', 'expected_status' => 'closed',
            ])->assertSessionHas('bd_error',
                'This partner is already saved.');
        $this->assertSame('closed', $closed->fresh()->status);
    }

    public function test_v165_contact_local_phone_dedupes_with_intl_my_sa(): void
    {
        Mail::fake();
        $my = ['name' => 'MY Buyer V165', 'company' => 'Fresh V165',
            'country' => 'Malaysia', 'email' => 'my165@example.com',
            'message' => 'Hello V165'];
        $this->post(route('contact.submit'),
            $my + ['phone' => '012-345 6789']);
        $this->post(route('contact.submit'),
            $my + ['phone' => '+60 12-345 6789']);
        $this->assertSame(1, ContactMessage::count());

        $sa = ['name' => 'SA Buyer V165', 'company' => 'Fresh V165',
            'country' => 'Saudi Arabia', 'email' => 'sa165@example.com',
            'message' => 'Hello V165'];
        $this->post(route('contact.submit'),
            $sa + ['phone' => '050 123 4567']);
        $this->post(route('contact.submit'),
            $sa + ['phone' => '+966 50 123 4567']);
        $this->assertSame(2, ContactMessage::count());
    }

    public function test_v165_country_alias_merges_graph_filter_and_target(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Alias');
        foreach (['UK', 'United Kingdom', 'United Kingdom'] as $i => $country) {
            QuoteRequest::create(['name' => 'Buyer',
                'company' => 'Alias Co V165',
                'email' => 'alias'.$i.'@example.com',
                'country' => $country, 'product_name' => 'Mango',
                'quantity' => 5, 'unit' => 'kg', 'status' => 'new']);
        }
        $month = now('Asia/Dhaka')->format('Y-m');
        BdTarget::create(['country' => 'UK', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id]);

        // Target saved as United Kingdom updates the UK row.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());

        Auth::login($bd);
        $page = new BdMarket;
        $page->mount();
        // One merged country bar, biggest variant label kept.
        $this->assertNotContains('UK',
            array_column($page->byCountry, 'label'));
        $row = collect($page->byCountry)
            ->firstWhere('label', 'United Kingdom');
        $this->assertNotNull($row);
        $this->assertSame(3, $row['value']);
        // UK target actual counts United Kingdom enquiries.
        $this->assertSame(3, $page->targets[0]['actual']);

        // Country filter UK sees United Kingdom enquiries.
        $this->app->instance('request', Request::create(
            '/business-development/market?country=UK'));
        Auth::login($bd);
        $filtered = new BdMarket;
        $filtered->mount();
        $this->assertSame(3, $filtered->latestTotal);
    }

    public function test_v165_contact_nanp_bare_phone_dedupes_with_intl(): void
    {
        Mail::fake();
        $us = ['name' => 'US Contact V165', 'company' => 'Fresh V165',
            'country' => 'United States', 'email' => 'usc165@example.com',
            'message' => 'Hello V165'];
        $this->post(route('contact.submit'),
            $us + ['phone' => '(212) 555-0123']);
        $this->post(route('contact.submit'),
            $us + ['phone' => '+1 212 555 0123']);
        $this->assertSame(1, ContactMessage::count());
    }
}
