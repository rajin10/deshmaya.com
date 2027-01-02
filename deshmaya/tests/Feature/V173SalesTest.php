<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V173 Sales: greeting array 500, annual dedupe, search, empty status. */
class V173SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v173_greeting_edit_array_input_not_500(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Array V173');
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Array V173',
            'remind_on' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            'type' => 'follow_up', 'note' => 'Call',
        ]);
        $this->actingAs($sales)->post(
            route('greeting-reminders.update', $reminder->id), [
                'name' => ['x'], 'note' => ['y'], 'type' => ['z'],
            ])->assertSessionHasErrors();
        $this->assertSame('Buyer Array V173', $reminder->fresh()->name);
    }

    public function test_v173_annual_greeting_duplicate_across_years(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Annual V173');
        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Buyer Birthday V173', 'remind_on' => '1990-05-15',
            'type' => 'birthday', 'note' => 'Cake',
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        // Ek-i birthday next occurrence date e abar save hobe na.
        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Buyer Birthday V173', 'remind_on' => '2027-05-15',
            'type' => 'birthday', 'note' => 'Cake',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, GreetingReminder::where('user_id', $sales->id)
            ->count());
    }

    public function test_v173_estonia_search_and_okra_alias(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Search V173');
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Tallinn Co V173',
            'country' => 'Estonia', 'email' => 'ee173@example.com',
            'phone' => '51234567', 'product_name' => 'Ladies finger',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'assigned_to' => $sales->id,
        ]);
        $this->actingAs($sales);
        $this->get('/sales/quotes?q='.urlencode('+37251234567'))
            ->assertOk()->assertSee('Tallinn Co V173');
        $this->get('/sales/quotes?q=okra')->assertOk()
            ->assertSee('Tallinn Co V173');
    }

    public function test_v173_empty_status_shipment_pick_option(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Status V173');
        Shipment::create([
            'product' => 'Mango V173', 'product_name' => 'Mango V173',
            'destination' => 'UK', 'country' => 'UK',
            'status' => '', 'created_by' => $om->id,
        ]);
        $this->actingAs($om)->get('/sales/sales-tools')->assertOk()
            ->assertSee('No status — pick one');
    }
}
