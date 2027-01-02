<?php

namespace Tests\Feature;

use App\Filament\Exports\QuoteRequestExporter;
use App\Models\QuoteRequest;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V160 Sales: phone copy-paste normalize, export Dhaka/currency/buyer_type. */
class V160SalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_v160_phone_input_normalizes_dashes_and_extension(): void
    {
        $this->assertSame('+880-1712-345678',
            ContactGuard::phoneInput("+880\u{2013}1712\u{2013}345678"));
        $this->assertSame('+44 7700 900123 ext 89',
            ContactGuard::phoneInput('+44 7700 900123 extension 89'));
        $this->assertSame('+44 7700 900123 ext 89',
            ContactGuard::phoneInput("+44\u{00A0}7700 900123 ext: 89"));
    }

    public function test_v160_quote_with_en_dash_phone_saves(): void
    {
        Mail::fake();
        $this->post(route('request-quote.submit'), [
            'name' => 'Import Buyer', 'company' => 'Fresh Co V160',
            'email' => 'buyer160@example.com', 'country' => 'Canada',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V160',
            'phone' => "+880\u{2013}1712\u{2013}345678",
        ])->assertSessionHasNoErrors();
        $this->assertSame('+880-1712-345678',
            QuoteRequest::firstOrFail()->phone);
    }

    public function test_v160_export_columns_dhaka_currency_buyer_type(): void
    {
        $columns = collect(QuoteRequestExporter::getColumns())
            ->keyBy(fn ($c) => $c->getName());
        $this->assertTrue($columns->has('buyer_type'));
        $this->assertSame('Created at (Dhaka)',
            $columns['created_at']->getLabel());
        $this->assertSame('EU', $columns['currency']
            ->formatState(' EU '));
        // UTC 00:30 = Dhaka 06:30 ek-i din.
        $this->assertSame('2026-12-31 06:30', $columns['created_at']
            ->formatState('2026-12-31 00:30:00'));
    }
}
