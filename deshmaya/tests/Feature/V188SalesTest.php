<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\GreetingReminder;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V188 Sales: role casing, greeting collapse, separator status, params, names, NBSP. */
class V188SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v188_legacy_role_casing_sales_access_and_owner(): void
    {
        $owner = $this->staff(StaffRole::SalesManager, 'Owner V188');
        DB::table('users')->where('id', $owner->id)
            ->update(['role' => ' Sales Manager ']);
        $owner = $owner->fresh();

        $this->assertSame(StaffRole::SalesManager, $owner->staffRole());
        $this->actingAs($owner);
        $this->assertTrue(SalesQuotes::canAccess());

        QuoteRequest::create([
            'name' => 'Buyer V188', 'company' => 'Imports V188',
            'email' => 'buyer188@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $owner->id,
        ]);
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer V188');
        $this->actingAs($viewer);
        $page = new SalesQuotes;
        $page->mount();
        // Owner jibito Sales-i, quote claimable na.
        $this->assertFalse($page->quotes[0]['can_edit']);
        $this->assertContains($owner->id,
            array_column($page->owners, 'id'));
    }

    public function test_v188_greeting_double_space_annual(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V188');
        $past = now('Asia/Dhaka')->subDays(5);
        foreach (['new  year', "new\tyear"] as $i => $type) {
            $reminder = GreetingReminder::create([
                'user_id' => $sales->id, 'name' => 'Year Buyer V188 '.$i,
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
            $row = $byName['Year Buyer V188 '.$i];
            $this->assertSame('new_year', $row['type_value']);
            $this->assertGreaterThanOrEqual(
                now('Asia/Dhaka')->toDateString(), $row['date_value']);
        }

        // Duplicate guard-o double-space twin dhore.
        $date = now('Asia/Dhaka')->addDays(10)->toDateString();
        $twin = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Twin Buyer V188',
            'remind_on' => $date, 'type' => 'greeting', 'note' => 'Hello',
        ]);
        DB::table('greeting_reminders')->where('id', $twin->id)
            ->update(['type' => 'new  year']);
        $this->post(route('greeting-reminders.store'), [
            'name' => 'Twin Buyer V188', 'remind_on' => $date,
            'type' => 'new_year', 'note' => 'Hello',
        ])->assertSessionHas('sales_error');
    }

    public function test_v188_separator_status_and_stock(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ship V188');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $shipment = Shipment::create([
            'product' => 'Mango V188', 'product_name' => 'Mango V188',
            'destination' => 'UK', 'country' => 'UK', 'origin' => 'Dhaka',
            'status' => 'in_transit', 'eta' => $eta,
            'created_by' => $om->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => 'in transit']);
        $category = Category::create(['name' => 'Cat V188', 'slug' => 'cat-v188']);
        $product = Product::create([
            'name' => 'Mango V188', 'slug' => 'mango-v188',
            'category_id' => $category->id, 'is_active' => true,
        ]);
        DB::table('products')->where('id', $product->id)
            ->update(['stock_status' => 'out of stock']);

        $this->actingAs($om);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame('in_transit', $page->shipments[0]['status_raw']);
        $row = collect($page->products)->firstWhere('id', $product->id);
        $this->assertSame('out_of_stock', $row['stock_status']);
        $this->assertTrue($row['stock_known']);
        $this->assertSame('Out of stock', $row['stock_label']);

        // Pichone (shipped) neya jabe na.
        $this->post(route('shipments.update', $shipment->id), [
            'status' => 'shipped', 'eta' => $eta,
            'expected_updated_at' => $shipment->fresh()->updated_at
                ->toDateTimeString(),
        ])->assertSessionHas('sales_error');
        $this->assertSame('in transit', $shipment->fresh()->status);
    }

    public function test_v188_sales_query_param_casing(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Param V188');
        $this->actingAs($sales);

        request()->query->replace(['status' => ' New ', 'contacts' => 'ALL']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame('new', $page->statusFilter);
        $this->assertTrue($page->showAllContacts);

        request()->query->replace(['products' => 'All', 'greetings' => ' ALL ']);
        $tools = new SalesTools;
        $tools->mount();
        $this->assertTrue($tools->showAllProducts);
        $this->assertTrue($tools->showAllGreetings);
    }

    public function test_v188_blank_names_placeholder(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Name V188');
        QuoteRequest::create([
            'name' => ' ', 'company' => 'Imports V188',
            'email' => 'name188@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $sales->id,
        ]);
        GreetingReminder::create([
            'user_id' => $sales->id, 'name' => ' ',
            'remind_on' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'type' => 'greeting', 'note' => 'Hello',
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame('there', $page->quotes[0]['name']);

        $tools = new SalesTools;
        $tools->mount();
        $this->assertSame('Name?', $tools->greetings[0]['display_name']);
        // Edit prefill raw-i.
        $this->assertSame(' ', $tools->greetings[0]['name']);
        $this->assertSame('Name?', $tools->dueGreetings[0]['name']);
    }

    public function test_v188_nbsp_labels_placeholder(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Nbsp V188');
        QuoteRequest::create([
            'name' => "\u{00A0}", 'company' => "\u{00A0}",
            'email' => 'nbsp188@example.com', 'country' => "\u{200B}",
            'product_name' => "\u{00A0}", 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $sales->id,
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame('Company?', $page->quotes[0]['company']);
        $this->assertSame('Country?', $page->quotes[0]['country']);
        $this->assertSame('Product?', $page->quotes[0]['product']);
        $this->assertSame('there', $page->quotes[0]['name']);
    }
}
