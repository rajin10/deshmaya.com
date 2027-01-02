<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\RoleOverview;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V147 Sales: closed/replied claim, search oracle, split mask, future task, delete oracle. */
class V147SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V147',
            'email' => 'buyer147s@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v147_closed_quote_same_status_no_owner_claim(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Closed V147');
        $dead = $this->staff(StaffRole::SalesManager, 'Dead Owner V147');
        $quote = $this->quote(['assigned_to' => $dead->id,
            'status' => 'closed']);
        $dead->delete();

        $this->actingAs($om)->post(route('quotes.status', $quote), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');
        $this->assertSame($dead->id, $quote->fresh()->assigned_to);

        $unowned = $this->quote(['status' => 'closed',
            'email' => 'unowned147@example.com']);
        $this->post(route('quotes.status', $unowned), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');
        $this->assertNull($unowned->fresh()->assigned_to);

        // Open dead-owner same-status claim ekhono hobe.
        $open = $this->quote(['assigned_to' => $dead->id,
            'status' => 'quoted', 'email' => 'open147@example.com']);
        $this->post(route('quotes.status', $open), [
            'status' => 'quoted',
        ])->assertSessionHas('quote_status');
        $this->assertSame($om->id, $open->fresh()->assigned_to);
    }

    public function test_v147_replied_contact_same_status_no_handler_claim(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Replied V147');
        $dead = $this->staff(StaffRole::SalesManager, 'Dead Handler V147');
        $contact = ContactMessage::create([
            'name' => 'Buyer', 'company' => 'Replied Co V147',
            'country' => 'Canada', 'email' => 'replied147@example.com',
            'subject' => 'Hi', 'message' => 'Hello', 'status' => 'replied',
            'handled_by' => $dead->id,
        ]);
        $dead->delete();

        $this->actingAs($sales)->post(route('contacts.status', $contact), [
            'status' => 'replied',
        ])->assertSessionHas('quote_status');
        $this->assertSame($dead->id, $contact->fresh()->handled_by);

        // Unclaimed read same-status claim ekhono hobe.
        $read = ContactMessage::create([
            'name' => 'Buyer', 'company' => 'Read Co V147',
            'country' => 'Canada', 'email' => 'read147@example.com',
            'subject' => 'Hi', 'message' => 'Hello', 'status' => 'read',
        ]);
        $this->post(route('contacts.status', $read), ['status' => 'read'])
            ->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $read->fresh()->handled_by);
    }

    public function test_v147_word_email_search_not_oracle_and_lock_label_masked(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Search V147');
        $owner = $this->staff(StaffRole::SalesManager, '5678');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'john at gmail dot com',
            'product_name' => 'UniqueFruitV147',
            'email' => 'locked147@example.com',
        ]);

        $this->actingAs($viewer)->get('/sales/quotes?q=john at gmail')
            ->assertOk()->assertDontSee('UniqueFruitV147');
        $this->get('/sales/quotes?q=gmail dot com')
            ->assertOk()->assertDontSee('UniqueFruitV147');
        $this->get('/sales/quotes?q=john_at_gmail')
            ->assertOk()->assertDontSee('UniqueFruitV147');

        // Split owner fragment lock_label eo na.
        $split = $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => '0171234', 'product_name' => 'SplitFruitV147',
            'email' => 'split147@example.com',
        ]);
        // Ager search query request e theke gele split
        // quote filter hoye jeto — fresh request e mount.
        app()->instance('request',
            \Illuminate\Http\Request::create('/sales/quotes'));
        $page = new SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)->firstWhere('id', $split->id);
        $this->assertNotNull($row);
        $this->assertStringNotContainsString('5678', $row['lock_label']);
    }

    public function test_v147_home_calendar_split_and_future_task_hidden(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Home V147');
        $task = Task::create([
            'title' => 'Call 0171234', 'brief' => 'Normal brief',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => 'normal',
            'due_at' => now()->addDay(),
        ]);
        $task->checklist()->create(['label' => '5678', 'sort' => 0]);

        $this->actingAs($sales);
        $home = new RoleOverview;
        $home->mount();
        $row = collect($home->myTasks)->firstWhere('id', $task->id);
        $this->assertNotNull($row);
        $json = json_encode($row);
        $this->assertFalse(
            str_contains($json, '0171234') && str_contains($json, '5678'),
            'Split phone fragments both visible on Home');

        $tools = new SalesTools;
        $tools->mount();
        $calJson = json_encode($tools->calendar);
        $this->assertStringNotContainsString('5678', $calJson);

        // Future task count/list e na.
        $future = Task::create([
            'title' => 'Future task V147',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => 'normal',
            'due_at' => now()->subDay(),
        ]);
        DB::table('tasks')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)]);
        $home2 = new RoleOverview;
        $home2->mount();
        $this->assertSame(1, $home2->openTasks);
        $this->assertNotContains($future->id,
            array_column($home2->myTasks, 'id'));
        $tools2 = new SalesTools;
        $tools2->mount();
        $this->assertSame(1, $tools2->calendarTotal);
    }

    public function test_v147_assign_malformed_same_owner_no_claim(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Assign V147');
        $dead = $this->staff(StaffRole::SalesManager, 'Dead Assign V147');
        $quote = $this->quote(['assigned_to' => $dead->id,
            'status' => 'quoted']);
        $dead->delete();

        $this->actingAs($sales)->post(route('quotes.assign', $quote), [
            'assigned_to' => $dead->id.'abc',
        ]);
        $this->assertSame($dead->id, $quote->fresh()->assigned_to);

        // Hubohu id string claim ekhono hobe.
        $this->post(route('quotes.assign', $quote), [
            'assigned_to' => (string) $dead->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
    }

    public function test_v147_delete_oracle_and_whitespace_details(): void
    {
        $salesA = $this->staff(StaffRole::SalesManager, 'Sales A V147');
        $salesB = $this->staff(StaffRole::SalesManager, 'Sales B V147');
        $reminder = GreetingReminder::create([
            'user_id' => $salesA->id, 'name' => 'Buyer V147',
            'remind_on' => now('Asia/Dhaka')->addDay()->toDateString(),
            'type' => 'new_year',
        ]);
        $this->actingAs($salesB)->post(
            route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_status', 'Already deleted.');
        $this->assertNotNull($reminder->fresh());
        $this->post(route('greeting-reminders.delete', 999999))
            ->assertSessionHas('sales_status', 'Already deleted.');

        $category = Category::create(['name' => 'Vegetables V147']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Chilli V147',
            'is_active' => true,
        ]);
        $note = PriceNote::create([
            'product_id' => $product->id, 'note' => 'Price steady V147',
            'created_by' => $salesA->id,
        ]);
        $this->post(route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status', 'Already deleted.');
        $this->assertNotNull($note->fresh());

        // Whitespace-only amount/follow-up clear hobe, error na.
        $quote = $this->quote([
            'assigned_to' => $salesB->id, 'status' => 'quoted',
            'amount' => 1250, 'currency' => 'BDT',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        $this->post(route('quotes.details', $quote), [
            'amount' => '   ', 'currency' => ' ', 'follow_up_at' => ' ',
        ])->assertSessionHas('quote_status');
        $this->assertNull($quote->fresh()->amount);
        $this->assertNull($quote->fresh()->follow_up_at);
    }
}
