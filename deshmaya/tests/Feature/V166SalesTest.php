<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V166 Sales: country-aware WhatsApp/Call, alias dedupe, Gulf, slug. */
class V166SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V166',
            'email' => 'buyer166@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v166_foreign_local_phone_buttons_use_own_country(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Phone V166');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'SA Local V166', 'country' => 'Saudi Arabia',
            'phone' => '0501234567', 'email' => 'sa166@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'UK Local V166', 'country' => 'United Kingdom',
            'phone' => '07700 900123', 'email' => 'uk166@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'US Local V166', 'country' => 'United States',
            'phone' => '(212) 555-0123', 'email' => 'us166@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'MY Local V166', 'country' => 'Malaysia',
            'phone' => '012-345 6789', 'email' => 'my166@example.com']);

        // SA local age BD landline bhebe wa.me/880... hoto —
        // price reply BD stranger er kache jete parto.
        $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()
            ->assertSee('966501234567')
            ->assertDontSee('880501234567')
            ->assertSee('447700900123')
            ->assertSee('12125550123')
            ->assertSee('60123456789');
    }

    public function test_v166_country_alias_dedupes_quote_and_contact(): void
    {
        Mail::fake();
        $payload = ['name' => 'UK Buyer V166', 'company' => 'Alias Co V166',
            'email' => 'alias166@example.com',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V166'];
        $this->post(route('request-quote.submit'), $payload + [
            'country' => 'UK', 'phone' => '07700 900123']);
        $this->post(route('request-quote.submit'), $payload + [
            'country' => 'United Kingdom', 'phone' => '+44 7700 900123']);
        $this->assertSame(1, QuoteRequest::count());

        $contact = ['name' => 'UK Contact V166', 'company' => 'Alias Co V166',
            'email' => 'aliasc166@example.com', 'message' => 'Hello V166'];
        $this->post(route('contact.submit'), $contact + [
            'country' => 'England', 'phone' => '07700 900124']);
        $this->post(route('contact.submit'), $contact + [
            'country' => 'UK', 'phone' => '+44 7700 900124']);
        $this->assertSame(1, ContactMessage::count());
    }

    public function test_v166_gulf_bare_local_dedupes_with_intl(): void
    {
        Mail::fake();
        $payload = ['name' => 'QA Buyer V166', 'company' => 'Gulf Co V166',
            'email' => 'qa166@example.com', 'country' => 'Qatar',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V166'];
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '55123456']);
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+974 55123456']);
        $this->assertSame(1, QuoteRequest::count());

        // Country Gulf na hole bare 8-digit guess hobe na.
        $other = ['name' => 'DE Buyer V166', 'company' => 'Gulf Co V166',
            'email' => 'de166@example.com', 'country' => 'Germany',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V166'];
        $this->post(route('request-quote.submit'),
            $other + ['phone' => '55123456']);
        $this->post(route('request-quote.submit'),
            $other + ['phone' => '+974 55123456']);
        $this->assertSame(3, QuoteRequest::count());
    }

    public function test_v166_inactive_product_slug_stays_selected(): void
    {
        Mail::fake();
        $category = Category::create(['name' => 'Cat V166 '.uniqid()]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V166',
            'is_active' => false,
        ]);

        $this->get(route('request-quote', ['product' => $product->slug]))
            ->assertOk()->assertSee('Mango V166 (inactive)');

        $this->post(route('request-quote.submit'), [
            'name' => 'Slug Buyer V166', 'company' => 'Slug Co V166',
            'email' => 'slug166@example.com',
            'country' => 'United Kingdom', 'phone' => '+44 7700 900123',
            'product_id' => $product->id,
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V166',
        ]);
        $this->assertSame('Mango V166',
            QuoteRequest::firstOrFail()->product_name);
    }
}
