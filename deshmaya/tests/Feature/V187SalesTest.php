<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V187 Sales: greeting annual/type, blank labels. */
class V187SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v187_future_year_annual_beyond_cap(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Cap Year');
        $today = now('Asia/Dhaka');
        for ($i = 1; $i <= 100; $i++) {
            GreetingReminder::create([
                'user_id' => $sales->id, 'name' => 'Feb Buyer '.$i,
                'remind_on' => $today->copy()->addDays(40)->toDateString(),
                'type' => 'greeting', 'note' => 'Hello',
            ]);
        }
        // Stored 2 bochor pore, kintu next occurrence kal.
        GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Tomorrow Birthday',
            'remind_on' => $today->copy()->addYears(2)->addDay()
                ->toDateString(),
            'type' => 'birthday', 'note' => 'Hello',
        ]);

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $names = array_column($page->greetings, 'name');
        $this->assertContains('Tomorrow Birthday', $names);
        $this->assertSame('Tomorrow Birthday', $names[0]);
    }

    public function test_v187_greeting_new_year_space_annual(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Year V187');
        $past = now('Asia/Dhaka')->subDays(5);
        foreach (['new year', 'new-year'] as $i => $type) {
            $reminder = GreetingReminder::create([
                'user_id' => $sales->id, 'name' => 'Year Buyer V187 '.$i,
                'remind_on' => $past->toDateString(),
                'type' => 'greeting', 'note' => 'Hello',
            ]);
            DB::table('greeting_reminders')->where('id', $reminder->id)
                ->update(['type' => $type]);
        }

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $byName = collect($page->greetings)->keyBy('name');
        foreach ([0, 1] as $i) {
            $row = $byName['Year Buyer V187 '.$i];
            $this->assertSame('New year', $row['type']);
            $this->assertSame('new_year', $row['type_value']);
            // Past date next occurrence e geche (past list e na).
            $this->assertGreaterThanOrEqual(
                now('Asia/Dhaka')->toDateString(), $row['date_value']);
        }
    }

    public function test_v187_greeting_blank_twin_duplicate_blocked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Dup V187');
        $date = now('Asia/Dhaka')->addDays(10)->toDateString();
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Dup Buyer V187',
            'remind_on' => $date, 'type' => 'greeting', 'note' => 'Hello',
        ]);
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['type' => '']);

        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Dup Buyer V187', 'remind_on' => $date,
            'type' => 'greeting', 'note' => 'Hello',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, GreetingReminder::count());
    }

    public function test_v187_whitespace_labels_placeholder(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Blank V187');
        QuoteRequest::create([
            'name' => ' ', 'company' => '  ',
            'email' => 'blank187@example.com', 'country' => ' ',
            'product_name' => ' ', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $sales->id,
        ]);
        ContactMessage::create([
            'name' => ' ', 'company' => ' ', 'country' => ' ',
            'email' => 'blankc187@example.com', 'products' => ' ',
            'subject' => ' ', 'message' => 'Hello V187',
            'status' => 'new',
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame('Company?', $page->quotes[0]['company']);
        $this->assertSame('Country?', $page->quotes[0]['country']);
        $this->assertSame('Product?', $page->quotes[0]['product']);
        $this->assertSame('Company?', $page->contacts[0]['company']);
        $this->assertSame('Country?', $page->contacts[0]['country']);
        $this->assertSame('Message', $page->contacts[0]['subject']);
    }

    public function test_v187_blank_shipment_and_price_note_labels(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Ship V187');
        Shipment::create([
            'product' => ' ', 'product_name' => ' ',
            'destination' => ' ', 'country' => ' ',
            'origin' => 'Dhaka', 'status' => 'in_transit',
            'created_by' => $sales->id,
        ]);
        $category = Category::create(['name' => 'Cat V187', 'slug' => 'cat-v187']);
        $product = Product::create([
            'name' => ' ', 'slug' => 'blank-v187',
            'category_id' => $category->id, 'is_active' => true,
        ]);
        PriceNote::create([
            'product_id' => $product->id, 'note' => 'Price V187',
            'created_by' => $sales->id,
        ]);

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame('Product?', $page->shipments[0]['product']);
        $this->assertSame('Country?', $page->shipments[0]['country']);
        $this->assertSame('Hidden #'.$product->id,
            $page->priceNotes[0]['product']);
    }

    public function test_v187_due_soon_guidance(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/sales-tools.blade.php'));
        $this->assertStringContainsString(
            'due soon — @if (($dueGreetingsTotal ?? 0) <= ($dueGreetingsInMain ?? 0))the full list is below, nearest first.', $blade);
    }
}
