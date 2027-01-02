<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Exports\ContactMessageExporter;
use App\Filament\Exports\QuoteRequestExporter;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\Mailto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V159 Sales: mailto split, padded dedupe, export N+1, whitespace currency. */
class V159SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v159_mailto_encodes_recipient_separators(): void
    {
        $href = Mailto::href('buyer@example.com,attacker@evil.com');
        $this->assertSame(
            'mailto:buyer@example.com%2Cattacker@evil.com', $href);
        $this->assertStringNotContainsString(',', $href);
        $this->assertSame('mailto:a%3Bb%2Fc%22d@example.com?subject=Re%3A%20Hi',
            Mailto::href('a;b/c"d@example.com', 'Re: Hi'));
        $this->assertSame('mailto:buyer+tag@example.com',
            Mailto::href('buyer+tag@example.com'));

        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/sales-quotes.blade.php'));
        $this->assertStringContainsString('Mailto::href', $blade);
        // JS template link eo comma/semicolon encode hobe.
        $this->assertStringContainsString('[%?#&\s,;', $blade);
    }

    public function test_v159_padded_legacy_quote_dedupe(): void
    {
        Mail::fake();
        QuoteRequest::create([
            'name' => 'Import Buyer', 'company' => 'Fresh Co V159',
            'email' => ' buyer159@example.com ', 'country' => 'Canada',
            'quantity' => 5, 'unit' => ' KG', 'message' => 'Hello V159',
            'phone' => ' ', 'status' => 'new',
        ]);

        $this->post(route('request-quote.submit'), [
            'name' => 'Import Buyer', 'company' => 'Fresh Co V159',
            'email' => 'buyer159@example.com', 'country' => 'Canada',
            'quantity' => '5', 'unit' => 'kg', 'message' => 'Hello V159',
        ])->assertSessionHas('status');
        // Padded legacy row duplicate hishebei dhora hobe.
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v159_padded_legacy_contact_dedupe(): void
    {
        Mail::fake();
        ContactMessage::create([
            'name' => 'Import Buyer', 'company' => 'Fresh Co V159',
            'email' => ' contact159@example.com ', 'country' => 'Canada',
            'subject' => 'Enquiry', 'message' => 'Hello V159',
            'products' => 'Mango', 'phone' => ' ', 'status' => 'new',
        ]);

        $this->post(route('contact.submit'), [
            'name' => 'Import Buyer', 'company' => 'Fresh Co V159',
            'email' => 'contact159@example.com', 'country' => 'Canada',
            'products' => 'Mango', 'message' => 'Hello V159',
        ])->assertSessionHas('status');
        $this->assertSame(1, ContactMessage::count());
    }

    public function test_v159_export_owner_name_no_n_plus_one(): void
    {
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Export V159');
        foreach (range(1, 5) as $i) {
            QuoteRequest::create([
                'name' => 'Buyer '.$i, 'company' => 'Co V159',
                'email' => 'export'.$i.'159@example.com',
                'country' => 'Canada', 'quantity' => 5, 'unit' => 'kg',
                'status' => 'new', 'assigned_to' => $owner->id,
            ]);
            ContactMessage::create([
                'name' => 'Buyer '.$i, 'company' => 'Co V159',
                'email' => 'cexport'.$i.'159@example.com',
                'country' => 'Canada', 'subject' => 'Hi',
                'message' => 'Hello', 'status' => 'new',
                'handled_by' => $owner->id,
            ]);
        }

        $quotes = QuoteRequestExporter::modifyQuery(
            QuoteRequest::query())->get();
        $contacts = ContactMessageExporter::modifyQuery(
            ContactMessage::query())->get();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(['Owner Export V159'],
            $quotes->map(fn ($q) => $q->owner_name)->unique()->all());
        $this->assertSame(['Owner Export V159'],
            $contacts->map(fn ($c) => $c->handler_name)->unique()->all());
        // Eager load er pore naam porte query lagbe na.
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_v159_whitespace_currency_shows_bdt_and_heals(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Curr V159');
        $quote = QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Curr Co V159',
            'email' => 'curr159@example.com', 'country' => 'Canada',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'assigned_to' => $sales->id, 'amount' => 100,
            'currency' => '   ',
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)->firstWhere('id', $quote->id);
        $this->assertSame('BDT', $row['currency']);

        $this->post(route('quotes.details', $quote), [
            'amount' => '150', 'currency' => '',
            'expected_updated_at' => $row['updated_at'],
        ])->assertSessionHas('quote_status');
        $this->assertSame('BDT', $quote->fresh()->currency);
    }
}
