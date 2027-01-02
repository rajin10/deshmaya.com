<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V204 Sales: label nameKey count, SQL comma status, unit 'kg.'. */
class V204SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v204_owner_label_punctuation_twin_gets_id(): void
    {
        $a = $this->staff(StaffRole::SalesManager, 'Md. Rahim V204');
        $b = $this->staff(StaffRole::SalesManager, 'Md Rahim V204');

        $this->actingAs($a);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();
        $names = array_column($page->owners, 'name', 'id');
        $this->assertSame('Md. Rahim V204 #'.$a->id, $names[$a->id] ?? null);
        $this->assertSame('Md Rahim V204 #'.$b->id, $names[$b->id] ?? null);
    }

    public function test_v204_product_label_hyphen_twin_gets_id(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Prod V204');
        $category = Category::create(['name' => 'Veg V204']);
        $a = Product::create(['category_id' => $category->id,
            'name' => 'Green-Chilli V204', 'is_active' => true]);
        $b = Product::create(['category_id' => $category->id,
            'name' => 'Green Chilli V204', 'is_active' => true]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $tools = new SalesTools;
        $tools->mount();
        $options = array_column($tools->productOptions, 'name', 'id');
        $this->assertSame('Green-Chilli V204 #'.$a->id, $options[$a->id] ?? null);
        $this->assertSame('Green Chilli V204 #'.$b->id, $options[$b->id] ?? null);
        $rows = array_column($tools->products, 'name', 'id');
        $this->assertSame('Green-Chilli V204 #'.$a->id, $rows[$a->id] ?? null);
        $this->assertSame('Green Chilli V204 #'.$b->id, $rows[$b->id] ?? null);
    }

    public function test_v204_closed_comma_quote_sql_closed_and_unit(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Comma V204');
        $closed = QuoteRequest::create([
            'name' => 'Buyer V204', 'company' => 'Closed Comma V204',
            'email' => 'closed204@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'closed', 'assigned_to' => $sales->id,
        ]);
        DB::table('quote_requests')->where('id', $closed->id)
            ->update(['status' => 'closed,', 'unit' => 'kg.']);
        $open = QuoteRequest::create([
            'name' => 'Buyer V204', 'company' => 'Open Comma V204',
            'email' => 'open204@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $sales->id,
        ]);

        // 'closed,' SQL filter eo closed, open list e na.
        $this->actingAs($sales);
        request()->query->replace(['status' => 'closed']);
        $page = new SalesQuotes;
        $page->mount();
        $ids = array_column($page->quotes, 'id');
        $this->assertContains($closed->id, $ids);
        $this->assertNotContains($open->id, $ids);
        $row = collect($page->quotes)->firstWhere('id', $closed->id);
        $this->assertSame('5 kg', $row['quantity'] ?? null);
    }
}
