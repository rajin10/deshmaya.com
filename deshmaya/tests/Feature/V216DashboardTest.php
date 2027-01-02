<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\Employees;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\MyPayslip;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\BdTarget;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\SalesTarget;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\PresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V216: Sales tab/Bengali month target, BD Bengali month
 *  list, payslip Bengali twin, employees code search fold,
 *  payroll lock prefilter guard. */
class V216DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function bengaliMonth(string $month): string
    {
        return strtr($month, [
            '0' => '০', '1' => '১', '2' => '২', '3' => '৩',
            '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭',
            '8' => '৮', '9' => '৯',
        ]);
    }

    public function test_v216_sales_tab_month_target_no_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Tab V216');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = SalesTarget::create([
            'user_id' => $sales->id, 'month' => $month,
            'target_quotes' => 5,
        ]);
        // Legacy tab month — PHP monthKey fold kore, SQL
        // sqlMonthKey te tab nai (V213 depth), duplicate row.
        DB::table('sales_targets')->where('id', $target->id)
            ->update(['month' => $month."\t"]);

        $this->actingAs($sales)
            ->post(route('sales-target.store'), [
                'target_quotes' => 9, 'month' => $month,
            ])->assertSessionHas('sales_status');

        $this->assertSame(1, SalesTarget::count());
        $this->assertSame(9, (int) SalesTarget::first()->target_quotes);
        $this->assertSame($month, SalesTarget::first()->month);
    }

    public function test_v216_sales_bengali_month_target_shows(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Bn V216');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = SalesTarget::create([
            'user_id' => $sales->id, 'month' => $month,
            'target_quotes' => 7,
        ]);
        DB::table('sales_targets')->where('id', $target->id)
            ->update(['month' => $this->bengaliMonth($month)]);

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(7, $page->target['target_quotes'] ?? 0);
    }

    public function test_v216_bd_bengali_month_target_in_list(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Bn V216');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Canada', 'month' => $month,
            'target_enquiries' => 12, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $this->bengaliMonth($month)]);
        // Purono Bengali month SQL string compare e cutoff
        // par hoye list e asto (UTF-8 byte boro).
        $old = BdTarget::create([
            'country' => 'France', 'month' => '2020-01',
            'target_enquiries' => 3, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $old->id)
            ->update(['month' => $this->bengaliMonth('2020-01')]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(1, $page->targetsTotal);
        $this->assertCount(1, $page->targets);
        $this->assertSame($month, $page->targets[0]['month']);
    }

    public function test_v216_payslip_bengali_twin_dedupes(): void
    {
        $worker = $this->staff(StaffRole::SalesManager, 'Slip Bn V216');
        $month = now('Asia/Dhaka')->format('Y-m');
        foreach ([$month, $this->bengaliMonth($month)] as $i => $m) {
            $run = PayrollRun::create([
                'month' => now('Asia/Dhaka')->subMonths($i)->format('Y-m'),
                'status' => 'released', 'total_net' => 1000 + $i,
            ]);
            DB::table('payroll_runs')->where('id', $run->id)
                ->update(['month' => $m]);
            Payslip::create([
                'payroll_run_id' => $run->id, 'user_id' => $worker->id,
                'basic' => 1000, 'net' => 1000 + $i,
                'status' => 'released',
            ]);
        }

        $this->actingAs($worker);
        $page = new MyPayslip;
        $page->mount();
        // Ek-i month er twin duibar asto, label o raw Bengali.
        $this->assertSame(1, $page->payslipsTotal);
        $this->assertSame(now('Asia/Dhaka')->format('M Y'),
            $page->payslips[0]['month']);
    }

    public function test_v216_employees_search_code_fold(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V216');
        $worker = $this->staff(StaffRole::Social, 'Worker Code V216');
        DB::table('users')->where('id', $worker->id)
            ->update(['employee_code' => 'DM 216;']);

        $this->actingAs($om);
        $page = new Employees;
        $page->mount(app(PresenceService::class));
        $row = collect($page->rows)->firstWhere('id', $worker->id);
        // Search e 'dm-216' likhle legacy 'DM 216;' milto na.
        $this->assertStringContainsString('dm_216', $row['search'] ?? '');
    }

    public function test_v216_payroll_lock_bengali_month_still_blocks(): void
    {
        $month = now('Asia/Dhaka')->format('Y-m');
        // Onno month er onek run thakleo lock sudhu matching
        // month ei — Bengali-digit released run block korbei.
        for ($i = 1; $i <= 5; $i++) {
            PayrollRun::create([
                'month' => now('Asia/Dhaka')->subMonths($i)->format('Y-m'),
                'status' => 'released', 'total_net' => 100,
            ]);
        }
        $run = PayrollRun::create([
            'month' => $month, 'status' => 'released',
            'total_net' => 100,
        ]);
        DB::table('payroll_runs')->where('id', $run->id)
            ->update(['month' => $this->bengaliMonth($month)]);

        $service = new class extends ApprovalService
        {
            public function check($from, $to): void
            {
                $this->assertPayrollOpen($from, $to);
            }
        };
        $this->expectException(\DomainException::class);
        $service->check(now('Asia/Dhaka')->format('Y-m-d'),
            now('Asia/Dhaka')->format('Y-m-d'));
    }
}
