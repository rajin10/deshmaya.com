<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\Message;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V144 Sales: split contact, search oracle, legacy status/type, note, duplicates, assign oracle. */
class V144SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports',
            'email' => 'buyer144@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v144_split_contact_with_full_phone_field_masked(): void
    {
        // 3-way split + onno field e full phone: fragment gulao Hidden.
        $masked = ContactGuard::maskSplitRow(
            ['company' => '0171', 'country' => '234',
                'product' => '5678', 'message' => 'Call 01987654321 now'],
            ['company' => '0171', 'country' => '234',
                'product' => '5678', 'message' => 'Call Hidden now']);
        $this->assertSame('Hidden', $masked['company']);
        $this->assertSame('Hidden', $masked['country']);
        $this->assertSame('Hidden', $masked['product']);
        $this->assertSame('Call Hidden now', $masked['message']);

        // Normal row (date/price shoho) ager motoi pass.
        $normal = ['company' => 'Fresh Imports',
            'country' => 'United Kingdom', 'product' => '500 kg',
            'message' => 'Delivery 2026-01-01, price 1,250'];
        $this->assertSame($normal,
            ContactGuard::maskSplitRow($normal, $normal));

        // Ekta field ei contact, baki normal — baki thakbe.
        $single = ContactGuard::maskSplitRow(
            ['company' => 'Call 01712345678',
                'country' => 'United Kingdom', 'product' => 'Mango'],
            ['company' => 'Hidden',
                'country' => 'United Kingdom', 'product' => 'Mango']);
        $this->assertSame('United Kingdom', $single['country']);
        $this->assertSame('Mango', $single['product']);

        // Locked quote page eo ek-i masking.
        $viewer = $this->staff(StaffRole::SalesManager, 'Sales Viewer V144');
        $owner = $this->staff(StaffRole::SalesManager, 'Quote Owner V144');
        $quote = $this->quote([
            'company' => '0171', 'country' => '234',
            'product_name' => '5678', 'status' => 'reviewing',
            'assigned_to' => $owner->id,
            'message' => 'Call 01987654321 now',
        ]);
        $this->actingAs($viewer);
        $page = new SalesQuotes;
        $page->mount();
        $quotes = array_column($page->quotes, null, 'id');
        $this->assertFalse($quotes[$quote->id]['can_edit']);
        $this->assertSame('Hidden', $quotes[$quote->id]['company']);
        $this->assertSame('Hidden', $quotes[$quote->id]['country']);
        $this->assertSame('Hidden', $quotes[$quote->id]['product']);
        $this->assertStringNotContainsString('01987654321',
            (string) $quotes[$quote->id]['message']);
    }

    public function test_v144_short_digit_search_not_locked_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Sales Search V144');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Search V144');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'Locked456Co', 'country' => 'Country456Land',
            'product_name' => 'Mango456Fruit',
            'email' => 'locked456@example.com',
        ]);
        $this->quote([
            'status' => 'new', 'company' => 'Open456Co',
            'email' => 'open456@example.com',
        ]);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'TextsearchCoV144',
            'email' => 'textsearch144@example.com',
        ]);

        // 3-digit fragment diye locked quote khuje paoa jabe na;
        // open (editable) quote ekhono pawa jabe.
        $this->actingAs($viewer)->get('/sales/quotes?q=456')->assertOk()
            ->assertDontSee('Locked456Co')
            ->assertSee('Open456Co');
        // 2-digit fragment eo ek-i restriction.
        $this->get('/sales/quotes?q=45')->assertOk()
            ->assertDontSee('Locked456Co')
            ->assertSee('Open456Co');
        // Normal text search ager motoi sobar jonno.
        $this->get('/sales/quotes?q=TextsearchCoV144')->assertOk()
            ->assertSee('TextsearchCoV144');
        // Owner nije digit fragment diyeo pabe.
        $this->actingAs($owner)->get('/sales/quotes?q=456')->assertOk()
            ->assertSee('Locked456Co');
    }

    public function test_v144_legacy_system_message_not_editable(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Msg V144');
        $om = $this->staff(StaffRole::OperationManager, 'Manager Msg V144');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($sales, $om);
        $system = Message::create([
            'conversation_id' => $direct->id, 'sender_id' => $sales->id,
            'body' => 'Task assigned by system V144.',
            'type' => ' System ',
        ]);

        $this->actingAs($sales)->post(route('messages.update', $system->id), [
            'body' => 'Hacked history V144',
        ])->assertSessionHas('conversation_error',
            'System messages cannot be changed.');
        $this->assertSame('Task assigned by system V144.',
            $system->fresh()->body);

        $this->post(route('messages.delete', $system->id))
            ->assertSessionHas('conversation_error',
                'System messages cannot be changed.');
        $this->assertNotNull(Message::find($system->id));

        // Service level eo badha (OM shoho).
        try {
            $service->editMessage($om, $system->fresh(), 'Hacked V144');
            $this->fail('Legacy system message must not be editable.');
        } catch (\DomainException $e) {
            $this->assertSame('System messages cannot be changed.',
                $e->getMessage());
        }
        try {
            $service->deleteMessage($om, $system->fresh());
            $this->fail('Legacy system message must not be deletable.');
        } catch (\DomainException $e) {
            $this->assertSame('System messages cannot be changed.',
                $e->getMessage());
        }
        $this->assertNotNull(Message::find($system->id));
    }

    public function test_v144_legacy_status_casing_canonical_and_stock_known(): void
    {
        // Known status legacy casing e token na, canonical tai.
        $this->assertSame('held',
            ContactGuard::statusToken(' Held ', Shipment::STATUSES));
        $this->assertSame('available',
            ContactGuard::statusToken('Available', Product::STOCK_STATUSES));
        $this->assertTrue(ContactGuard::statusMatches(
            'available', ' Available ', Product::STOCK_STATUSES));

        // Unknown status ekhono token-i (raw ber hobe na).
        $token = ContactGuard::statusToken(
            'call 01712345678', Product::STOCK_STATUSES);
        $this->assertStringStartsWith('legacy:', (string) $token);
        $this->assertStringNotContainsString('01712345678', (string) $token);
        $this->assertTrue(ContactGuard::statusMatches(
            $token, 'call 01712345678', Product::STOCK_STATUSES));

        // Sales tools e legacy stock casing known-i dekhabe.
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Stock V144');
        $category = Category::create([
            'name' => 'Fruit V144', 'slug' => 'fruit-v144',
            'is_active' => true]);
        $available = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V144',
            'slug' => 'mango-v144', 'is_active' => true]);
        DB::table('products')->where('id', $available->id)
            ->update(['stock_status' => ' Available ']);
        $unknown = Product::create([
            'category_id' => $category->id, 'name' => 'Papaya V144',
            'slug' => 'papaya-v144', 'is_active' => true]);
        DB::table('products')->where('id', $unknown->id)
            ->update(['stock_status' => 'call 01712345678']);

        $this->actingAs($sales);
        $tools = new SalesTools;
        $tools->mount();
        $products = array_column($tools->products, null, 'id');
        $this->assertSame('available',
            $products[$available->id]['stock_status']);
        $this->assertTrue($products[$available->id]['stock_known']);
        $this->assertFalse($products[$unknown->id]['stock_known']);
        $this->assertStringStartsWith('legacy:',
            (string) $products[$unknown->id]['stock_status']);
    }

    public function test_v144_long_legacy_quote_note_unchanged_saves(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Note V144');
        $longNote = str_repeat('a', 2100);
        $quote = $this->quote([
            'assigned_to' => $sales->id, 'status' => 'quoted',
            'note' => $longNote,
        ]);

        // Hubohu same lomba note: already saved, max e atkabe na.
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => $longNote,
        ])->assertSessionHas('quote_status', 'Quote note already saved.');

        // Same note + amount bodol: save hobe, note thakbe.
        $this->post(route('quotes.details', $quote->id), [
            'note' => $longNote, 'amount' => '1250', 'currency' => 'BDT',
        ])->assertSessionHas('quote_status');
        $this->assertSame($longNote, $quote->fresh()->note);
        $this->assertEquals(1250, (float) $quote->fresh()->amount);

        // Bodlano lomba note ekhono badha.
        $this->post(route('quotes.details', $quote->id), [
            'note' => str_repeat('b', 2100),
        ])->assertSessionHasErrors('note');
        $this->assertSame($longNote, $quote->fresh()->note);

        // Choto notun note ager motoi save hobe.
        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Short note V144',
        ])->assertSessionHas('quote_status');
        $this->assertSame('Short note V144', $quote->fresh()->note);
    }

    public function test_v144_quick_task_unknown_status_duplicate_blocked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Quick V144');
        $assignee = $this->staff(StaffRole::ContentLead, 'Worker Quick V144');

        // Unknown legacy status ('pending') open-i — duplicate badha.
        $pending = Task::create([
            'title' => 'Pack cartons V144', 'assigned_to' => $assignee->id,
            'assigned_by' => $sales->id, 'status' => 'accepted',
            'priority' => 'normal']);
        DB::table('tasks')->where('id', $pending->id)
            ->update(['status' => ' Pending ']);
        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => 'Pack cartons V144', 'assigned_to' => $assignee->id,
        ])->assertSessionHas('task_error',
            'This open task is already saved for this person.');
        $this->assertSame(1,
            Task::where('title', 'Pack cartons V144')->count());

        // Approved/cancelled hole ek-i kaj abar deya jabe.
        foreach ([' Approved ' => 'Done job V144',
            ' Cancelled ' => 'Dropped job V144'] as $status => $title) {
            $done = Task::create([
                'title' => $title, 'assigned_to' => $assignee->id,
                'assigned_by' => $sales->id, 'status' => 'accepted',
                'priority' => 'normal']);
            DB::table('tasks')->where('id', $done->id)
                ->update(['status' => $status]);
            $this->post(route('tasks.quick'), [
                'title' => $title, 'assigned_to' => $assignee->id,
            ])->assertSessionHas('task_status');
            $this->assertSame(2, Task::where('title', $title)->count());
        }

        // Future-dated pending row legit task atkabe na.
        $future = Task::create([
            'title' => 'Future job V144', 'assigned_to' => $assignee->id,
            'assigned_by' => $sales->id, 'status' => 'accepted',
            'priority' => 'normal']);
        DB::table('tasks')->where('id', $future->id)->update([
            'status' => 'pending',
            'created_at' => now()->addDays(2)->toDateTimeString()]);
        $this->post(route('tasks.quick'), [
            'title' => 'Future job V144', 'assigned_to' => $assignee->id,
        ])->assertSessionHas('task_status');
        $this->assertSame(2, Task::where('title', 'Future job V144')->count());
    }

    public function test_v144_assign_quote_checks_before_validation_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Sales Assign V144');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Assign V144');

        // Onner quote: nonexistent id teo validation error na,
        // ek-i owner error (existence oracle bondho).
        $locked = $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'email' => 'locked144@example.com']);
        $this->actingAs($viewer)->post(route('quotes.assign', $locked->id), [
            'assigned_to' => 999999,
        ])->assertSessionHas('quote_error',
            'This quote has another owner. Ask OM to reassign.')
            ->assertSessionHasNoErrors();
        $this->post(route('quotes.assign', $locked->id), [
            'assigned_to' => $viewer->id,
        ])->assertSessionHas('quote_error',
            'This quote has another owner. Ask OM to reassign.')
            ->assertSessionHasNoErrors();
        $this->assertSame($owner->id, $locked->fresh()->assigned_to);

        // Future quote eo validation er agei ek-i error.
        $future = $this->quote(['email' => 'future144@example.com']);
        DB::table('quote_requests')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)->toDateTimeString()]);
        $this->post(route('quotes.assign', $future->id), [
            'assigned_to' => 999999,
        ])->assertSessionHas('quote_error',
            'This quote is not available yet.')
            ->assertSessionHasNoErrors();

        // Closed owner chara quote eo validation er age lock error.
        $closedFree = $this->quote([
            'status' => 'closed', 'email' => 'closedfree144@example.com']);
        $this->post(route('quotes.assign', $closedFree->id), [
            'assigned_to' => 999999,
        ])->assertSessionHas('quote_error',
            'Closed quote is locked; ask OM.')
            ->assertSessionHasNoErrors();

        // Nijer closed quote: onno/nonexistent owner e lock error,
        // same owner double submit ekhono success.
        $closedOwn = $this->quote([
            'assigned_to' => $viewer->id, 'status' => 'closed',
            'email' => 'closedown144@example.com']);
        $this->post(route('quotes.assign', $closedOwn->id), [
            'assigned_to' => 999999,
        ])->assertSessionHas('quote_error',
            'Closed quote is locked; ask OM.')
            ->assertSessionHasNoErrors();
        $this->post(route('quotes.assign', $closedOwn->id), [
            'assigned_to' => $viewer->id,
        ])->assertSessionHas('quote_status')
            ->assertSessionHasNoErrors();
        $this->assertSame($viewer->id, $closedOwn->fresh()->assigned_to);

        // Open quote e validation/assign ager motoi cholbe.
        $open = $this->quote(['email' => 'open144@example.com']);
        $this->post(route('quotes.assign', $open->id), [
            'assigned_to' => 999999,
        ])->assertSessionHasErrors('assigned_to');
        $this->post(route('quotes.assign', $open->id), [
            'assigned_to' => $owner->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($owner->id, $open->fresh()->assigned_to);
    }
}
