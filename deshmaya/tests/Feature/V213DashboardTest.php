<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\PayrollRun;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use App\Services\PayrollService;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V213: VT/FF/ZWNJ SQL fold, payroll month variant, email
 *  leading-dot, country bracket, unknown quote status,
 *  BD shipments show more, month ZWJ. */
class V213DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quotePayload(): array
    {
        $category = Category::create([
            'name' => 'Fruit V213', 'slug' => 'fruit-v213']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V213',
            'slug' => 'mango-v213', 'is_active' => true]);

        return [
            'name' => 'Import Buyer V213',
            'email' => 'buyer213@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];
    }

    public function test_v213_payroll_released_month_punctuation_blocks(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Pay V213');
        $month = now('Asia/Dhaka')->subMonth()->format('Y-m');
        // Legacy released run '2026-12;' — canonicalMonthKey
        // ASCII trim/regex e null, generate second draft baniye
        // double pay hoto. monthKey fold kore.
        PayrollRun::create(['month' => $month.';', 'status' => 'released']);

        $this->expectException(\DomainException::class);
        app(PayrollService::class)->generateRun($om, $month);
    }

    public function test_v213_employee_code_vt_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Code V213');
        $existing = $this->staff(StaffRole::SalesManager, 'Existing Code V213');
        // Legacy code seshe VT — PHP codeKey strip kore, SQL
        // sqlCodeKey te VT fold chilo na, duplicate code hoto.
        DB::table('users')->where('id', $existing->id)
            ->update(['employee_code' => "DM-213\x0B"]);

        $this->actingAs($om)->post(route('employees.store'), [
            'name' => 'New Person V213',
            'email' => 'new213@example.com',
            'role' => StaffRole::Social->value,
            'password' => 'secret-password-213',
            'password_confirmation' => 'secret-password-213',
            'employee_code' => 'DM-213',
        ])->assertSessionHasErrors('employee_code');
    }

    public function test_v213_quote_legacy_email_leading_dot_no_duplicate(): void
    {
        Mail::fake();
        $this->assertSame('buyer213@example.com',
            TextGuard::emailKey('.buyer213@example.com'));
        $this->assertSame('buyer213@example.com',
            TextGuard::emailKey('buyer213.@example.com'));
        $payload = $this->quotePayload();
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        DB::table('quote_requests')
            ->update(['email' => '.buyer213@example.com']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v213_quote_legacy_country_bracket_no_duplicate(): void
    {
        Mail::fake();
        $this->assertSame('canada', TextGuard::countryKey('(Canada)'));
        $payload = $this->quotePayload();
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        DB::table('quote_requests')->update(['country' => '(Canada)']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v213_unknown_quote_status_counts_as_new(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Quote V213');
        // Legacy unknown status 'pending' list e asto kintu
        // kono count/filter e na (V208 task er motoi).
        QuoteRequest::create([
            'name' => 'Pending Buyer V213',
            'email' => 'pending213@example.com',
            'country' => 'Canada', 'status' => 'pending',
        ]);

        $this->actingAs($sales);
        request()->query->replace(['status' => 'new']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame(1, $page->counts['new'] ?? 0);
        $this->assertCount(1, $page->quotes);
    }

    public function test_v213_bd_shipments_show_more(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Ship V213');
        foreach (range(1, 12) as $i) {
            Shipment::create([
                'product_name' => 'Mango '.$i, 'origin' => 'Dhaka',
                'destination' => 'Canada', 'status' => 'planned',
                'created_by' => $bd->id,
            ]);
        }

        $this->actingAs($bd);
        request()->query->replace(['shipments' => 'all']);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(12, $page->shipmentsTotal);
        $this->assertCount(12, $page->shipments);
    }

    public function test_v213_bd_target_month_zwj_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Month V213');
        $month = now('Asia/Dhaka')->startOfMonth()->addMonth()->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        // Month seshe ZWJ — PHP monthKey strip kore, SQL
        // sqlMonthKey te ZWJ chilo na, duplicate target banto.
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $month."\u{200D}"]);

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
    }
}
