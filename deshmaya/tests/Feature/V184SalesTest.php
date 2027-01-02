<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V184 Sales: ID/MM length, alu/peyaj/rosun/ada alias, currency case. */
class V184SalesTest extends TestCase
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
            'email' => 'v184-'.md5($company).'@example.com',
            'country' => 'Malaysia', 'product_name' => $product,
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678', 'assigned_to' => $sales->id,
        ], $extra));
    }

    public function test_v184_indonesia_myanmar_intl_length(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Len V184');
        $ok = [
            ['Indonesia Ok13 V184', 'Indonesia', '+62 812 3456 7890', '6281234567890'],
            ['Indonesia Ok14 V184', 'Indonesia', '+62 812 3456 78901', '62812345678901'],
            ['Myanmar Ok11 V184', 'Myanmar', '+95 9 1234 5678', '95912345678'],
            ['Myanmar Ok12 V184', 'Myanmar', '+95 9 123 456 789', '959123456789'],
        ];
        foreach ($ok as [$company, $country, $phone, $wa]) {
            $this->quote($sales, $company, 'Mango',
                ['country' => $country, 'phone' => $phone]);
        }
        foreach ([
            ['Indonesia Long V184', 'Indonesia', '+62 812 3456 789012'],
            ['Myanmar Long V184', 'Myanmar', '+95 9 12345 67890'],
        ] as [$company, $country, $phone]) {
            $this->quote($sales, $company, 'Mango',
                ['country' => $country, 'phone' => $phone]);
        }

        $response = $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk();
        foreach ($ok as [$company, $country, $phone, $wa]) {
            $response->assertSee('https://wa.me/'.$wa);
        }
        $response->assertDontSee('https://wa.me/628123456789012"')
            ->assertDontSee('https://wa.me/9591234567890"');
    }

    public function test_v184_bangla_product_alias_symmetric(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Alias V184');
        $this->quote($sales, 'Potato Co V184', 'Potato');
        $this->quote($sales, 'Alu Co V184', 'Alu');
        $this->quote($sales, 'Onion Co V184', 'Onion');
        $this->quote($sales, 'Garlic Co V184', 'Garlic');
        $this->quote($sales, 'Ginger Co V184', 'Ginger');
        $this->quote($sales, 'Ada Co V184', 'Ada');
        $this->quote($sales, 'Mango Co V184', 'Mango');

        // Bangla naam diye English stored, ulta-o.
        $cases = [
            'alu' => 'Potato Co V184',
            'potato' => 'Alu Co V184',
            'peyaj' => 'Onion Co V184',
            'rosun' => 'Garlic Co V184',
            'ada' => 'Ginger Co V184',
            'ginger' => 'Ada Co V184',
        ];
        foreach ($cases as $q => $company) {
            $this->actingAs($sales)->get('/sales/quotes?q='.$q)
                ->assertOk()->assertSee($company)
                ->assertDontSee('Mango Co V184');
        }
    }

    public function test_v184_legacy_currency_case_canonical(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Curr V184');
        $this->quote($sales, 'Usd Co V184', 'Mango',
            ['amount' => 1250.50, 'currency' => ' usd ']);
        $this->quote($sales, 'Eur Co V184', 'Mango',
            ['amount' => 900, 'currency' => 'eur']);

        $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()
            ->assertSee('data-currency="USD"', false)
            ->assertSee('USD 1,250.50')
            ->assertDontSee('value="usd"', false)
            // Unknown currency jemon ache temon-i thakbe.
            ->assertSee('data-currency="eur"', false);
    }
}
