<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V163 Sales: UK number BD na, assign oracle, price-note duplicate naam, inactive product redirect. */
class V163SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function product(string $name, bool $active = true): Product
    {
        $category = Category::create(['name' => 'Cat V163 '.uniqid()]);

        return Product::create([
            'category_id' => $category->id, 'name' => $name,
            'is_active' => $active,
        ]);
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V163',
            'email' => 'buyer163@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v163_uk_bare_number_not_bd_landline(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales UK V163');
        $this->quote(['assigned_to' => $sales->id,
            'phone' => '07700 900123',
            'email' => 'uk163@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'phone' => '0296123456',
            'email' => 'land163@example.com',
            'company' => 'Landline Co V163']);

        // UK bare number BD baniye vul wa.me/tel na; asol BD
        // landline ekhono 880 diye cholbe.
        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertDontSee('wa.me/8807700900123', false)
            ->assertDontSee('tel:+8807700900123', false)
            ->assertSee('tel:+880296123456', false)
            ->assertSee('wa.me/880296123456', false);
    }

    public function test_v163_ineligible_owner_same_error_as_missing_id(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Assign V163');
        $bd = $this->staff(
            StaffRole::BusinessDevelopment, 'BD Owner V163');
        $inactive = $this->staff(
            StaffRole::SalesManager, 'Inactive Owner V163');
        $inactive->forceFill(['is_active' => false])->save();
        $quote = $this->quote();

        $this->actingAs($sales);
        foreach ([$bd->id, $inactive->id, 999999] as $ownerId) {
            $this->post(route('quotes.assign', $quote->id), [
                'assigned_to' => $ownerId,
            ])->assertSessionHasErrors(['assigned_to'
                    => 'The selected assigned to is invalid.'])
                ->assertSessionHas('quote_form_id', $quote->id)
                ->assertSessionHasInput('assigned_to')
                ->assertSessionMissing('quote_error');
            $this->assertNull($quote->fresh()->assigned_to);
        }
    }

    public function test_v163_price_note_duplicate_product_name_gets_id(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Note V163');
        $active = $this->product('Mango V163');
        $this->product('MANGO V163');
        $inactive = $this->product('Mango V163', false);
        $unique = $this->product('Unique Fruit V163');

        $uniqueNote = PriceNote::create([
            'product_id' => $unique->id,
            'note' => 'Price up V163', 'created_by' => $viewer->id,
        ]);
        $inactiveNote = PriceNote::create([
            'product_id' => $inactive->id,
            'note' => 'Price up V163', 'created_by' => $viewer->id,
        ]);
        // Banner er jonno sobcheye notun note active product e.
        $activeNote = PriceNote::create([
            'product_id' => $active->id,
            'note' => 'Price up V163', 'created_by' => $viewer->id,
        ]);

        $this->actingAs($viewer);
        $tools = new SalesTools;
        $tools->mount();
        $labels = collect($tools->priceNotes)
            ->pluck('product', 'id');
        $this->assertSame('Mango V163 #'.$active->id,
            $labels[$activeNote->id]);
        $this->assertSame('Mango V163 #'.$inactive->id.' (inactive)',
            $labels[$inactiveNote->id]);
        $this->assertSame('Unique Fruit V163', $labels[$uniqueNote->id]);
        $this->assertSame('Mango V163 #'.$active->id,
            $tools->newPriceNote['product']);
    }

    public function test_v163_inactive_product_validation_goes_to_quote_form(): void
    {
        Mail::fake();
        $payload = [
            'name' => 'Import Buyer', 'company' => 'Fresh Co V163',
            'email' => 'not-an-email', 'country' => 'Canada',
            'quantity' => '5', 'unit' => 'kg',
            'message' => 'Hello V163',
        ];

        // Inactive product page (404) te back na — quote form e.
        $inactive = $this->product('Inactive Fruit V163', false);
        $this->from(route('products.show', $inactive->slug))
            ->post(route('request-quote.submit'),
                $payload + ['product_id' => $inactive->id])
            ->assertRedirect(route('request-quote'))
            ->assertSessionHasErrors('email')
            ->assertSessionHasInput('dedupe_product_id');

        // Trashed product eo ek-i.
        $trashed = $this->product('Trashed Fruit V163');
        $trashed->delete();
        $this->from(route('products.show', $trashed->slug))
            ->post(route('request-quote.submit'),
                $payload + ['product_id' => $trashed->id])
            ->assertRedirect(route('request-quote'))
            ->assertSessionHasErrors('email');

        // Active product hole ager motoi product page e back.
        $active = $this->product('Active Fruit V163');
        $this->from(route('products.show', $active->slug))
            ->post(route('request-quote.submit'),
                $payload + ['product_id' => $active->id])
            ->assertRedirect(route('products.show', $active->slug))
            ->assertSessionHasErrors('email');
    }
}
