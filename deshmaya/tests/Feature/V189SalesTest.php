<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\AttendanceSession;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** V189 Sales: separator status, NBSP twin/param/currency/unit, due cap note. */
class V189SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v189_separator_status_and_null_task(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Sep V189');
        foreach (['half day', 'half-day'] as $i => $status) {
            $row = AttendanceSession::create([
                'user_id' => $sales->id,
                'work_date' => now('Asia/Dhaka')->subDays($i)->toDateString(),
                'status' => 'present',
            ]);
            DB::table('attendance_sessions')->where('id', $row->id)
                ->update(['status' => $status]);
        }
        foreach (['qa review', 'qa-review'] as $i => $status) {
            $task = Task::create([
                'title' => 'Waiting V189 '.$i, 'assigned_to' => $sales->id,
                'assigned_by' => $sales->id, 'status' => 'submitted',
            ]);
            DB::table('tasks')->where('id', $task->id)
                ->update(['status' => $status]);
        }
        // Legacy DB te status null thakte pare (schema ekhon
        // NOT NULL) — test er jonno nullable kore nao.
        Schema::table('tasks', fn ($t) => $t->string('status')
            ->nullable()->change());
        $nullTask = Task::create([
            'title' => 'Null Status V189', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'new',
        ]);
        DB::table('tasks')->where('id', $nullTask->id)
            ->update(['status' => null]);

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(2, $page->weekly['attendance_days']);
        $this->assertSame(2, $page->scorecard['waiting']);
        $this->assertSame(3, $page->calendarTotal);
        $titles = collect($page->calendar)->flatten(1)
            ->pluck('title')->all();
        $this->assertContains('Null Status V189', $titles);
        $waiting = collect($page->calendar['Waiting for review'] ?? [])
            ->pluck('title')->all();
        $this->assertContains('Waiting V189 0', $waiting);
        $this->assertContains('Waiting V189 1', $waiting);

        // Null-status open task duplicate guard eo dhora porbe.
        $before = Task::count();
        $this->post(route('tasks.quick'), [
            'title' => 'Null Status V189', 'assigned_to' => $sales->id,
        ])->assertSessionHas('task_error');
        $this->assertSame($before, Task::count());
    }

    public function test_v189_proof_separator_status(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Proof V189');
        $this->actingAs($sales);
        foreach (['in progress', 'in-progress'] as $i => $status) {
            $task = Task::create([
                'title' => 'Proof V189 '.$i, 'assigned_to' => $sales->id,
                'assigned_by' => $sales->id, 'status' => 'accepted',
            ]);
            DB::table('tasks')->where('id', $task->id)
                ->update(['status' => $status]);
            $this->post(route('tasks.submit-proof', $task->id), [
                'proof_note' => 'Done V189 '.$i,
            ])->assertSessionHas('task_status');
            $this->assertSame('submitted', $task->fresh()->status);
        }
    }

    public function test_v189_nbsp_twin_and_stock_shipment(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Twin V189');
        $other = $this->staff(StaffRole::SalesManager, 'Other Twin V189');
        $follow = QuoteRequest::create([
            'name' => 'Follow Name V189', 'company' => "\u{00A0}",
            'email' => 'follow189@example.com', 'country' => 'Malaysia',
            'product_name' => "\u{00A0}", 'quantity' => 10, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        $locked = QuoteRequest::create([
            'name' => 'Locked Name V189', 'company' => "\u{200B}",
            'email' => 'locked189@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 10, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $other->id,
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        ContactMessage::create([
            'name' => 'Contact Name V189', 'company' => "\u{00A0}",
            'country' => "\u{00A0}", 'email' => 'contact189@example.com',
            'subject' => "\u{00A0}", 'products' => 'Mango V189',
            'message' => 'Hello V189', 'status' => 'new',
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $due = collect($page->dueFollowUps)->keyBy('id');
        $this->assertSame('Follow Name V189', $due[$follow->id]['company']);
        $this->assertSame('Product?', $due[$follow->id]['product']);
        $this->assertSame('Locked Name V189', $due[$locked->id]['company']);
        $this->assertSame('Contact Name V189', $page->contacts[0]['company']);
        $this->assertSame('Mango V189', $page->contacts[0]['subject']);
        $this->assertSame('Country?', $page->contacts[0]['country']);

        $category = Category::create(['name' => 'Cat V189', 'slug' => 'cat-v189']);
        $product = Product::create([
            'name' => 'Mango V189', 'slug' => 'mango-v189',
            'category_id' => $category->id, 'is_active' => true,
        ]);
        DB::table('products')->where('id', $product->id)
            ->update(['stock_status' => "out\u{00A0}of\u{00A0}stock"]);
        $blankStock = Product::create([
            'name' => 'Blank Stock V189', 'slug' => 'blank-stock-v189',
            'category_id' => $category->id, 'is_active' => true,
        ]);
        DB::table('products')->where('id', $blankStock->id)
            ->update(['stock_status' => "\u{00A0}"]);
        $shipment = Shipment::create([
            'product' => 'Mango V189', 'product_name' => 'Mango Twin V189',
            'destination' => 'UK', 'country' => 'UK', 'origin' => 'Dhaka',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            'created_by' => $sales->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['product' => "\u{00A0}", 'country' => "\u{200B}"]);

        $tools = new SalesTools;
        $tools->mount();
        $row = collect($tools->products)->firstWhere('id', $product->id);
        $this->assertSame('out_of_stock', $row['stock_status']);
        $this->assertTrue($row['stock_known']);
        $this->assertSame('Out of stock', $row['stock_label']);
        $blank = collect($tools->products)->firstWhere('id', $blankStock->id);
        $this->assertSame('unknown', $blank['stock_status']);
        $this->assertSame('Unknown', $blank['stock_label']);
        $this->assertSame('Mango Twin V189', $tools->shipments[0]['product']);
        $this->assertSame('UK', $tools->shipments[0]['country']);
    }

    public function test_v189_nbsp_query_params(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Param V189');
        $this->actingAs($sales);

        request()->query->replace([
            'status' => "\u{00A0}New\u{200B}",
            'contacts' => "\u{200B}ALL\u{00A0}",
            'followups' => "\u{00A0}all\u{00A0}",
        ]);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame('new', $page->statusFilter);
        $this->assertTrue($page->showAllContacts);
        $this->assertTrue($page->showAllFollowUps);

        request()->query->replace([
            'products' => "\u{00A0}all", 'shipments' => "all\u{200B}",
            'notes' => "\u{200B}all\u{00A0}", 'calendar' => "\u{00A0}ALL",
            'greetings' => "all\u{00A0}",
        ]);
        $tools = new SalesTools;
        $tools->mount();
        $this->assertTrue($tools->showAllProducts);
        $this->assertTrue($tools->showAllShipments);
        $this->assertTrue($tools->showAllNotes);
        $this->assertTrue($tools->showAllCalendar);
        $this->assertTrue($tools->showAllGreetings);
    }

    public function test_v189_due_soon_cap_note_counts(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Due V189');
        for ($i = 0; $i < 25; $i++) {
            GreetingReminder::create([
                'user_id' => $sales->id, 'name' => 'Due Buyer V189 '.$i,
                'remind_on' => now('Asia/Dhaka')->addDays(5)->toDateString(),
                'type' => 'greeting', 'note' => 'Hello',
            ]);
        }
        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        // Due list cap 20, kintu main list e 25-i ache.
        $this->assertSame(25, $page->dueGreetingsTotal);
        $this->assertCount(20, $page->dueGreetings);
        $this->assertSame(25, $page->dueGreetingsInMain);

        $busy = $this->staff(StaffRole::SalesManager, 'Busy Due V189');
        for ($i = 0; $i < 150; $i++) {
            GreetingReminder::create([
                'user_id' => $busy->id, 'name' => 'Busy Buyer V189 '.$i,
                'remind_on' => now('Asia/Dhaka')->addDays(5)->toDateString(),
                'type' => 'greeting', 'note' => 'Hello',
            ]);
        }
        $this->actingAs($busy);
        $busyPage = new SalesTools;
        $busyPage->mount();
        // Main cap 100 — "full list below" bola jabe na.
        $this->assertSame(150, $busyPage->dueGreetingsTotal);
        $this->assertSame(100, $busyPage->dueGreetingsInMain);
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/sales-tools.blade.php'));
        $this->assertStringContainsString(
            '$dueGreetingsTotal ?? 0) <= ($dueGreetingsInMain', $blade);
    }

    public function test_v189_nbsp_currency_and_unit(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Money V189');
        $quote = QuoteRequest::create([
            'name' => 'Money Buyer V189', 'company' => 'Imports V189',
            'email' => 'money189@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'quoted', 'assigned_to' => $sales->id,
        ]);
        DB::table('quote_requests')->where('id', $quote->id)->update([
            'amount' => 500, 'currency' => "\u{00A0}usd\u{00A0}",
            'unit' => "\u{00A0}KG\u{00A0}",
        ]);
        $heal = QuoteRequest::create([
            'name' => 'Heal Buyer V189', 'company' => 'Heal Imports V189',
            'email' => 'heal189@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'quoted', 'assigned_to' => $sales->id,
        ]);
        DB::table('quote_requests')->where('id', $heal->id)->update([
            'amount' => 100, 'currency' => "\u{00A0}",
            'unit' => "\u{00A0}boxes\u{00A0}",
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $rows = collect($page->quotes)->keyBy('id');
        $this->assertSame('USD', $rows[$quote->id]['currency']);
        $this->assertSame('5 kg', $rows[$quote->id]['quantity']);
        $this->assertSame('BDT', $rows[$heal->id]['currency']);
        $this->assertSame('5 boxes', $rows[$heal->id]['quantity']);

        // NBSP-padded submitted currency validation pass korbe.
        $this->post(route('quotes.details', $quote->id), [
            'amount' => '600', 'currency' => "\u{00A0}usd\u{00A0}",
        ])->assertSessionHas('quote_status');
        $this->assertSame('USD', $quote->fresh()->currency);

        // NBSP-only stored currency amount save e BDT heal hobe.
        $this->post(route('quotes.details', $heal->id), [
            'amount' => '700',
        ])->assertSessionHas('quote_status');
        $this->assertSame('BDT', $heal->fresh()->currency);
    }
}
