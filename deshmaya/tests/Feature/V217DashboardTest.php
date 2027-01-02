<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\BdNote;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\PayrollRun;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Services\ApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V217: status ':'/BOM SQL fold ferot (V215 depth trade e
 *  bad gesilo) — payroll lock, closed quote count/oracle,
 *  employee_code duplicate; BOM email dedupe; word-joiner
 *  company name search. */
class V217DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function payrollLockCheck(): void
    {
        $service = new class extends ApprovalService
        {
            public function check($from, $to): void
            {
                $this->assertPayrollOpen($from, $to);
            }
        };
        $service->check(now('Asia/Dhaka')->format('Y-m-d'),
            now('Asia/Dhaka')->format('Y-m-d'));
    }

    public function test_v217_payroll_released_colon_still_locks(): void
    {
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'released', 'total_net' => 100,
        ]);
        // Legacy 'released:' — PHP statusKey released, SQL
        // prefilter ':' fold korto na bole lock faki dito.
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['status' => 'released:']);

        $this->expectException(\DomainException::class);
        $this->payrollLockCheck();
    }

    public function test_v217_payroll_bom_released_still_locks(): void
    {
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'released', 'total_net' => 100,
        ]);
        // CSV import BOM shoho status — PHP strip kore,
        // SQL sqlStatusKey te BOM chilo na, lock faki.
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['status' => "\u{FEFF}released"]);

        $this->expectException(\DomainException::class);
        $this->payrollLockCheck();
    }

    public function test_v217_quote_bom_email_no_duplicate(): void
    {
        Mail::fake();
        $category = Category::create([
            'name' => 'Fruit V217', 'slug' => 'fruit-v217']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V217',
            'slug' => 'mango-v217', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V217',
            'email' => 'buyer217@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        // Legacy BOM email — PHP emailKey strip kore, SQL
        // sqlEmailKey te BOM chilo na, duplicate lead.
        DB::table('quote_requests')
            ->update(['email' => "\u{FEFF}buyer217@example.com"]);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v217_closed_colon_bom_quote_counts_closed(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V217');
        foreach (['closed:', "\u{FEFF}closed"] as $i => $status) {
            $quote = QuoteRequest::create([
                'name' => 'Closed Buyer V217 '.$i,
                'email' => 'closed217-'.$i.'@example.com',
                'country' => 'Canada', 'status' => 'closed',
                'assigned_to' => $sales->id,
            ]);
            DB::table('quote_requests')->where('id', $quote->id)
                ->update(['status' => $status]);
        }

        $this->actingAs($sales);
        request()->query->replace(['status' => 'closed']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame(2, $page->counts['closed'] ?? 0);
        $this->assertCount(2, $page->quotes);
    }

    public function test_v217_closed_colon_unowned_no_search_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer V217');
        $quote = QuoteRequest::create([
            'name' => 'Secret Buyer V217', 'company' => 'Acme V217',
            'email' => 'secret217@example.com', 'country' => 'Canada',
            'status' => 'closed', 'assigned_to' => null,
        ]);
        // Unowned 'closed:' SQL e editable dhora hoye secret
        // naam search e hit/miss diye guess confirm hoto.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => 'closed:']);

        $this->actingAs($viewer);
        request()->query->replace(['q' => 'Secret Buyer']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(0, $page->quotes);
    }

    public function test_v217_employee_code_colon_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V217');
        $existing = $this->staff(StaffRole::SalesManager, 'Holder V217');
        $other = $this->staff(StaffRole::Social, 'Other V217');
        DB::table('users')->where('id', $existing->id)
            ->update(['employee_code' => 'DM-217:']);

        $this->actingAs($om)->post(route('employees.update', $other), [
            'employee_code' => 'DM-217',
        ])->assertSessionHasErrors('employee_code');
        $this->assertNull($other->fresh()->employee_code);
    }

    public function test_v217_word_joiner_company_name_search(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer WJ V217');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner WJ V217');
        $quote = QuoteRequest::create([
            'name' => 'Zebra Buyer V217', 'company' => null,
            'email' => 'zebra217@example.com', 'country' => 'Canada',
            'status' => 'quoted', 'assigned_to' => $owner->id,
        ]);
        // Word-joiner-only company — heading e naam dekha
        // jay (PHP blank), SQL sqlNormKey te WJ chilo na
        // bole name search e milto na.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['company' => "\u{2060}"]);

        $this->actingAs($viewer);
        request()->query->replace(['q' => 'Zebra Buyer']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(1, $page->quotes);
    }

    public function test_v217_bd_note_type_colon_in_section(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V217');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Market V217',
            'body' => 'Body V217', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        // Legacy 'market:' — SQL type compare miss e note
        // kono section ei asto na, duplicate o banto.
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['type' => 'market:']);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(1, $page->noteTotals['market'] ?? null);
        $this->assertContains($note->id,
            array_column($page->notesByType['market'] ?? [], 'id'));
    }

    public function test_v217_bd_quoted_country_target_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Quote V217');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Canada', 'month' => $month,
            'target_enquiries' => 12, 'created_by' => $bd->id,
        ]);
        // CSV import quote shoho country — countryKey quote
        // katto na bole twin mile na, duplicate target.
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['country' => '"Canada"']);

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Canada', 'month' => $month,
            'target_enquiries' => 20,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(20, (int) BdTarget::first()->target_enquiries);
    }
}
