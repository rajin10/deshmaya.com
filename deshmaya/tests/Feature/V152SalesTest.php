<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\AttendanceSession;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V152 Sales: array old-input, search oracle separators, trashed owner OM, days present, inactive canAccess. */
class V152SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V152',
            'email' => 'buyer152s@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v152_public_array_old_input_no_500(): void
    {
        $this->post('/request-a-quote', ['name' => ['x']])
            ->assertRedirect();
        $this->get('/request-a-quote')->assertOk();
        $this->post('/contact-us', ['name' => ['x']])->assertRedirect();
        $this->get('/contact-us')->assertOk();
    }

    public function test_v152_search_separator_oracle_blocked(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Oracle V152');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Oracle V152');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'john@example=com',
            'product_name' => 'UniqueFruitV152',
            'email' => 'locked152@example.com',
        ]);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => '017-12 boxes call 345-678',
            'product_name' => 'UniqueDigitV152',
            'email' => 'locked152b@example.com',
        ]);
        $this->actingAs($viewer);
        foreach (['example=com', 'example,com', 'example[com]',
            'example[.]com', 'john<at>example'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()->assertDontSee('UniqueFruitV152');
        }
        $this->get('/sales/quotes?q='.urlencode('017-12 boxes'))
            ->assertOk()->assertDontSee('UniqueDigitV152');
    }

    public function test_v152_om_trashed_owner_unchanged_already_set(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Owner V152');
        $dead = $this->staff(StaffRole::SalesManager, 'Dead Owner V152');
        $quote = $this->quote(['assigned_to' => $dead->id,
            'status' => 'quoted']);
        $dead->delete();
        $this->actingAs($om)->post(
            route('quotes.assign', $quote),
            ['assigned_to' => $dead->id])
            ->assertSessionHas('quote_status');
        $this->assertSame($dead->id, $quote->fresh()->assigned_to);
    }

    public function test_v152_inactive_sales_cannot_access_pages(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Inactive Sales V152');
        $sales->forceFill(['is_active' => false])->save();
        $this->actingAs($sales->fresh());
        $this->assertFalse(SalesQuotes::canAccess());
        $this->assertFalse(SalesTools::canAccess());
    }

    public function test_v152_roman_spelled_digit_phone_caught(): void
    {
        $this->assertTrue(ContactGuard::contains(
            'shunno ek shat ek dui tin char pach chhoy shat aath'));
        $this->assertFalse(ContactGuard::contains('one two three boxes'));
    }
}
