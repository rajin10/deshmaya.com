<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\PhoneKey;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V175 Sales: EU domestic WhatsApp, annual future-year. */
class V175SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Alpha Trading V175',
            'email' => 'buyer175@example.com',
            'country' => 'Canada', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v175_eu_domestic_whatsapp_button(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales EU V175');
        // [company, country, local phone, wa.me digit]
        $rows = [
            ['Poland Trading V175', 'Poland', '512345678', '48512345678'],
            ['Estonia Trading V175', 'Estonia', '51234567', '37251234567'],
            ['Estonia Seven V175', 'Estonia', '5123456', '3725123456'],
            ['Ireland Trading V175', 'Ireland', '0871234567', '353871234567'],
            ['Greece Trading V175', 'Greece', '6912345678', '306912345678'],
            ['Hungary Trading V175', 'Hungary', '06201234567', '36201234567'],
            ['Lithuania Trading V175', 'Lithuania', '861234567', '37061234567'],
            ['Malta Trading V175', 'Malta', '99123456', '35699123456'],
            ['Cyprus Trading V175', 'Cyprus', '99123456', '35799123456'],
            ['Luxembourg Trading V175', 'Luxembourg', '621123456', '352621123456'],
            // Country code lekha thakleo button asbe.
            ['Code Trading V175', 'PL', '601234567', '48601234567'],
            // Intl lekha te trunk shoho (HU 06 / LT 8).
            ['Hungary Intl V175', 'Hungary', '+36 06 301234567', '36301234567'],
            ['Lithuania Intl V175', 'Lithuania', '+370 8 61234567', '37061234567'],
        ];
        foreach ($rows as $i => [$company, $country, $phone, $wa]) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $country,
                'phone' => $phone,
                'email' => 'eu175-'.$i.'@example.com']);
        }
        // No-trunk desh e code er por 0 / vul length: button na.
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Malta Zero V175', 'country' => 'Malta',
            'phone' => '+356 099123456',
            'email' => 'eu175-zero@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Hungary Short V175', 'country' => 'Hungary',
            'phone' => '+36 20987654',
            'email' => 'eu175-short@example.com']);

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($rows as [$company, $country, $phone, $wa]) {
            $response->assertSee('https://wa.me/'.$wa);
        }
        $response->assertDontSee('https://wa.me/356099123456')
            ->assertDontSee('https://wa.me/3620987654');

        // Intl search e domestic stored number o milbe.
        $this->get('/sales/quotes?q=36201234567')->assertOk()
            ->assertSee('Hungary Trading V175');
        $this->get('/sales/quotes?q=37061234567')->assertOk()
            ->assertSee('Lithuania Trading V175');
        $this->get('/sales/quotes?q=35699123456')->assertOk()
            ->assertSee('Malta Trading V175');
    }

    public function test_v175_eu_phone_dedupe_key_same(): void
    {
        $pairs = [
            ['512345678', 'Poland', '+48 512345678'],
            ['51234567', 'Estonia', '+372 51234567'],
            ['0871234567', 'Ireland', '+353 871234567'],
            ['6912345678', 'Greece', '+30 6912345678'],
            ['06201234567', 'Hungary', '+36 06 201234567'],
            ['861234567', 'Lithuania', '+370 8 61234567'],
            ['99123456', 'Malta', '+356 99123456'],
            ['99123456', 'Cyprus', '+357 99123456'],
            ['621123456', 'Luxembourg', '+352 621123456'],
        ];
        foreach ($pairs as [$local, $country, $intl]) {
            $this->assertSame(
                PhoneKey::canonical($intl, $country),
                PhoneKey::canonical($local, $country),
                $country);
        }
    }

    public function test_v175_annual_future_year_normalized(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Annual V175');
        $next = now('Asia/Dhaka')->addDays(10);
        if ($next->month === 2 && $next->day === 29) {
            $next->addDay();
        }
        $future = $next->copy()->addYear();

        // Store: future year dile next occurrence ei save.
        $this->actingAs($sales)
            ->post(route('greeting-reminders.store'), [
                'name' => 'Buyer Future V175',
                'remind_on' => $future->toDateString(),
                'type' => 'birthday', 'note' => 'Cake',
            ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $reminder = GreetingReminder::where('user_id', $sales->id)
            ->where('name', 'Buyer Future V175')->firstOrFail();
        $this->assertSame($next->toDateString(),
            $reminder->remind_on->toDateString());

        // Legacy future-year row: list/Due soon e next
        // occurrence-i dekhabe, future bochor na.
        $legacyNext = now('Asia/Dhaka')->addDays(5);
        if ($legacyNext->month === 2 && $legacyNext->day === 29) {
            $legacyNext->addDay();
        }
        $legacy = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Legacy V175',
            'remind_on' => $legacyNext->copy()->addYear()->toDateString(),
            'type' => 'birthday', 'note' => 'Old',
        ]);
        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('Buyer Legacy V175 ('
                .$legacyNext->format('d M Y').')')
            ->assertDontSee($legacyNext->copy()->addYear()
                ->format('d M Y'));

        // Edit form er prefill (next occurrence) + note save
        // stale hobe na, stored date o sorbe na.
        $stamp = StaleStamp::make($legacy->fresh(), StaleStamp::GREETING);
        $this->post(route('greeting-reminders.update', $legacy->id), [
            'name' => 'Buyer Legacy V175',
            'remind_on' => $legacyNext->toDateString(),
            'type' => 'birthday', 'note' => 'New note',
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $legacy->refresh();
        $this->assertSame('New note', $legacy->note);
        $this->assertSame(
            $legacyNext->copy()->addYear()->toDateString(),
            $legacy->remind_on->toDateString());
    }

    public function test_v175_annual_update_future_year_keeps_birth_year(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Birth V175');
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Birth V175',
            'remind_on' => '1990-05-15', 'type' => 'birthday',
            'note' => 'Cake',
        ]);
        // Same month-day, future year: jonmo bochor thakbe.
        $this->actingAs($sales)
            ->post(route('greeting-reminders.update', $reminder->id), [
                'name' => 'Buyer Birth V175',
                'remind_on' => now('Asia/Dhaka')->addYears(2)
                    ->setDate(now('Asia/Dhaka')->year + 2, 5, 15)
                    ->toDateString(),
                'type' => 'birthday', 'note' => 'Cake and flowers',
            ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $reminder->refresh();
        $this->assertSame('1990-05-15',
            $reminder->remind_on->toDateString());
        $this->assertSame('Cake and flowers', $reminder->note);

        // Month-day bodle future year dile next occurrence.
        $next = now('Asia/Dhaka')->addDays(7);
        if ($next->month === 2 && $next->day === 29) {
            $next->addDay();
        }
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => 'Buyer Birth V175',
            'remind_on' => $next->copy()->addYear()->toDateString(),
            'type' => 'birthday', 'note' => 'Moved',
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $this->assertSame($next->toDateString(),
            $reminder->fresh()->remind_on->toDateString());
    }
}
