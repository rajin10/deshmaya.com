<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V182 Sales: aam/begun/morich alias, RS/KH length, greeting type. */
class V182SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(User $sales, string $company, string $product,
        array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => $company,
            'email' => 'v182-'.md5($company).'@example.com',
            'country' => 'Malaysia', 'product_name' => $product,
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678', 'assigned_to' => $sales->id,
        ], $extra));
    }

    public function test_v182_bangla_product_alias_symmetric(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Alias V182');
        $this->quote($sales, 'Aubergine Co V182', 'Aubergine');
        $this->quote($sales, 'Aam Co V182', 'Aam');
        $this->quote($sales, 'Chilli Co V182', 'Green Chilli');
        $this->quote($sales, 'Lady Co V182', 'Lady’s Finger');
        $this->quote($sales, 'Dherosh Co V182', 'Dherosh');
        $this->quote($sales, 'Lauki Co V182', 'Lauki');

        // Bangla naam diye English stored, ulta-o.
        $cases = [
            'begun' => 'Aubergine Co V182',
            'eggplant' => 'Aubergine Co V182',
            'mango' => 'Aam Co V182',
            'morich' => 'Chilli Co V182',
            'okra' => 'Lady Co V182',
            'bhindi' => 'Dherosh Co V182',
            'lau' => 'Lauki Co V182',
        ];
        foreach ($cases as $q => $company) {
            $this->actingAs($sales)->get('/sales/quotes?q='.$q)
                ->assertOk()->assertSee($company);
        }
        // Cross-check: aam search e chilli company asbe na.
        $this->get('/sales/quotes?q=aam')->assertOk()
            ->assertDontSee('Chilli Co V182');
    }

    public function test_v182_serbia_cambodia_intl_length(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Len V182');
        $ok = [
            ['Serbia Ok11 V182', 'Serbia', '+381 64 123456', '38164123456'],
            ['Serbia Ok12 V182', 'Serbia', '+381 64 1234567', '381641234567'],
            ['Cambodia Ok11 V182', 'Cambodia', '+855 12 345678', '85512345678'],
            ['Cambodia Ok12 V182', 'Cambodia', '+855 12 3456789', '855123456789'],
        ];
        foreach ($ok as [$company, $country, $phone, $wa]) {
            $this->quote($sales, $company, 'Mango',
                ['country' => $country, 'phone' => $phone]);
        }
        foreach ([
            ['Serbia Short V182', 'Serbia', '+381 64 12345'],
            ['Serbia Long V182', 'Serbia', '+381 64 12345678'],
            ['Cambodia Short V182', 'Cambodia', '+855 12 34567'],
            ['Cambodia Long V182', 'Cambodia', '+855 12 34567890'],
        ] as [$company, $country, $phone]) {
            $this->quote($sales, $company, 'Mango',
                ['country' => $country, 'phone' => $phone]);
        }

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($ok as [$company, $country, $phone, $wa]) {
            $response->assertSee('https://wa.me/'.$wa);
        }
        $response->assertDontSee('https://wa.me/3816412345"')
            ->assertDontSee('https://wa.me/3816412345678"')
            ->assertDontSee('https://wa.me/8551234567"')
            ->assertDontSee('https://wa.me/8551234567890"');
    }

    public function test_v182_greeting_legacy_type_case_preselect(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V182');
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Case Type V182',
            'type' => 'birthday',
            'remind_on' => now('Asia/Dhaka')->addDays(3)->toDateString(),
        ]);
        $reminder->forceFill(['type' => ' Birthday '])->save();
        $legacy = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Legacy Type V182',
            'type' => 'other',
            'remind_on' => now('Asia/Dhaka')->addDays(4)->toDateString(),
        ]);
        $legacy->forceFill(['type' => 'anniversary'])->save();

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $values = array_column($page->greetings, 'type_value', 'name');
        $this->assertSame('birthday', $values['Case Type V182']);
        $this->assertSame('', $values['Legacy Type V182']);
    }
}
