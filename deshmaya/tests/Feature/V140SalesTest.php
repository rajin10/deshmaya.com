<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Category;
use App\Models\GreetingReminder;
use App\Models\Message;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V140 Sales: dead-owner quote, split contact, legacy role, greeting, category link. */
class V140SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staffUser(StaffRole $role, string $name = 'Staff'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer V140', 'company' => 'Fresh Imports V140',
            'email' => 'buyer140@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v140_dead_owner_quote_claimable_alive_owner_locked(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V140');
        $dead = $this->staffUser(StaffRole::SalesManager, 'Dead Owner V140');
        $alive = $this->staffUser(StaffRole::SalesManager, 'Alive Owner V140');
        $due = now('Asia/Dhaka')->toDateString();
        $deadQuote = $this->quote([
            'email' => 'dead140@example.com', 'assigned_to' => $dead->id,
            'amount' => 1250, 'currency' => 'USD', 'follow_up_at' => $due]);
        $aliveQuote = $this->quote([
            'email' => 'alive140@example.com', 'assigned_to' => $alive->id,
            'amount' => 2500, 'currency' => 'USD', 'follow_up_at' => $due]);
        $dead->delete();

        // Page: dead-owner quote khola (details + amount +
        // follow-up WhatsApp), alive-owner ekhono locked.
        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $quotes = array_column($page->quotes, null, 'id');
        $this->assertTrue($quotes[$deadQuote->id]['can_edit']);
        $this->assertSame('dead140@example.com',
            $quotes[$deadQuote->id]['email']);
        $this->assertSame('1250', $quotes[$deadQuote->id]['amount']);
        $this->assertFalse($quotes[$aliveQuote->id]['can_edit']);
        $this->assertNull($quotes[$aliveQuote->id]['email']);
        $this->assertNull($quotes[$aliveQuote->id]['amount']);
        $followUps = array_column($page->dueFollowUps, null, 'id');
        $this->assertTrue($followUps[$deadQuote->id]['can_edit']);
        $this->assertSame('8801712345678',
            $followUps[$deadQuote->id]['whatsapp']);
        $this->assertFalse($followUps[$aliveQuote->id]['can_edit']);
        $this->assertNull($followUps[$aliveQuote->id]['whatsapp']);

        // Search eo dead-owner secret field mile, alive mile na.
        $this->get('/sales/quotes?q=dead140')->assertOk()
            ->assertSee('dead140@example.com');
        $this->get('/sales/quotes?q=alive140')->assertOk()
            ->assertDontSee('alive140@example.com');

        // Alive owner lock ekhono ache.
        $this->post(route('quotes.status', $aliveQuote->id),
            ['status' => 'closed'])->assertSessionHas('quote_error');
        $this->assertSame('new', $aliveQuote->fresh()->status);
        $this->assertSame($alive->id, $aliveQuote->fresh()->assigned_to);

        // Dead-owner close korle credit actor er kache jabe.
        $this->post(route('quotes.status', $deadQuote->id),
            ['status' => 'closed'])->assertSessionHas('quote_status');
        $this->assertSame('closed', $deadQuote->fresh()->status);
        $this->assertSame($sales->id, $deadQuote->fresh()->assigned_to);
    }

    public function test_v140_inactive_role_changed_legacy_owner_quote_claimable(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Claim V140');
        $inactive = $this->staffUser(StaffRole::SalesManager, 'Inactive V140');
        $inactive->forceFill(['is_active' => false])->save();
        $bd = $this->staffUser(StaffRole::BusinessDevelopment, 'Bd Owner V140');
        $legacy = $this->staffUser(StaffRole::SalesManager, 'Legacy Owner V140');
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $legacy->id)->update(['role' => 'legacy_role']);

        // Details edit e inactive-owner quote claim.
        $inactiveQuote = $this->quote(['assigned_to' => $inactive->id]);
        $this->actingAs($sales)
            ->post(route('quotes.details', $inactiveQuote->id),
                ['note' => 'Claimed note V140'])
            ->assertSessionHas('quote_status');
        $this->assertSame('Claimed note V140', $inactiveQuote->fresh()->note);
        $this->assertSame($sales->id, $inactiveQuote->fresh()->assigned_to);

        // Assign e role-bodlano (BD) owner quote claim.
        $bdQuote = $this->quote(['assigned_to' => $bd->id]);
        $this->post(route('quotes.assign', $bdQuote->id),
            ['assigned_to' => $sales->id])
            ->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $bdQuote->fresh()->assigned_to);

        // Status change e invalid legacy role owner quote claim.
        $legacyQuote = $this->quote(['assigned_to' => $legacy->id]);
        $this->post(route('quotes.status', $legacyQuote->id),
            ['status' => 'quoted'])->assertSessionHas('quote_status');
        $this->assertSame('quoted', $legacyQuote->fresh()->status);
        $this->assertSame($sales->id, $legacyQuote->fresh()->assigned_to);
    }

    public function test_v140_split_contact_shipment_and_price_note_rejected(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager, 'Manager V140');
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Split V140');

        // Phone product + country te bhag: alada pass, jora dhora.
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Mango 01712', 'country' => '345678 road',
            'status' => 'planned',
        ])->assertSessionHas('sales_error');
        $this->assertSame(0, Shipment::count());

        // Normal shipment ekhono save hobe.
        $this->post(route('shipments.store'), [
            'product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'planned',
        ])->assertSessionHas('sales_status');
        $this->assertSame(1, Shipment::count());

        // Phone product name + price note e bhag: jora dhora.
        $category = Category::create([
            'name' => 'Fruit V140', 'slug' => 'fruit-v140',
            'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Mango 01712', 'slug' => 'mango-01712-v140',
            'is_active' => true]);
        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id,
            'note' => '345678 road price up',
        ])->assertSessionHas('sales_error');
        $this->assertSame(0, PriceNote::count());

        // Normal price note ekhono save hobe.
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id,
            'note' => 'Price up this week',
        ])->assertSessionHas('sales_status');
        $this->assertSame(1, PriceNote::count());
    }

    public function test_v140_legacy_role_message_edit_delete_not_crash(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Msg V140');
        $om = $this->staffUser(StaffRole::OperationManager, 'Manager Msg V140');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($sales, $om);
        $mine = $service->send($sales, $direct, 'Hello V140');
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $sales->id)->update(['role' => 'legacy_role']);

        $this->actingAs($sales->fresh())
            ->post(route('messages.update', $mine->id),
                ['body' => 'Changed V140'])
            ->assertSessionHas('conversation_error');
        $this->assertSame('Hello V140', $mine->fresh()->body);

        $this->post(route('messages.delete', $mine->id))
            ->assertSessionHas('conversation_error');
        $this->assertNotNull(Message::find($mine->id));
    }

    public function test_v140_viewer_and_role_removed_cannot_delete_greeting(): void
    {
        $viewer = $this->staffUser(StaffRole::Viewer, 'Viewer V140');
        $viewerReminder = GreetingReminder::create([
            'user_id' => $viewer->id, 'name' => 'Buyer Viewer V140',
            'remind_on' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'type' => 'greeting']);
        $this->actingAs($viewer)
            ->post(route('greeting-reminders.delete', $viewerReminder->id))
            ->assertSessionHas('sales_error');
        $this->assertNotNull(GreetingReminder::find($viewerReminder->id));

        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Greet V140');
        $salesReminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Sales V140',
            'remind_on' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'type' => 'greeting']);
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $sales->id)->update(['role' => 'legacy_role']);
        $this->actingAs($sales->fresh())
            ->post(route('greeting-reminders.delete', $salesReminder->id))
            ->assertSessionHas('sales_error');
        $this->assertNotNull(GreetingReminder::find($salesReminder->id));

        // V155: SalesTools page er motoi sudhu Sales/OM/
        // admin — onno staff nijer reminder o muchte
        // parbe na (age isStaff gate e parto).
        $staff = $this->staffUser(StaffRole::ContentLead, 'Content V140');
        $staffReminder = GreetingReminder::create([
            'user_id' => $staff->id, 'name' => 'Buyer Staff V140',
            'remind_on' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'type' => 'greeting']);
        $this->actingAs($staff)
            ->post(route('greeting-reminders.delete', $staffReminder->id))
            ->assertSessionHas('sales_error');
        $this->assertNotNull(GreetingReminder::find($staffReminder->id));
    }

    public function test_v140_inactive_category_product_page_no_dead_link(): void
    {
        $category = Category::create([
            'name' => 'Hidden Fruit V140', 'slug' => 'hidden-fruit-v140',
            'is_active' => false]);
        Product::create([
            'category_id' => $category->id, 'name' => 'Hidden Mango V140',
            'slug' => 'hidden-mango-v140', 'is_active' => true]);
        Product::create([
            'category_id' => $category->id, 'name' => 'Hidden Papaya V140',
            'slug' => 'hidden-papaya-v140', 'is_active' => true]);

        $this->get(route('products.show', 'hidden-mango-v140'))
            ->assertOk()
            ->assertSee('Hidden Mango V140')
            ->assertDontSee(route('products.category', $category->slug))
            ->assertDontSee('Hidden Fruit V140');
        $this->get(route('products.category', $category->slug))
            ->assertNotFound();
    }
}
