<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\PhoneKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V171 Sales: landline dedupe, product alias, annual greeting. */
class V171SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v171_landline_local_matches_intl(): void
    {
        $this->assertSame(PhoneKey::canonical('+60 3-1234 5678', 'Malaysia'),
            PhoneKey::canonical('03-1234 5678', 'Malaysia'));
        $this->assertSame(PhoneKey::canonical('+966 11 234 5678', 'Saudi Arabia'),
            PhoneKey::canonical('011 234 5678', 'Saudi Arabia'));
        $this->assertSame(PhoneKey::canonical('+34 912 345 678', 'Spain'),
            PhoneKey::canonical('912 345 678', 'Spain'));
        $this->assertSame(PhoneKey::canonical('+39 06 1234 5678', 'Italy'),
            PhoneKey::canonical('06 1234 5678', 'Italy'));
    }

    public function test_v171_product_alias_search(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Alias V171');
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Brinjal Co V171',
            'country' => 'United Kingdom', 'email' => 'b171@example.com',
            'phone' => '+447700900123', 'product_name' => 'Eggplant',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'assigned_to' => $sales->id,
        ]);
        $this->actingAs($sales);
        $this->get('/sales/quotes?q=brinjal')->assertOk()
            ->assertSee('Brinjal Co V171');
        $this->get('/sales/quotes?q=aubergine')->assertOk()
            ->assertSee('Brinjal Co V171');
    }

    public function test_v171_annual_greeting_recurs_and_double_submit(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V171');
        $past = now('Asia/Dhaka')->subDays(10);
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Annual V171',
            'remind_on' => $past->toDateString(), 'type' => 'birthday',
            'note' => 'Cake',
        ]);
        // Next occurrence (next year) list e dekhabe, past na.
        $next = $past->copy()->addYear()->format('d M Y');
        $this->actingAs($sales)->get('/sales/sales-tools')->assertOk()
            ->assertSee('Buyer Annual V171')->assertSee($next);

        // Double-submit hubhu eki value + purono stamp:
        // stale error na, already saved.
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => 'Buyer Annual V171',
            'remind_on' => $past->toDateString(), 'type' => 'birthday',
            'note' => 'Cake',
            'expected_updated_at' => '2000-01-01 00:00:00',
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
    }
}
