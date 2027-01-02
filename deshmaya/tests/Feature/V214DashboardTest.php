<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\AttendanceSession;
use App\Models\Payment;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V214: attendance correction interval, report payment
 *  blank/negative, locked quote name search, BD shipments
 *  hidden input, split-mask equivalence. */
class V214DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v214_correction_checkout_rebuilds_interval(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V214');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker V214');
        $day = now('Asia/Dhaka')->subDay()->format('Y-m-d');
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $day,
            'check_in_at' => Carbon::parse($day.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => Carbon::parse($day.' 18:00', 'Asia/Dhaka')->utc(),
            'status' => 'present', 'worked_minutes' => 540,
        ]);
        $session->intervals()->create([
            'check_in_at' => Carbon::parse($day.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => Carbon::parse($day.' 18:00', 'Asia/Dhaka')->utc(),
            'worked_minutes' => 540,
        ]);

        // OM check-out 18:00 -> 13:00 correct korle purono
        // interval 540-i worked rekhe dito, payroll vul hoto.
        app(AttendanceService::class)->correct($session->fresh(), $om, [
            'check_out_at' => Carbon::parse($day.' 13:00', 'Asia/Dhaka'),
        ], 'Wrong check-out V214');

                $this->assertSame(240, (int) $session->fresh()->worked_minutes);
    }

    public function test_v214_clear_checkin_voids_intervals(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Void V214');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Void V214');
        $day = now('Asia/Dhaka')->subDay()->format('Y-m-d');
        $session = AttendanceSession::create([
            'user_id' => $worker->id, 'work_date' => $day,
            'check_in_at' => Carbon::parse($day.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => Carbon::parse($day.' 18:00', 'Asia/Dhaka')->utc(),
            'status' => 'present', 'worked_minutes' => 540,
        ]);
        $session->intervals()->create([
            'check_in_at' => Carbon::parse($day.' 09:00', 'Asia/Dhaka')->utc(),
            'check_out_at' => Carbon::parse($day.' 18:00', 'Asia/Dhaka')->utc(),
            'worked_minutes' => 540,
        ]);

        app(AttendanceService::class)->correct($session->fresh(), $om, [
            'check_in_at' => null,
        ], 'Not present V214');

        $this->assertSame(0, $session->fresh()->intervals()->count());
        $this->assertSame(0, (int) $session->fresh()->worked_minutes);
    }

    public function test_v214_report_payments_blank_and_negative(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Pay V214');
        foreach ([
            ['', 1000, null], ['pending', -500, null],
            ['released', 4000, now()], ['released', -1000, now()],
        ] as [$status, $amount, $paidAt]) {
            $payment = Payment::create([
                'type' => 'supplier', 'direction' => 'out',
                'party_name' => 'V214 '.$status.' '.$amount,
                'amount' => abs($amount), 'currency' => 'BDT',
                'method' => 'bank', 'status' => $status ?: 'pending',
                'paid_at' => $paidAt, 'created_by' => $om->id,
            ]);
            DB::table('payments')->where('id', $payment->id)
                ->update(['status' => $status, 'amount' => $amount]);
        }

        $totals = app(ReportService::class)->payments(
            now('Asia/Dhaka')->startOfMonth(),
            now('Asia/Dhaka')->endOfMonth());
        // Blank = pending (PaymentService V197), negative row
        // total komabe na — duita jaygay ek-i hisab.
        $this->assertSame('1000.00', $totals['due_total']);
        $this->assertSame(2, $totals['due_count']);
        $this->assertSame('4000.00', $totals['out_released']);
    }

    public function test_v214_locked_quote_name_search_when_company_blank(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer V214');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner V214');
        QuoteRequest::create([
            'name' => 'Zebra Buyer V214', 'company' => null,
            'email' => 'zebra214@example.com', 'country' => 'Canada',
            'status' => 'quoted', 'assigned_to' => $owner->id,
        ]);
        QuoteRequest::create([
            'name' => 'Hidden Name V214', 'company' => 'Acme V214',
            'email' => 'hidden214@example.com', 'country' => 'Canada',
            'status' => 'quoted', 'assigned_to' => $owner->id,
        ]);

        $this->actingAs($viewer);
        // Heading e naam dekha jay (company blank) — search eo
        // milbe. Company thakle naam oracle khulbe na.
        request()->query->replace(['q' => 'Zebra Buyer']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(1, $page->quotes);

        request()->query->replace(['q' => 'Hidden Name']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(0, $page->quotes);
    }

    public function test_v214_bd_filter_keeps_shipments_expanded(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            'name="shipments" value="all"', $blade);
    }

    public function test_v214_split_mask_equivalence(): void
    {
        $method = new \ReflectionMethod(SalesQuotes::class, 'maskSplitFields');
        $method->setAccessible(true);
        $raw = ['company' => '017123', 'country' => '45678',
            'product' => 'Mango'];
        $masked = $method->invoke(null, $raw, $raw);
        $this->assertSame('Hidden', $masked['company']);
        $this->assertSame('Hidden', $masked['country']);
        $this->assertSame('Hidden', $masked['product']); // fail-closed

        $normal = ['company' => 'Fresh Foods', 'country' => 'Canada',
            'product' => 'Mango'];
        $this->assertSame($normal, $method->invoke(null, $normal, $normal));
    }
}
