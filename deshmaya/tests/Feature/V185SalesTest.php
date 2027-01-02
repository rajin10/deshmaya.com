<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\GreetingReminder;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V185 Sales: greeting ceiling, stock label case, ISO alias. */
class V185SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v185_greeting_show_all_ceiling_guidance(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V185');
        for ($i = 1; $i <= 301; $i++) {
            GreetingReminder::create([
                'user_id' => $sales->id, 'name' => 'Buyer V185 '.$i,
                'remind_on' => now('Asia/Dhaka')->addDays(10)
                    ->toDateString(),
                'type' => 'greeting', 'note' => 'Hello',
            ]);
        }

        $this->actingAs($sales)->get('/sales/sales-tools')
            ->assertOk()
            ->assertSee('Showing 100 of 301 reminders')
            ->assertSee('Show more');
        // Show-all eo 300 cap — dead-end na, guidance thakbe.
        $this->get('/sales/sales-tools?greetings=all')
            ->assertOk()
            ->assertSee('Showing 300 of 301 reminders')
            ->assertSee('delete old reminders to see the rest');
    }

    public function test_v185_stock_label_casing_canonical(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Stock V185');
        $category = Category::create(['name' => 'Fruit V185']);
        $cases = [
            ['Mango V185', 'OUT_OF_STOCK', 'Out of stock'],
            ['Banana V185', ' available ', 'Available'],
            ['Papaya V185', 'IN_TRANSIT', 'In Transit'],
        ];
        foreach ($cases as $i => [$name, $stored, $label]) {
            $product = Product::create([
                'category_id' => $category->id, 'name' => $name,
                'slug' => 'product-v185-'.$i, 'is_active' => true,
                'sort_order' => $i + 1,
            ]);
            DB::table('products')->where('id', $product->id)
                ->update(['stock_status' => $stored]);
        }

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $byName = collect($page->products)->keyBy('name');
        foreach ($cases as [$name, $stored, $label]) {
            $this->assertSame($label, $byName[$name]['stock_label'],
                $name);
        }
    }

    public function test_v185_iso_country_aliases_id_mm_nz_rs_kh(): void
    {
        foreach (['ID' => 'indonesia', 'MM' => 'myanmar',
            'NZ' => 'new zealand', 'RS' => 'serbia',
            'KH' => 'cambodia'] as $code => $name) {
            $this->assertSame($name, TextGuard::countryKey($code),
                $code);
            $this->assertContains(strtolower($code),
                TextGuard::countryAliases($name));
        }

        // Stored 'ID' quote 'indonesia' search eo mile.
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Iso V185');
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Jakarta Co V185',
            'email' => 'jakarta185@example.com', 'country' => 'ID',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new', 'phone' => '01712345678',
            'assigned_to' => $sales->id,
        ]);
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Gamma Trading V185',
            'email' => 'gamma185@example.com',
            'country' => 'Trinidad and Tobago',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new', 'phone' => '01712345678',
            'assigned_to' => $sales->id,
        ]);

        $this->actingAs($sales)->get('/sales/quotes?q=indonesia')
            ->assertOk()->assertSee('Jakarta Co V185')
            ->assertDontSee('Gamma Trading V185');
        // 'id' exact alias — substring match e Trinidad asbe na.
        $this->get('/sales/quotes?q=id')
            ->assertOk()->assertSee('Jakarta Co V185')
            ->assertDontSee('Gamma Trading V185');
    }
}
