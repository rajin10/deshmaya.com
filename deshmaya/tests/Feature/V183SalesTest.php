<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V183 Sales: price reply amount, green chilli alias, DE/NZ length. */
class V183SalesTest extends TestCase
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
            'email' => 'v183-'.md5($company).'@example.com',
            'country' => 'Malaysia', 'product_name' => $product,
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678', 'assigned_to' => $sales->id,
        ], $extra));
    }

    public function test_v183_price_reply_prefills_saved_amount(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Price V183');
        $this->quote($sales, 'Amount Co V183', 'Mango',
            ['amount' => 1250.50, 'currency' => 'USD']);
        $this->quote($sales, 'No Amount Co V183', 'Mango');

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()
            ->assertSee('data-amount="1250.5"', false)
            ->assertSee('data-currency="USD"', false)
            ->assertSee('Price reply (saved amount)')
            ->assertSee('Price reply (add your price)')
            ->assertSee('dataset.amount', false);

        // Saved amount sudhu ekta quote ei prefill hobe.
        $this->assertSame(1,
            substr_count($response->getContent(), 'data-amount='));
    }

    public function test_v183_green_chilli_search_finds_plain_chilli(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Chilli V183');
        $this->quote($sales, 'Plain Chilli Co V183', 'Chilli');
        $this->quote($sales, 'Plain Chili Co V183', 'Chili');
        $this->quote($sales, 'Morich Co V183', 'Morich');
        $this->quote($sales, 'Mango Co V183', 'Mango');

        $this->actingAs($sales)
            ->get('/sales/quotes?q='.urlencode('green chilli'))
            ->assertOk()->assertSee('Plain Chilli Co V183')
            ->assertDontSee('Mango Co V183');
        $this->get('/sales/quotes?q='.urlencode('green chili'))
            ->assertOk()->assertSee('Plain Chili Co V183')
            ->assertDontSee('Mango Co V183');
        $this->get('/sales/quotes?q=chillies')
            ->assertOk()->assertSee('Morich Co V183')
            ->assertDontSee('Mango Co V183');
    }

    public function test_v183_germany_newzealand_intl_length(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Len V183');
        $ok = [
            ['Germany Ok12 V183', 'Germany', '+49 171 2345678', '491712345678'],
            ['Germany Ok13 V183', 'Germany', '+49 171 23456789', '4917123456789'],
            ['NZ Ok11 V183', 'New Zealand', '+64 21 123 4567', '64211234567'],
            ['NZ Ok12 V183', 'New Zealand', '+64 21 1234 5678', '642112345678'],
        ];
        foreach ($ok as [$company, $country, $phone, $wa]) {
            $this->quote($sales, $company, 'Mango',
                ['country' => $country, 'phone' => $phone]);
        }
        foreach ([
            ['Germany Long V183', 'Germany', '+49 171 234567890'],
            ['NZ Long V183', 'New Zealand', '+64 21 12345 6789'],
        ] as [$company, $country, $phone]) {
            $this->quote($sales, $company, 'Mango',
                ['country' => $country, 'phone' => $phone]);
        }

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($ok as [$company, $country, $phone, $wa]) {
            $response->assertSee('https://wa.me/'.$wa);
        }
        $response->assertDontSee('https://wa.me/49171234567890"')
            ->assertDontSee('https://wa.me/6421123456789"');
    }
}
