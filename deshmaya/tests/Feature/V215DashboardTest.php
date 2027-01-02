<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\AttendanceSession;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V215: attendance widen, status FF/ZWNJ, email colon,
 *  Bengali-digit BD month, fullwidth approved task,
 *  fullwidth QC pass duplicate. */
class V215DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v215_correction_widen_checkout_extends_worked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V215');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker V215');
        $day = now('Asia/Dhaka')->subDay()->format('Y-m-d');
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $day,
            'check_in_at' => Carbon::parse($day.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => Carbon::parse($day.' 13:00', 'Asia/Dhaka')->utc(),
            'status' => 'present', 'worked_minutes' => 240,
        ]);
        $session->intervals()->create([
            'check_in_at' => Carbon::parse($day.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => Carbon::parse($day.' 13:00', 'Asia/Dhaka')->utc(),
            'worked_minutes' => 240,
        ]);

        // V214 clamp sudhu window choto hole katto — OM
        // check-out 13:00 -> 18:00 barale worked 240-i
        // theke payroll kom hoto.
        app(AttendanceService::class)->correct($session->fresh(), $om, [
            'check_out_at' => Carbon::parse($day.' 18:00', 'Asia/Dhaka'),
        ], 'Actually stayed V215');

        $this->assertSame(540, (int) $session->fresh()->worked_minutes);
    }

    public function test_v215_closed_ff_zwnj_quote_counts_closed(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V215');
        foreach (["closed\x0C", "closed\u{200C}"] as $i => $status) {
            $quote = QuoteRequest::create([
                'name' => 'Closed Buyer V215 '.$i,
                'email' => 'closed215-'.$i.'@example.com',
                'country' => 'Canada', 'status' => 'closed',
                'assigned_to' => $sales->id,
            ]);
            // Legacy FF/ZWNJ status — PHP statusKey fold kore
            // closed, SQL sqlStatusKey te fold chilo na bole
            // count e new hoye jeto.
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

    public function test_v215_quote_legacy_email_colon_no_duplicate(): void
    {
        Mail::fake();
        $category = Category::create([
            'name' => 'Fruit V215', 'slug' => 'fruit-v215']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V215',
            'slug' => 'mango-v215', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V215',
            'email' => 'buyer215@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        // Legacy email seshe ':' — PHP emailKey bad dey,
        // SQL sqlEmailKey te ':' chilo na, duplicate lead.
        DB::table('quote_requests')
            ->update(['email' => 'buyer215@example.com:']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v215_bd_target_bengali_digit_month_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Month V215');
        $month = now('Asia/Dhaka')->startOfMonth()->addMonth()->format('Y-m');
        $bengali = strtr($month, [
            '0' => '০', '1' => '১', '2' => '২', '3' => '৩',
            '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭',
            '8' => '৮', '9' => '৯',
        ]);
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        // Bengali-digit month — PHP monthKey fold kore,
        // SQL sqlMonthKey pare na, duplicate target banto.
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $bengali]);

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(25, (int) BdTarget::first()->target_enquiries);
    }

    public function test_v215_fullwidth_approved_task_can_recreate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Task V215');
        $task = Task::create([
            'title' => 'Call buyer V215', 'assigned_to' => $bd->id,
            'created_by' => $bd->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        // Fullwidth approved — PHP statusKey approved, SQL
        // NOT IN e open dhora hoto, notun task atke jeto.
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => 'ａｐｐｒｏｖｅｄ']);

        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'Call buyer V215',
        ])->assertSessionHas('bd_status');
        $this->assertSame(2, Task::count());
    }

    public function test_v215_fullwidth_qc_pass_no_duplicate(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V215');
        $check = QualityCheck::create([
            'product' => 'Mango V215', 'grade' => 'A',
            'decision' => 'pass', 'score' => 5,
            'note' => 'Good carton V215', 'checked_by' => $quality->id,
        ]);
        // Fullwidth pass — PHP statusKey pass, SQL prefilter
        // miss kore duplicate QC save hoto.
        DB::table('quality_checks')->where('id', $check->id)
            ->update(['decision' => 'ｐａｓｓ']);

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Mango V215', 'grade' => 'A',
                'decision' => 'pass', 'score' => 5,
                'note' => 'Good carton V215',
            ]);
        $this->assertSame(1, QualityCheck::count());
    }
}
