<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V172 Sales: stock form 500, annual greeting date, plural search. */
class V172SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v172_sales_tools_loads_with_active_product(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Tools V172');
        // V172: stock form e undefined $greeting chilo —
        // product thaklei page 500 hoto.
        Product::factory()->create([
            'name' => 'V172 Mango', 'is_active' => true,
        ]);
        $this->actingAs($sales)->get('/sales/sales-tools')->assertOk()
            ->assertSee('V172 Mango');
    }

    public function test_v172_annual_greeting_keeps_stored_date_and_past_birthday(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V172');
        $past = now('Asia/Dhaka')->subDays(10);
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Annual V172',
            'remind_on' => $past->toDateString(), 'type' => 'birthday',
            'note' => 'Cake',
        ]);

        // Edit form e next occurrence prefill thake; note-only
        // save e stored date sorbe na, note bodlabe.
        $next = $past->copy()->addYear()->toDateString();
        $this->actingAs($sales)
            ->post(route('greeting-reminders.update', $reminder->id), [
                'name' => 'Buyer Annual V172',
                'remind_on' => $next, 'type' => 'birthday',
                'note' => 'Cake and flowers',
                'expected_updated_at' => $reminder->updated_at
                    ->toDateTimeString(),
            ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $reminder->refresh();
        $this->assertSame($past->toDateString(),
            $reminder->remind_on->toDateString());
        $this->assertSame('Cake and flowers', $reminder->note);

        // Asol jonmo tarikh (past, 2000 er age) store cholbe.
        $this->post(route('greeting-reminders.store'), [
            'name' => 'Buyer Born V172', 'remind_on' => '1990-05-15',
            'type' => 'birthday', 'note' => '',
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $this->assertDatabaseHas('greeting_reminders', [
            'user_id' => $sales->id, 'name' => 'Buyer Born V172',
            'remind_on' => '1990-05-15 00:00:00', 'type' => 'birthday',
        ]);
    }

    public function test_v172_plural_product_search(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Plural V172');
        foreach ([
            ['Eggplant Co V172', 'Eggplant'],
            ['Mango Co V172', 'Mango'],
            ['Chili Co V172', 'Green Chili'],
        ] as [$company, $product]) {
            QuoteRequest::create([
                'name' => 'Buyer', 'company' => $company,
                'country' => 'United Kingdom',
                'email' => 'b172@example.com',
                'phone' => '+447700900123', 'product_name' => $product,
                'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
                'assigned_to' => $sales->id,
            ]);
        }
        $this->actingAs($sales);
        $this->get('/sales/quotes?q=eggplants')->assertOk()
            ->assertSee('Eggplant Co V172');
        $this->get('/sales/quotes?q=mangoes')->assertOk()
            ->assertSee('Mango Co V172');
        $this->get('/sales/quotes?q=chillies')->assertOk()
            ->assertSee('Chili Co V172');
    }
}
