<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\SalesTarget;
use App\Models\User;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V212: CR variant code/email/month, month internal space. */
class V212DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v212_create_employee_code_cr_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Code V212');
        $existing = $this->staff(StaffRole::SalesManager, 'Existing Code V212');
        // Legacy/import code seshe CR — PHP codeKey fold kore,
        // SQL sqlCodeKey te CR fold chilo na, duplicate code
        // arekjon peye jeto.
        DB::table('users')->where('id', $existing->id)
            ->update(['employee_code' => "DM-212\r"]);

        $this->actingAs($om)->post(route('employees.store'), [
            'name' => 'New Person V212',
            'email' => 'new212@example.com',
            'role' => StaffRole::Social->value,
            'password' => 'secret-password-212',
            'password_confirmation' => 'secret-password-212',
            'employee_code' => 'DM-212',
        ])->assertSessionHasErrors('employee_code');
        $this->assertDatabaseMissing('users',
            ['email' => 'new212@example.com']);
    }

    public function test_v212_quote_legacy_email_cr_no_duplicate(): void
    {
        Mail::fake();
        $this->assertSame('buyer212@example.com',
            TextGuard::emailKey("buyer212@example.com\r"));
        $category = Category::create([
            'name' => 'Fruit V212', 'slug' => 'fruit-v212']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V212',
            'slug' => 'mango-v212', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V212',
            'email' => 'buyer212@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        DB::table('quote_requests')
            ->update(['email' => "buyer212@example.com\r"]);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v212_bd_target_month_cr_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Month V212');
        $month = now('Asia/Dhaka')->startOfMonth()->addMonth()->format('Y-m');
        $this->assertSame($month, TextGuard::monthKey($month."\r"));
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $month."\r"]);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->targets)->firstWhere('id', $target->id);
        $this->assertNotNull($row);
        $this->assertSame($month, $row['month']);

        $this->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame($month, $target->fresh()->month);
    }

    public function test_v212_bd_target_month_internal_space_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Space V212');
        $month = now('Asia/Dhaka')->startOfMonth()->addMonths(2)->format('Y-m');
        $spaced = str_replace('-', ' - ', $month);
        // Import lekha '2027 - 03' — month e space thakar kotha
        // na, kintu Invalid month + duplicate row banto.
        $this->assertSame($month, TextGuard::monthKey($spaced));
        $target = BdTarget::create([
            'country' => 'Canada', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $spaced]);

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Canada', 'month' => $month,
            'target_enquiries' => 30,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(30, $target->fresh()->target_enquiries);
        $this->assertSame($month, $target->fresh()->month);
    }

    public function test_v212_sales_target_month_internal_space_shows(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Month V212');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = SalesTarget::create([
            'user_id' => $sales->id, 'month' => $month,
            'target_quotes' => 10,
        ]);
        DB::table('sales_targets')->where('id', $target->id)
            ->update(['month' => str_replace('-', ' - ', $month)]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(10, $page->target['target_quotes'] ?? 0);
    }
}
