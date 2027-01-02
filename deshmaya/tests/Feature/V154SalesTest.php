<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Admin\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ListQuoteRequests;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** V154 Sales: admin claim/credit, dedupe lead, trunk-0 phone, int id, padded currency, bail. */
class V154SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function admin(): User
    {
        $admin = User::factory()->create(['name' => 'Admin V154']);
        $admin->forceFill(['is_admin' => true, 'is_active' => true])->save();
        Filament::setCurrentPanel('admin');

        return $admin;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V154',
            'email' => 'buyer154@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    protected function contact(array $extra = []): ContactMessage
    {
        return ContactMessage::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V154',
            'email' => 'contact154@example.com',
            'country' => 'United Kingdom', 'subject' => 'Enquiry',
            'message' => 'Hello', 'status' => 'new',
        ], $extra));
    }

    public function test_v154_admin_same_status_closed_keeps_owner(): void
    {
        $admin = $this->admin();
        $owner = $this->staff(StaffRole::SalesManager, 'Closer V154');
        $closedAt = '2026-12-20 10:00:00';
        $quote = $this->quote(['assigned_to' => $owner->id,
            'status' => 'closed', 'closed_at' => $closedAt]);
        $unowned = $this->quote(['status' => 'closed',
            'email' => 'unowned154@example.com',
            'closed_at' => $closedAt]);
        $owner->delete();

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $quote,
                data: ['status' => QuoteRequest::STATUS_CLOSED])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $unowned,
                data: ['status' => QuoteRequest::STATUS_CLOSED])
            ->assertHasNoTableActionErrors();

        // Credit je close koreche tar-i; unowned o claim hobe na.
        $this->assertSame($owner->id, $quote->fresh()->assigned_to);
        $this->assertSame($closedAt,
            $quote->fresh()->closed_at->format('Y-m-d H:i:s'));
        $this->assertNull($unowned->fresh()->assigned_to);
    }

    public function test_v154_admin_dead_owner_claim_and_clear(): void
    {
        $admin = $this->admin();
        $inactive = $this->staff(StaffRole::SalesManager, 'Inactive V154');
        $inactive->forceFill(['is_active' => false])->save();
        $roleChanged = $this->staff(StaffRole::BusinessDevelopment, 'Role V154');
        $claim = $this->quote(['assigned_to' => $inactive->id,
            'status' => 'reviewing']);
        $clear = $this->quote(['assigned_to' => $roleChanged->id,
            'status' => 'reviewing', 'email' => 'clear154@example.com']);
        $close = $this->quote(['assigned_to' => $roleChanged->id,
            'status' => 'quoted', 'email' => 'close154@example.com']);

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $claim,
                data: ['status' => QuoteRequest::STATUS_QUOTED])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $clear,
                data: ['status' => QuoteRequest::STATUS_NEW])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $close,
                data: ['status' => QuoteRequest::STATUS_CLOSED])
            ->assertHasNoTableActionErrors();

        $this->assertSame($admin->id, $claim->fresh()->assigned_to);
        $this->assertNull($clear->fresh()->assigned_to);
        $this->assertSame($admin->id, $close->fresh()->assigned_to);
        $this->assertNotNull($close->fresh()->closed_at);
    }

    public function test_v154_admin_same_status_replied_keeps_handler(): void
    {
        $admin = $this->admin();
        $handler = $this->staff(StaffRole::SalesManager, 'Replier V154');
        $readAt = '2026-12-20 10:00:00';
        $contact = $this->contact(['handled_by' => $handler->id,
            'status' => 'replied', 'read_at' => $readAt]);
        $unclaimed = $this->contact(['status' => 'replied',
            'email' => 'unclaimed154@example.com']);
        $handler->delete();

        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->callTableAction('update_status', $contact,
                data: ['status' => ContactMessage::STATUS_REPLIED])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->callTableAction('update_status', $unclaimed,
                data: ['status' => ContactMessage::STATUS_REPLIED])
            ->assertHasNoTableActionErrors();

        $this->assertSame($handler->id, $contact->fresh()->handled_by);
        $this->assertSame($readAt,
            $contact->fresh()->read_at->format('Y-m-d H:i:s'));
        $this->assertNull($unclaimed->fresh()->handled_by);
        $this->assertNull($unclaimed->fresh()->read_at);
    }

    public function test_v154_admin_dead_handler_claim_and_clear(): void
    {
        $admin = $this->admin();
        $inactive = $this->staff(StaffRole::SalesManager, 'Inactive H V154');
        $inactive->forceFill(['is_active' => false])->save();
        $roleChanged = $this->staff(StaffRole::BusinessDevelopment, 'Role H V154');
        $claim = $this->contact(['handled_by' => $inactive->id,
            'status' => 'read', 'read_at' => '2026-12-20 10:00:00']);
        $clear = $this->contact(['handled_by' => $roleChanged->id,
            'status' => 'read', 'read_at' => '2026-12-20 10:00:00',
            'email' => 'clearh154@example.com']);

        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->callTableAction('update_status', $claim,
                data: ['status' => ContactMessage::STATUS_REPLIED])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->callTableAction('update_status', $clear,
                data: ['status' => ContactMessage::STATUS_NEW])
            ->assertHasNoTableActionErrors();

        $this->assertSame($admin->id, $claim->fresh()->handled_by);
        $this->assertNull($clear->fresh()->handled_by);
        $this->assertNull($clear->fresh()->read_at);
    }

    public function test_v154_active_product_not_deduped_against_null_snapshot(): void
    {
        $product = Product::factory()->create([
            'name' => 'Mango V154', 'is_active' => true]);
        // Ager snapshot row: product_id null, naam hubohu same —
        // onno same-name product er lead hote pare.
        $this->quote(['product_id' => null,
            'product_name' => 'Mango V154', 'message' => null]);
        $payload = [
            'name' => 'Buyer', 'company' => 'Fresh Imports V154',
            'email' => 'buyer154@example.com',
            'country' => 'United Kingdom',
            'product_id' => $product->id,
            'quantity' => 5, 'unit' => 'kg', 'phone' => '01712345678',
        ];

        $this->post('/request-a-quote', $payload)
            ->assertSessionHas('status');
        $this->assertSame(2, QuoteRequest::count());

        // Hubohu resubmit ekhon asol id row er sathe dedupe hobe.
        $this->post('/request-a-quote', $payload)
            ->assertSessionHas('status');
        $this->assertSame(2, QuoteRequest::count());
    }

    public function test_v154_trunk_zero_phone_dedupe(): void
    {
        $payload = [
            'name' => 'Buyer Trunk', 'company' => 'Fresh Trunk',
            'email' => 'trunk154@example.com',
            'country' => 'United Kingdom',
            'quantity' => 5, 'unit' => 'kg',
            'phone' => '+8801712345678',
        ];
        $this->post('/request-a-quote', $payload)
            ->assertSessionHas('status');
        $this->post('/request-a-quote',
            array_merge($payload, ['phone' => '+880 01712345678']))
            ->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::count());

        $contact = [
            'name' => 'Buyer Trunk', 'company' => 'Fresh Trunk',
            'email' => 'trunk154@example.com',
            'country' => 'United Kingdom',
            'message' => 'Hello trunk', 'phone' => '+8801712345678',
        ];
        $this->post('/contact-us', $contact)
            ->assertSessionHas('status');
        $this->post('/contact-us',
            array_merge($contact, ['phone' => '+880 01712345678']))
            ->assertSessionHas('status');
        $this->assertSame(1, ContactMessage::count());
    }

    public function test_v154_non_integer_product_id_rejected(): void
    {
        $product = Product::factory()->create([
            'name' => 'Inactive V154', 'is_active' => false]);
        $base = [
            'name' => 'Buyer Int', 'company' => 'Fresh Int',
            'email' => 'int154@example.com',
            'country' => 'United Kingdom',
            'quantity' => 5, 'unit' => 'kg',
        ];
        foreach ([$product->id + 0.9, '1e3',
            '99999999999999999999999999'] as $bad) {
            $this->postJson('/request-a-quote',
                array_merge($base, ['product_id' => $bad]))
                ->assertStatus(422);
        }
        // (float) id json_encode e int hoye jay — raw
        // JSON e "1.0" pathale float guard dhora porbe.
        $raw = json_encode($base);
        $raw = substr($raw, 0, -1)
            .',"product_id":'.$product->id.'.0}';
        $this->call('POST', '/request-a-quote', [], [], [],
            ['CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json'], $raw)
            ->assertStatus(422);
        $this->assertSame(0, QuoteRequest::count());
        // Bad submit gula form throttle kheye feleche —
        // legit submit er age rate limit reset.
        \Illuminate\Support\Facades\Cache::flush();

        // Exact int inactive product ekhono snapshot lead hobe.
        $this->post('/request-a-quote',
            array_merge($base, ['product_id' => $product->id]))
            ->assertSessionHas('status');
        $row = QuoteRequest::firstOrFail();
        $this->assertNull($row->product_id);
        $this->assertSame('Inactive V154', $row->product_name);

        // +/leading-zero digit-string o integer shape.
        $this->post('/request-a-quote', array_merge($base, [
            'name' => 'Buyer Int Two', 'email' => 'int154b@example.com',
            'product_id' => '+00'.$product->id,
        ]))->assertSessionHas('status');
        $this->assertSame(2, QuoteRequest::count());
    }

    public function test_v154_padded_currency_saves_canonical(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Cur V154');
        $quote = $this->quote(['assigned_to' => $sales->id,
            'status' => 'reviewing', 'amount' => 100,
            'currency' => 'EU ']);
        $this->actingAs($sales)
            ->post(route('quotes.details', $quote->id), [
                'note' => 'V154 note', 'amount' => '120',
                'currency' => 'EU ',
            ])->assertSessionHas('quote_status')
            ->assertSessionHasNoErrors();
        $this->assertSame('EU', $quote->fresh()->currency);
        $this->assertSame('120.00', (string) $quote->fresh()->amount);

        $lower = $this->quote(['assigned_to' => $sales->id,
            'status' => 'reviewing', 'amount' => 50,
            'currency' => 'eu', 'email' => 'lower154@example.com']);
        $this->post(route('quotes.details', $lower->id), [
            'note' => 'V154 lower', 'amount' => '60',
            'currency' => 'eu',
        ])->assertSessionHas('quote_status')
            ->assertSessionHasNoErrors();
        $this->assertSame('EU', $lower->fresh()->currency);
    }

    public function test_v154_nested_array_ids_rejected_not_500(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Bail V154');
        $quote = $this->quote();

        $this->postJson('/request-a-quote', [
            'name' => 'Buyer Bail', 'email' => 'bail154@example.com',
            'country' => 'United Kingdom', 'product_id' => [[1]],
            'quantity' => 5, 'unit' => 'kg',
        ])->assertStatus(422);
        $this->actingAs($sales)->postJson(
            route('quotes.assign', $quote), ['assigned_to' => [[1]]])
            ->assertStatus(422);
        $this->postJson(route('price-notes.store'), [
            'product_id' => [[1]], 'note' => 'Price note V154',
        ])->assertStatus(422);
        $this->postJson(route('tasks.quick'), [
            'title' => 'Task V154', 'assigned_to' => [[1]],
        ])->assertStatus(422);

        $this->assertSame(1, QuoteRequest::count());
        $this->assertNull($quote->fresh()->assigned_to);
    }
}
