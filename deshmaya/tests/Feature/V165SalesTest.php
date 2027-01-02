<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V165 Sales: NANP bare dedupe, intl search local stored, future greeting. */
class V165SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V165',
            'email' => 'buyer165@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v165_nanp_bare_phone_dedupes_with_intl(): void
    {
        Mail::fake();
        $payload = ['name' => 'US Buyer V165', 'company' => 'Stateside V165',
            'email' => 'us165@example.com', 'country' => 'United States',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V165'];
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '(212) 555-0123']);
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+1 212 555 0123']);
        $this->assertSame(1, QuoteRequest::count());

        // Country NANP na hole bare number guess hobe na —
        // alada lead-i thakbe (UK V164 er motoi).
        $other = ['name' => 'Other Buyer V165', 'company' => 'Other V165',
            'email' => 'other165@example.com', 'country' => 'Germany',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V165'];
        $this->post(route('request-quote.submit'),
            $other + ['phone' => '2125550123']);
        $this->post(route('request-quote.submit'),
            $other + ['phone' => '+1 212 555 0123']);
        $this->assertSame(3, QuoteRequest::count());
    }

    public function test_v165_intl_search_finds_bare_local_stored(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Search V165');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'UK Local Stored V165',
            'phone' => '07700 900123',
            'email' => 'uklocal165@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'US Local Stored V165',
            'country' => 'United States',
            'phone' => '(212) 555-0123',
            'email' => 'uslocal165@example.com']);

        $this->actingAs($sales);
        // Intl form diye search korle bare local stored o milbe.
        $this->get('/sales/quotes?q='.urlencode('+44 7700 900123'))
            ->assertOk()->assertSee('UK Local Stored V165')
            ->assertDontSee('US Local Stored V165');
        $this->get('/sales/quotes?q='.urlencode('+1 212 555 0123'))
            ->assertOk()->assertSee('US Local Stored V165')
            ->assertDontSee('UK Local Stored V165');
    }

    public function test_v165_future_greeting_not_duplicate_or_listed(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V165');
        $remindOn = now('Asia/Dhaka')->addDays(3)->toDateString();
        $future = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Future Buyer V165',
            'remind_on' => $remindOn, 'type' => 'birthday',
            'note' => 'Call V165',
        ]);
        $future->forceFill(['created_at' => now()->addDay()])->save();

        // Future row list e nai, tai ek-i reminder abar
        // dile duplicate bole atke jabe na.
        $this->actingAs($sales)
            ->post(route('greeting-reminders.store'), [
                'name' => 'Future Buyer V165',
                'remind_on' => $remindOn, 'type' => 'birthday',
                'note' => 'Call V165',
            ])->assertSessionHas('sales_status');
        $this->assertSame(2, GreetingReminder::count());

        // Page e sudhu asol (non-future) tai dekhabe —
        // future row alada name e lukano thakbe.
        $hidden = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Hidden Future V165',
            'remind_on' => $remindOn, 'type' => 'eid',
        ]);
        $hidden->forceFill(['created_at' => now()->addDay()])->save();
        $this->get('/sales/sales-tools')
            ->assertOk()->assertSee('Future Buyer V165')
            ->assertDontSee('Hidden Future V165');
    }

    public function test_v165_contact_read_claims_handler(): void
    {
        // V165: StaffQuoteController parse error chilo —
        // contact status path-i cholto na.
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Contact V165');
        $contact = ContactMessage::create([
            'name' => 'Buyer V165', 'company' => 'Fresh V165',
            'email' => 'contact165@example.com',
            'country' => 'United Kingdom',
            'message' => 'Hello V165', 'status' => 'new',
        ]);

        $this->actingAs($sales)
            ->post(route('contacts.status', $contact->id),
                ['status' => 'read'])
            ->assertSessionHas('quote_status');
        $this->assertSame('read', $contact->fresh()->status);
        $this->assertSame($sales->id, (int) $contact->fresh()->handled_by);
    }

    public function test_v165_quote_my_local_phone_dedupes_with_intl(): void
    {
        Mail::fake();
        $payload = ['name' => 'MY Quote V165', 'company' => 'Fresh V165',
            'email' => 'myq165@example.com', 'country' => 'Malaysia',
            'quantity' => 5, 'unit' => 'kg', 'message' => 'Hello V165'];
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '012-345 6789']);
        $this->post(route('request-quote.submit'),
            $payload + ['phone' => '+60 12-345 6789']);
        $this->assertSame(1, QuoteRequest::count());
    }
}
