<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V186 Sales: greeting type label, list ceilings, unit label. */
class V186SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v186_greeting_type_label_casing_canonical(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V186');
        $cases = [
            ['Buyer A V186', ' BIRTHDAY ', 'Birthday'],
            ['Buyer B V186', 'NEW_YEAR', 'New year'],
            ['Buyer C V186', 'Festival', 'Festival'],
            ['Buyer D V186', '', 'Greeting'],
            ['Buyer E V186', 'ANNIVERSARY_DAY', 'Anniversary Day'],
        ];
        foreach ($cases as [$name, $stored, $label]) {
            $reminder = GreetingReminder::create([
                'user_id' => $sales->id, 'name' => $name,
                'remind_on' => now('Asia/Dhaka')->addDays(10)
                    ->toDateString(),
                'type' => 'greeting', 'note' => 'Hello',
            ]);
            DB::table('greeting_reminders')->where('id', $reminder->id)
                ->update(['type' => $stored]);
        }

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $byName = collect($page->greetings)->keyBy('name');
        foreach ($cases as [$name, $stored, $label]) {
            $this->assertSame($label, $byName[$name]['type'], $name);
        }
    }

    public function test_v186_tools_show_all_ceiling_guidance(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Cap V186');
        $category = Category::create(['name' => 'Fruit V186']);
        $now = now()->toDateTimeString();
        $products = [];
        for ($i = 1; $i <= 301; $i++) {
            $products[] = [
                'category_id' => $category->id,
                'name' => 'Product V186 '.$i,
                'slug' => 'product-v186-'.$i, 'is_active' => true,
                'sort_order' => $i,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::table('products')->insert($products);
        $productId = DB::table('products')->min('id');
        $notes = $shipments = $tasks = [];
        for ($i = 1; $i <= 201; $i++) {
            $notes[] = [
                'product_id' => $productId, 'note' => 'Note V186 '.$i,
                'created_by' => $sales->id,
                'created_at' => $now, 'updated_at' => $now,
            ];
            $shipments[] = [
                'product' => 'Shipment V186 '.$i, 'status' => 'planned',
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        for ($i = 1; $i <= 301; $i++) {
            $tasks[] = [
                'title' => 'Task V186 '.$i, 'assigned_to' => $sales->id,
                'status' => 'new',
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::table('price_notes')->insert($notes);
        DB::table('shipments')->insert($shipments);
        DB::table('tasks')->insert($tasks);

        // Show-all eo cap — protita list ei dead-end na,
        // ki korte hobe bola thakbe.
        $this->actingAs($sales)->get('/sales/sales-tools'
            .'?products=all&notes=all&shipments=all&calendar=all')
            ->assertOk()
            ->assertSee('Showing 300 of 301 products')
            ->assertSee('Ask admin to hide old products')
            ->assertSee('Showing 200 of 201 price notes')
            ->assertSee('delete old price notes to see the rest')
            ->assertSee('Showing 200 of 201 shipments')
            ->assertSee('old delivered shipments may not show')
            ->assertSee('Showing 300 of 301 open tasks')
            ->assertSee('Finish some tasks to see the rest');
    }

    public function test_v186_quotes_show_all_ceiling_guidance(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Quote V186');
        $now = now()->toDateTimeString();
        $quotes = $contacts = [];
        for ($i = 1; $i <= 101; $i++) {
            $quotes[] = [
                'name' => 'Buyer', 'company' => 'Company V186 '.$i,
                'email' => 'buyer'.$i.'v186@example.com',
                'country' => 'UK', 'product_name' => 'Mango',
                'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
                'phone' => '01712345678', 'assigned_to' => $sales->id,
                'follow_up_at' => now('Asia/Dhaka')->addDay()
                    ->toDateString(),
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        for ($i = 1; $i <= 201; $i++) {
            $contacts[] = [
                'name' => 'Buyer', 'email' => 'msg'.$i.'v186@example.com',
                'subject' => 'Hello V186 '.$i, 'message' => 'Hi',
                'status' => 'new',
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        DB::table('quote_requests')->insert($quotes);
        DB::table('contact_messages')->insert($contacts);

        $this->actingAs($sales)
            ->get('/sales/quotes?followups=all&contacts=all')
            ->assertOk()
            ->assertSee('Showing 100 of 101')
            ->assertSee('Close or move some follow-ups')
            ->assertSee('Showing 200 of 201')
            ->assertSee('Old replied messages may not show');
    }

    public function test_v186_quote_unit_label_casing_canonical(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Unit V186');
        $cases = [
            ['Kg Co V186', 5, ' KG ', '5 kg'],
            ['Ton Co V186', 2, 'Tonnes', '2 tonnes'],
            ['Box Co V186', 3, ' Boxes ', '3 Boxes'],
        ];
        foreach ($cases as $i => [$company, $quantity, $unit, $label]) {
            QuoteRequest::create([
                'name' => 'Buyer', 'company' => $company,
                'email' => 'unit'.$i.'v186@example.com',
                'country' => 'UK', 'product_name' => 'Mango',
                'quantity' => $quantity, 'unit' => $unit,
                'status' => 'new', 'phone' => '01712345678',
                'assigned_to' => $sales->id,
            ]);
        }

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()->assertDontSee('5  KG');
        foreach ($cases as [$company, $quantity, $unit, $label]) {
            $response->assertSee($label);
        }
    }
}
