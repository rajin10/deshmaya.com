<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V211: code UI punctuation, triple-dot email, month variants. */
class V211DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v211_create_employee_code_punctuation_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Code V211');
        $existing = $this->staff(StaffRole::SalesManager, 'Existing Code V211');
        DB::table('users')->where('id', $existing->id)
            ->update(['employee_code' => 'DM-211;']);

        $this->actingAs($om)->post(route('employees.store'), [
            'name' => 'New Person V211',
            'email' => 'new211@example.com',
            'role' => StaffRole::Social->value,
            'password' => 'secret-password-211',
            'password_confirmation' => 'secret-password-211',
            'employee_code' => 'DM-211',
        ])->assertSessionHasErrors('employee_code');
        $this->assertDatabaseMissing('users',
            ['email' => 'new211@example.com']);
    }

    public function test_v211_update_employee_code_punctuation_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Edit V211');
        $existing = $this->staff(StaffRole::SalesManager, 'Holder Code V211');
        $other = $this->staff(StaffRole::Social, 'Other Code V211');
        DB::table('users')->where('id', $existing->id)
            ->update(['employee_code' => 'DM-212;']);

        $this->actingAs($om)->post(route('employees.update', $other), [
            'employee_code' => 'DM-212',
        ])->assertSessionHasErrors('employee_code');
        $this->assertNull($other->fresh()->employee_code);

        // Nijer legacy code hubhu rekhe save cholbe.
        $this->post(route('employees.update', $existing), [
            'employee_code' => 'DM-212;',
            'designation' => 'Sales lead',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Sales lead', $existing->fresh()->designation);
    }

    public function test_v211_quote_legacy_email_triple_dot_no_duplicate(): void
    {
        Mail::fake();
        $this->assertSame('buyer211@example.com',
            TextGuard::emailKey('buyer211@example.com...'));
        $category = Category::create([
            'name' => 'Fruit V211', 'slug' => 'fruit-v211']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V211',
            'slug' => 'mango-v211', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V211',
            'email' => 'buyer211@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        DB::table('quote_requests')
            ->update(['email' => 'buyer211@example.com...']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v211_bd_target_month_double_dot_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Month V211');
        $month = now('Asia/Dhaka')->startOfMonth()->addMonth()->format('Y-m');
        $this->assertSame($month, TextGuard::monthKey($month.'..'));
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $month.'..']);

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

    public function test_v211_bd_target_month_newline_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Line V211');
        $month = now('Asia/Dhaka')->startOfMonth()->addMonths(2)->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Canada', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $month."\n"]);

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Canada', 'month' => $month,
            'target_enquiries' => 30,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(30, $target->fresh()->target_enquiries);
        $this->assertSame($month, $target->fresh()->month);
    }
}
