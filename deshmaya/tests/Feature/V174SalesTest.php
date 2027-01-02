<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V174 Sales: UK/US country search, product synonym, greeting stamp. */
class V174SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Alpha Trading V174',
            'email' => 'buyer174@example.com',
            'country' => 'Canada', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v174_short_country_alias_search_exact(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Country V174');
        $rows = [
            'Alpha Trading V174' => 'UK',
            'Beta Trading V174' => 'United Kingdom',
            'Gamma Trading V174' => 'Ukraine',
            'Delta Trading V174' => 'Australia',
            'Theta Trading V174' => 'United States',
            'Zeta Trading V174' => 'Bangladesh',
            'Eta Trading V174' => 'BD',
        ];
        foreach ($rows as $company => $country) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $country,
                'email' => strtolower(strtok($company, ' '))
                    .'174@example.com']);
        }

        $this->actingAs($sales);
        // UK: UK + United Kingdom, Ukraine na.
        $this->get('/sales/quotes?q=UK')->assertOk()
            ->assertSee('Alpha Trading V174')
            ->assertSee('Beta Trading V174')
            ->assertDontSee('Gamma Trading V174')
            ->assertDontSee('Delta Trading V174');
        // US: United States, Australia na.
        $this->get('/sales/quotes?q=US')->assertOk()
            ->assertSee('Theta Trading V174')
            ->assertDontSee('Delta Trading V174')
            ->assertDontSee('Gamma Trading V174');
        // BD: BD + Bangladesh.
        $this->get('/sales/quotes?q=BD')->assertOk()
            ->assertSee('Zeta Trading V174')
            ->assertSee('Eta Trading V174')
            ->assertDontSee('Alpha Trading V174');
        // Lomba search ager motoi substring.
        $this->get('/sales/quotes?q=Ukraine')->assertOk()
            ->assertSee('Gamma Trading V174')
            ->assertDontSee('Alpha Trading V174')
            ->assertDontSee('Beta Trading V174');
        $this->get('/sales/quotes?q=United')->assertOk()
            ->assertSee('Beta Trading V174')
            ->assertSee('Theta Trading V174')
            ->assertDontSee('Gamma Trading V174');
    }

    public function test_v174_product_synonym_search_both_ways(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Product V174');
        $rows = [
            'Alpha Trading V174' => 'Bhindi',
            'Beta Trading V174' => 'Karela',
            'Gamma Trading V174' => 'Borboti',
            'Delta Trading V174' => 'Kochu',
            'Epsilon Trading V174' => 'Okra',
            'Zeta Trading V174' => 'Bottle Gourd',
        ];
        foreach ($rows as $company => $product) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'product_name' => $product,
                'email' => strtolower(strtok($company, ' '))
                    .'174@example.com']);
        }

        $this->actingAs($sales);
        foreach ([
            'okra' => 'Alpha Trading V174',
            'bhindi' => 'Epsilon Trading V174',
            "lady's finger" => 'Alpha Trading V174',
            'bitter gourd' => 'Beta Trading V174',
            'bitter melon' => 'Beta Trading V174',
            'long bean' => 'Gamma Trading V174',
            'snake bean' => 'Gamma Trading V174',
            'taro' => 'Delta Trading V174',
            'eddo' => 'Delta Trading V174',
            'calabash' => 'Zeta Trading V174',
            'lauki' => 'Zeta Trading V174',
        ] as $term => $company) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()->assertSee($company);
        }
        $this->get('/sales/quotes?q=okra')->assertOk()
            ->assertDontSee('Beta Trading V174');
    }

    public function test_v174_greeting_stale_stamp_same_second(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V174');
        $date = now('Asia/Dhaka')->addDays(5)->toDateString();
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Stamp V174',
            'remind_on' => $date, 'type' => 'greeting',
            'note' => 'First note',
        ]);
        $stamp = StaleStamp::make($reminder->fresh(), StaleStamp::GREETING);

        // Edit form e field-hash stamp-i jay.
        $this->actingAs($sales)->get('/sales/sales-tools')
            ->assertOk()->assertSee($stamp);

        // Ek-i updated_at rekhe onno jayga theke note bodle gelo.
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['note' => 'Changed elsewhere',
                'updated_at' => $reminder->updated_at
                    ->toDateTimeString()]);

        // Purono form er save stale — note muche jabe na.
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => 'Buyer Stamp V174', 'remind_on' => $date,
            'type' => 'greeting', 'note' => 'My edit',
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('sales_error');
        $this->assertSame('Changed elsewhere', $reminder->fresh()->note);

        // Fresh stamp diye edit cholbe.
        $fresh = StaleStamp::make($reminder->fresh(), StaleStamp::GREETING);
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => 'Buyer Stamp V174', 'remind_on' => $date,
            'type' => 'greeting', 'note' => 'Fresh edit',
            'expected_updated_at' => $fresh,
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $this->assertSame('Fresh edit', $reminder->fresh()->note);
    }

    public function test_v174_annual_greeting_stamp_uses_stored_date(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Annual V174');
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Birthday V174',
            'remind_on' => '1990-05-15', 'type' => 'birthday',
            'note' => 'Cake',
        ]);
        // List e next occurrence dekhay, kintu stamp stored
        // date diyei — form stale dekhabe na.
        $stamp = StaleStamp::make($reminder->fresh(), StaleStamp::GREETING);
        $this->actingAs($sales)->get('/sales/sales-tools')
            ->assertOk()->assertSee($stamp);

        $next = now('Asia/Dhaka')->setDate(
            now('Asia/Dhaka')->year, 5, 15);
        if ($next->toDateString() < now('Asia/Dhaka')->toDateString()) {
            $next->addYear();
        }
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => 'Buyer Birthday V174',
            'remind_on' => $next->toDateString(), 'type' => 'birthday',
            'note' => 'Cake and flowers',
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $reminder->refresh();
        $this->assertSame('1990-05-15',
            $reminder->remind_on->toDateString());
        $this->assertSame('Cake and flowers', $reminder->note);
    }
}
