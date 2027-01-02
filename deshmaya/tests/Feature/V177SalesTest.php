<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\PhoneKey;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** V177 Sales: EU phone, ISO country code, product alias, Feb 29. */
class V177SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Alpha Trading V177',
            'email' => 'buyer177@example.com',
            'country' => 'Canada', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v177_eu_domestic_whatsapp_button_and_dedupe(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales EU V177');
        // [company, country, local phone, wa.me digit]
        $rows = [
            ['Austria Trading V177', 'Austria', '06641234567', '436641234567'],
            ['Bulgaria Trading V177', 'Bulgaria', '0871234567', '359871234567'],
            ['Croatia Trading V177', 'Croatia', '0912345678', '385912345678'],
            ['Romania Trading V177', 'Romania', '0721234567', '40721234567'],
            ['Slovakia Trading V177', 'Slovakia', '0901234567', '421901234567'],
            ['Slovenia Trading V177', 'Slovenia', '031123456', '38631123456'],
        ];
        foreach ($rows as $i => [$company, $country, $phone, $wa]) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $country,
                'phone' => $phone,
                'email' => 'eu177-'.$i.'@example.com']);
            // Local ar intl lekha ek-i dedupe key.
            $this->assertSame(
                PhoneKey::canonical('+'.$wa, $country),
                PhoneKey::canonical($phone, $country),
                $country);
        }

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($rows as [$company, $country, $phone, $wa]) {
            $response->assertSee('https://wa.me/'.$wa);
        }

        // Intl search e domestic stored number o milbe
        // (Slovenia national 8 digit shoho).
        $this->get('/sales/quotes?q=38631123456')->assertOk()
            ->assertSee('Slovenia Trading V177');
        $this->get('/sales/quotes?q=359871234567')->assertOk()
            ->assertSee('Bulgaria Trading V177');
    }

    public function test_v177_iso_country_code_button_and_dedupe(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Code V177');
        // [company, code country, local phone, wa.me digit, name]
        $rows = [
            ['France Code V177', 'FR', '0612345678', '33612345678', 'France'],
            ['Malaysia Code V177', 'MY', '0123456789', '60123456789', 'Malaysia'],
            ['Saudi Code V177', 'SA', '0501234567', '966501234567', 'Saudi Arabia'],
        ];
        foreach ($rows as $i => [$company, $code, $phone, $wa, $name]) {
            $this->quote(['assigned_to' => $sales->id,
                'company' => $company, 'country' => $code,
                'phone' => $phone,
                'email' => 'code177-'.$i.'@example.com']);
            // Code lekha ar name lekha ek-i dedupe key.
            $this->assertSame(
                PhoneKey::canonical('+'.$wa, $name),
                PhoneKey::canonical($phone, $code),
                $code);
        }

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($rows as [$company, $code, $phone, $wa, $name]) {
            $response->assertSee('https://wa.me/'.$wa);
        }

        // Code search e name lekha country quote o milbe,
        // name search e code lekha tao.
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'France Name V177', 'country' => 'France',
            'phone' => '0698765432',
            'email' => 'code177-fr-name@example.com']);
        $this->get('/sales/quotes?q=FR')->assertOk()
            ->assertSee('France Name V177')
            ->assertSee('France Code V177');
        $this->get('/sales/quotes?q=France')->assertOk()
            ->assertSee('France Code V177');
    }

    public function test_v177_czechia_search(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Czech V177');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Czech Republic Co V177',
            'country' => 'Czech Republic',
            'email' => 'cz177-a@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Czechia Co V177', 'country' => 'Czechia',
            'email' => 'cz177-b@example.com']);

        $this->actingAs($sales)->get('/sales/quotes?q=Czechia')
            ->assertOk()->assertSee('Czech Republic Co V177')
            ->assertSee('Czechia Co V177');
        $this->get('/sales/quotes?q=CZ')->assertOk()
            ->assertSee('Czech Republic Co V177')
            ->assertSee('Czechia Co V177');
    }

    public function test_v177_lady_finger_apostrophe_and_hyphen_alias(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Alias V177');
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Straight Finger Co V177',
            'product_name' => "Lady's Finger",
            'email' => 'alias177-a@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Curly Finger Co V177',
            'product_name' => 'Lady’s Finger',
            'email' => 'alias177-b@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Plain Finger Co V177',
            'product_name' => 'Lady Finger',
            'email' => 'alias177-c@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'company' => 'Potol Co V177', 'product_name' => 'Potol',
            'email' => 'alias177-d@example.com']);

        // Curly search e straight/plain, straight search e
        // curly/plain — sob lekha-i milbe.
        foreach (['lady’s finger', "lady's finger", 'lady finger',
            'ladies finger'] as $term) {
            $this->actingAs($sales)
                ->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()
                ->assertSee('Straight Finger Co V177')
                ->assertSee('Curly Finger Co V177')
                ->assertSee('Plain Finger Co V177');
        }

        // Hyphen/underscore lekha alias o milbe.
        $this->get('/sales/quotes?q=pointed-gourd')->assertOk()
            ->assertSee('Potol Co V177');
        $this->get('/sales/quotes?q=pointed_gourd')->assertOk()
            ->assertSee('Potol Co V177');
    }

    public function test_v177_future_feb29_birthday_preserved(): void
    {
        $this->travelTo(Carbon::parse('2027-01-01 10:00', 'Asia/Dhaka'));
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Leap V177');

        // Store: future 29 Feb 28 Feb hoye jabe na.
        $this->actingAs($sales)
            ->post(route('greeting-reminders.store'), [
                'name' => 'Buyer Leap V177',
                'remind_on' => '2028-02-29',
                'type' => 'birthday', 'note' => 'Cake',
            ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $reminder = GreetingReminder::where('user_id', $sales->id)
            ->where('name', 'Buyer Leap V177')->firstOrFail();
        $this->assertSame('2028-02-29',
            $reminder->remind_on->toDateString());

        // Update eo ek-i: onno date theke 29 Feb dile thakbe.
        $other = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Edit Leap V177',
            'remind_on' => '2027-05-15', 'type' => 'birthday',
            'note' => 'Old',
        ]);
        $stamp = StaleStamp::make($other->fresh(), StaleStamp::GREETING);
        $this->post(route('greeting-reminders.update', $other->id), [
            'name' => 'Buyer Edit Leap V177',
            'remind_on' => '2028-02-29',
            'type' => 'birthday', 'note' => 'Old',
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $this->assertSame('2028-02-29',
            $other->fresh()->remind_on->toDateString());
    }
}
