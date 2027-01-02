<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\PhoneKey;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V176 Sales: EU domestic phone, alias boundary, stale old input, intl length. */
class V176SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Alpha Trading V176',
            'email' => 'buyer176@example.com',
            'country' => 'Canada', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v176_eu_domestic_whatsapp_button(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales EU V176');
        // [company, country, local phone, wa.me digit]
        $rows = [
            ['Belgium Trading V176', 'Belgium', '0470123456', '32470123456'],
            ['Switzerland Trading V176', 'Switzerland', '0791234567', '41791234567'],
            ['Sweden Trading V176', 'Sweden', '0701234567', '46701234567'],
            ['Finland Trading V176', 'Finland', '0401234567', '358401234567'],
            ['Portugal Trading V176', 'Portugal', '912345678', '351912345678'],
            ['Czech Trading V176', 'Czech Republic', '601234567', '420601234567'],
            ['Czechia Trading V176', 'Czechia', '602345678', '420602345678'],
            ['Denmark Trading V176', 'Denmark', '31234567', '4531234567'],
            ['Norway Trading V176', 'Norway', '41234567', '4741234567'],
            ['Latvia Trading V176', 'Latvia', '21234567', '37121234567'],
            // Country code lekha thakleo button asbe.
            ['Code Trading V176', 'BE', '0485123456', '32485123456'],
        ];
        foreach ($rows as $i => [$company, $country, $phone, $wa]) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $country,
                'phone' => $phone,
                'email' => 'eu176-'.$i.'@example.com']);
        }
        // Vul length local: button na.
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Belgium Short V176', 'country' => 'Belgium',
            'phone' => '047012345',
            'email' => 'eu176-short@example.com']);

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($rows as [$company, $country, $phone, $wa]) {
            $response->assertSee('https://wa.me/'.$wa);
        }
        $response->assertDontSee('https://wa.me/3247012345"');

        // Intl search e domestic stored number o milbe.
        $this->get('/sales/quotes?q=4741234567')->assertOk()
            ->assertSee('Norway Trading V176');
        $this->get('/sales/quotes?q=32470123456')->assertOk()
            ->assertSee('Belgium Trading V176');
        $this->get('/sales/quotes?q=351912345678')->assertOk()
            ->assertSee('Portugal Trading V176');
    }

    public function test_v176_eu_phone_dedupe_key_same(): void
    {
        $pairs = [
            ['0470123456', 'Belgium', '+32 470123456'],
            ['0791234567', 'Switzerland', '+41 791234567'],
            ['0701234567', 'Sweden', '+46 701234567'],
            ['0401234567', 'Finland', '+358 401234567'],
            ['912345678', 'Portugal', '+351 912345678'],
            ['601234567', 'Czechia', '+420 601234567'],
            ['31234567', 'Denmark', '+45 31234567'],
            ['41234567', 'Norway', '+47 41234567'],
            ['21234567', 'Latvia', '+371 21234567'],
        ];
        foreach ($pairs as [$local, $country, $intl]) {
            $this->assertSame(
                PhoneKey::canonical($intl, $country),
                PhoneKey::canonical($local, $country),
                $country);
        }
    }

    public function test_v176_product_alias_word_boundary(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Alias V176');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Bottle Gourd Co V176',
            'product_name' => 'Bottle Gourd',
            'email' => 'alias176-a@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Taro Co V176', 'product_name' => 'Taro',
            'email' => 'alias176-b@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Brinjal Co V176', 'product_name' => 'Brinjal',
            'email' => 'alias176-c@example.com']);

        // Substring alias: laundry/tarot e product quote asbe na.
        $this->actingAs($sales)->get('/sales/quotes?q=laundry')
            ->assertOk()->assertDontSee('Bottle Gourd Co V176');
        $this->get('/sales/quotes?q=tarot')->assertOk()
            ->assertDontSee('Taro Co V176');

        // Asol alias/plural ager motoi milbe.
        $this->get('/sales/quotes?q=lau')->assertOk()
            ->assertSee('Bottle Gourd Co V176');
        $this->get('/sales/quotes?q=taro')->assertOk()
            ->assertSee('Taro Co V176');
        $this->get('/sales/quotes?q=eggplants')->assertOk()
            ->assertSee('Brinjal Co V176');
    }

    public function test_v176_greeting_stale_edit_keeps_old_input(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V176');
        $date = now('Asia/Dhaka')->addDays(5)->toDateString();
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Stale V176',
            'remind_on' => $date, 'type' => 'greeting',
            'note' => 'First note',
        ]);
        $stamp = StaleStamp::make($reminder->fresh(), StaleStamp::GREETING);
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['note' => 'Changed elsewhere',
                'updated_at' => $reminder->updated_at
                    ->toDateTimeString()]);

        // Stale save atke jabe, kintu lekha old input e thakbe.
        $this->actingAs($sales)
            ->post(route('greeting-reminders.update', $reminder->id), [
                '_form' => 'greeting-edit-'.$reminder->id,
                'name' => 'Buyer Stale V176', 'remind_on' => $date,
                'type' => 'greeting', 'note' => 'My typed edit V176',
                'expected_updated_at' => $stamp,
            ])->assertSessionHas('sales_error')
            ->assertSessionHasInput('note', 'My typed edit V176');
        $this->assertSame('Changed elsewhere', $reminder->fresh()->note);
    }

    public function test_v176_intl_wrong_length_no_button(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Length V176');
        $rows = [
            ['Luxembourg Ok V176', 'Luxembourg', '+352 621123456', '352621123456'],
            ['Malaysia Ok V176', 'Malaysia', '+60 123456789', '60123456789'],
        ];
        foreach ($rows as $i => [$company, $country, $phone, $wa]) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $country,
                'phone' => $phone,
                'email' => 'len176-'.$i.'@example.com']);
        }
        // Ek digit kom: onno subscriber, button na.
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Luxembourg Short V176', 'country' => 'Luxembourg',
            'phone' => '+352 62112345',
            'email' => 'len176-lu@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Malaysia Short V176', 'country' => 'Malaysia',
            'phone' => '+60 12345678',
            'email' => 'len176-my@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Finland Short V176', 'country' => 'Finland',
            'phone' => '+358 40123456',
            'email' => 'len176-fi@example.com']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('https://wa.me/352621123456')
            ->assertSee('https://wa.me/60123456789')
            ->assertDontSee('https://wa.me/35262112345"')
            ->assertDontSee('https://wa.me/6012345678"')
            ->assertDontSee('https://wa.me/35840123456"')
            ->assertDontSee('tel:+35262112345"')
            ->assertDontSee('tel:+6012345678"');
    }
}
