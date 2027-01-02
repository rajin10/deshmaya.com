<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\User;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V180 Sales: ISO alias, product twin cap, blank contact order. */
class V180SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v180_iso_country_aliases(): void
    {
        foreach (['PL' => 'poland', 'EE' => 'estonia',
            'IE' => 'ireland', 'GR' => 'greece', 'HU' => 'hungary',
            'LT' => 'lithuania', 'MT' => 'malta', 'CY' => 'cyprus',
            'LU' => 'luxembourg', 'BE' => 'belgium',
            'CH' => 'switzerland', 'SE' => 'sweden',
            'FI' => 'finland', 'PT' => 'portugal', 'DK' => 'denmark',
            'NO' => 'norway', 'LV' => 'latvia'] as $code => $name) {
            $this->assertSame($name, TextGuard::countryKey($code), $code);
        }
        $this->assertSame(TextGuard::countryKey('Poland'),
            TextGuard::countryKey('PL'));
        $this->assertContains('pl', TextGuard::countryAliases('Poland'));
    }

    public function test_v180_product_twin_beyond_cap_row_id(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Prod V180');
        $category = Category::create(['name' => 'Fruit V180']);
        $first = Product::create([
            'category_id' => $category->id,
            'name' => 'Twin Mango V180', 'slug' => 'twin-mango-v180-a',
            'is_active' => true, 'sort_order' => 1,
        ]);
        for ($i = 2; $i <= 100; $i++) {
            Product::create([
                'category_id' => $category->id,
                'name' => 'Product V180 '.$i, 'slug' => 'product-v180-'.$i,
                'is_active' => true, 'sort_order' => $i,
            ]);
        }
        Product::create([
            'category_id' => $category->id,
            'name' => 'Twin Mango V180', 'slug' => 'twin-mango-v180-b',
            'is_active' => true, 'sort_order' => 101,
        ]);

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $this->assertCount(100, $page->products);
        $this->assertSame('Twin Mango V180 #'.$first->id,
            $page->products[0]['name']);
    }

    public function test_v180_blank_contact_before_replied_cap(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Contact V180');
        for ($i = 1; $i <= 20; $i++) {
            ContactMessage::create([
                'name' => 'Replied V180 '.$i,
                'email' => 'replied180-'.$i.'@example.com',
                'message' => 'Done V180', 'status' => 'replied',
            ]);
        }
        $blank = ContactMessage::create([
            'name' => 'Blank Status V180',
            'email' => 'blank180@example.com',
            'message' => 'Please reply V180', 'status' => 'new',
        ]);
        $blank->forceFill(['status' => ''])->save();

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $names = array_column($page->contacts, 'company');
        $this->assertContains('Blank Status V180', $names);
        $this->assertCount(20, $page->contacts);
    }
}
