<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** V177 OM: phantom absent, split attachment, advance approve, sibling demote. */
class V177OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function payslip(PayrollRun $run, User $worker): Payslip
    {
        return Payslip::where('payroll_run_id', $run->id)
            ->where('user_id', $worker->id)->firstOrFail();
    }

    public function test_v177_released_payroll_correction_no_phantom_absent(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Phantom V177');
        $worker = $this->staff(StaffRole::Creative, 'Worker Phantom V177');
        $date = now('Asia/Dhaka')->subDay()->toDateString();
        PayrollRun::create([
            'month' => substr($date, 0, 7), 'status' => 'released',
        ]);

        // Row nai, released month e present correction reject —
        // banano absent row-o thakbe na.
        $this->actingAs($om)->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $date,
            'check_in_at' => $date.' 09:00',
            'check_out_at' => $date.' 18:00',
            'status' => 'present', 'reason' => 'Fix V177',
            'expected_updated_at' => 'none',
        ])->assertSessionHas('attendance_error');
        $this->assertSame(0, AttendanceSession::count());
    }

    public function test_v177_convert_split_contact_via_attachment_name(): void
    {
        Storage::fake('local');
        $om = $this->staff(StaffRole::OperationManager, 'OM Split V177');
        $worker = $this->staff(StaffRole::Creative, 'Worker Split V177');
        Storage::disk('local')->put('conversations/1/note.txt', 'hello177');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($om, $worker);
        $message = $service->send($om, $direct, 'buyer@', [[
            'path' => 'conversations/1/note.txt',
            'original_name' => 'gmail.com.txt', 'mime' => 'text/plain',
            'size' => 8,
        ]]);

        $task = $service->convertMessageToTask($om, $message, $worker->id);
        $visible = $task->title.' '.$task->brief.' '
            .$task->assets()->pluck('title')->implode(' ');
        // Brief + asset title jora dileo email banano jabe na.
        $this->assertStringNotContainsString('buyer@', $visible);
        $this->assertStringNotContainsString('gmail.com', $visible);
        $this->assertStringNotContainsString(
            'buyer@gmail.com', str_replace(' ', '', $visible));
    }

    public function test_v177_approve_checks_advance_reserve_fresh(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Advance V177');
        $worker = $this->staff(StaffRole::Creative, 'Worker Advance V177');
        $payroll = app(PayrollService::class);
        $payroll->saveStructure($om, $worker, [
            'basic' => 26000, 'mode' => 'fixed',
        ]);
        $advance = $payroll->createAdvance($om, $worker, 5000, 'Advance V177');
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $this->assertSame('5000.00',
            (string) $this->payslip($run, $worker)->advance_adjusted);

        // Draft thaka obosthai advance cancel — approve e
        // stale reserve dhora porbe, release porjonto na.
        $payroll->cancelAdvance($om, $advance, 'Returned V177');
        try {
            $payroll->approveRun($om, $run);
            $this->fail('Stale advance reserve approve hoye gelo');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Advance changed after generate', $e->getMessage());
        }
        $this->assertSame('draft', $run->fresh()->status);
        $this->assertSame('draft', $this->payslip($run, $worker)->status);
    }

    public function test_v177_adjust_demotes_all_approved_siblings(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Sibling V177');
        $payroll = app(PayrollService::class);
        $workers = [];
        foreach (['A', 'B', 'C'] as $tag) {
            $workers[$tag] = $this->staff(
                StaffRole::Creative, 'Worker '.$tag.' V177');
            $payroll->saveStructure($om, $workers[$tag], [
                'basic' => 26000, 'mode' => 'fixed',
            ]);
        }
        $month = now('Asia/Dhaka')->format('Y-m');
        $run = $payroll->generateRun($om, $month);
        $payroll->approveRun($om, $run);
        $payroll->holdPayslip(
            $om, $this->payslip($run, $workers['C']), true);
        $this->assertSame('approved', $run->fresh()->status);
        $this->assertNotNull($run->fresh()->approved_by);

        // A adjust hole run draft, B-o draft (approved thakbe
        // na), held C held-i, approved_by/at faka.
        $payroll->adjustPayslip(
            $om, $this->payslip($run, $workers['A']),
            'bonus', 100, 'Bonus V177');
        $fresh = $run->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertNull($fresh->approved_by);
        $this->assertNull($fresh->approved_at);
        $this->assertSame('draft', $this->payslip($run, $workers['A'])->status);
        $this->assertSame('draft', $this->payslip($run, $workers['B'])->status);
        $this->assertSame('held', $this->payslip($run, $workers['C'])->status);
    }
}
