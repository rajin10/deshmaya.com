<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V205 Sales: closed;/? SQL, target audit, nameKey ! twin. */
class V205SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v205_closed_semicolon_question_quote_sql(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V205');
        foreach (['closed;', 'closed?'] as $i => $status) {
            $quote = QuoteRequest::create([
                'name' => 'Buyer V205', 'company' => 'Closed V205 '.$i,
                'email' => 'closed205-'.$i.'@example.com',
                'country' => 'Malaysia', 'product_name' => 'Mango',
                'quantity' => 5, 'unit' => 'kg', 'status' => 'closed',
                'assigned_to' => $sales->id,
            ]);
            DB::table('quote_requests')->where('id', $quote->id)
                ->update(['status' => $status]);
        }

        $this->actingAs($sales);
        request()->query->replace(['status' => 'closed']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(2, $page->quotes);
    }

    public function test_v205_target_change_writes_audit(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Target V205');

        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => '10',
        ])->assertSessionHas('sales_status');
        $afterFirst = AuditLog::where('action', 'sales_target.saved')->count();

        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => '20',
        ])->assertSessionHas('sales_status');
        $this->assertSame($afterFirst + 1,
            AuditLog::where('action', 'sales_target.saved')->count());

        // Ek-i value abar save e false audit na.
        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => '20',
        ]);
        $this->assertSame($afterFirst + 1,
            AuditLog::where('action', 'sales_target.saved')->count());
    }

    public function test_v205_product_label_exclaim_twin_gets_id(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Prod V205');
        $category = Category::create(['name' => 'Veg V205']);
        $a = Product::create(['category_id' => $category->id,
            'name' => 'Mango! V205', 'is_active' => true]);
        $b = Product::create(['category_id' => $category->id,
            'name' => 'Mango V205', 'is_active' => true]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $tools = new SalesTools;
        $tools->mount();
        $options = array_column($tools->productOptions, 'name', 'id');
        $this->assertSame('Mango! V205 #'.$a->id, $options[$a->id] ?? null);
        $this->assertSame('Mango V205 #'.$b->id, $options[$b->id] ?? null);
    }
}
