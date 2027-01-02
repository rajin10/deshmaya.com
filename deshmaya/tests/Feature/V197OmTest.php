<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\ApprovalRequest;
use App\Models\ConversationParticipant;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\Payment;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ActionCentreService;
use App\Services\ApprovalService;
use App\Services\ConversationService;
use App\Services\PaymentService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** V197 OM: blank payment/approval/intake, read clamp, negative payment. */
class V197OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'password' => Hash::make('secret-password'),
        ]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function payment(User $om, array $data = []): Payment
    {
        return Payment::create(array_merge([
            'type' => 'supplier', 'direction' => 'out',
            'party_name' => 'Party V197', 'amount' => 1000,
            'currency' => 'BDT', 'method' => 'bank',
            'status' => 'pending', 'created_by' => $om->id,
        ], $data));
    }

    public function test_v197_blank_status_payment_is_pending(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Pay V197');
        $payments = app(PaymentService::class);
        $rows = collect(range(1, 4))->map(fn ($i) => $this->payment($om, [
            'party_name' => 'Blank '.$i.' V197',
            'due_at' => now()->subDays(5 - $i),
        ]));
        $released = $this->payment($om, [
            'party_name' => 'Released V197', 'status' => 'released',
        ]);
        DB::table('payments')->whereIn('id', $rows->pluck('id'))
            ->update(['status' => '']);

        // Blank = pending — due list/count/total, list e open age.
        $this->assertSame(4, $payments->dueCount());
        $this->assertSame($rows->pluck('id')->all(),
            $payments->dueList()->pluck('id')->all());
        $totals = $payments->totals();
        $this->assertSame('4000.00', $totals['due_total']);
        $this->assertSame(4, $totals['due_count']);
        $listIds = $payments->listFor($om)->pluck('id')->all();
        $this->assertLessThan(array_search($released->id, $listIds),
            array_search($rows[0]->id, $listIds));

        // Approve/release/hold/cancel — chartai blank theke cholbe.
        $this->assertSame('approved',
            $payments->transition($om, $rows[0]->fresh(), 'approve')->status);
        $this->assertSame('released', $payments->transition(
            $om, $rows[1]->fresh(), 'release', 'secret-password')->status);
        $this->assertSame('held',
            $payments->transition($om, $rows[2]->fresh(), 'hold')->status);
        $this->assertSame('cancelled',
            $payments->transition($om, $rows[3]->fresh(), 'cancel')->status);
    }

    public function test_v197_mark_read_clamps_and_heals_future_cursor(): void
    {
        $a = $this->staff(StaffRole::Social, 'Sender V197');
        $b = $this->staff(StaffRole::Creative, 'Reader V197');
        $conversations = app(ConversationService::class);
        $thread = $conversations->directBetween($a, $b);
        $conversations->send($a, $thread, 'First V197');
        $second = $conversations->send($a, $thread, 'Second V197');

        // Legacy future cursor: sob message chirodin read dekhaito.
        DB::table('conversation_participants')
            ->where('conversation_id', $thread->id)
            ->where('user_id', $b->id)
            ->update([
                'last_read_at' => now()->addDays(7),
                'last_read_message_id' => $second->id + 9999,
            ]);

        // Future target/id clamp hobe, stored future cursor heal hobe.
        $conversations->markRead($b, $thread,
            now()->addDays(30), $second->id + 9999);
        $row = ConversationParticipant::query()
            ->where('conversation_id', $thread->id)
            ->where('user_id', $b->id)->first();
        $this->assertSame($second->id, (int) $row->last_read_message_id);
        $this->assertTrue($row->last_read_at->lte(now()->addSecond()));
        $this->assertSame(0, $conversations->unreadFor($b, $thread->fresh()));

        $conversations->send($a, $thread, 'Third V197');
        $this->assertSame(1, $conversations->unreadFor($b, $thread->fresh()));
        $this->assertSame(1, $conversations->unreadCount($b));
    }

    public function test_v197_blank_status_approval_is_pending(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Appr V197');
        $worker = $this->staff(StaffRole::Creative, 'Worker Appr V197');
        $service = app(ApprovalService::class);
        $centre = app(ActionCentreService::class);

        // Generic blank approval queue/count/centre e, decide o hobe.
        $approval = ApprovalRequest::create([
            'type' => 'other', 'title' => 'Blank approval V197',
            'requester_id' => $worker->id, 'status' => 'pending',
        ]);
        DB::table('approval_requests')->where('id', $approval->id)
            ->update(['status' => '']);
        $this->assertContains($approval->id,
            $service->pending()->pluck('id')->all());
        $this->assertSame(1, $service->pendingCount());
        $omCentre = $centre->forUser($om);
        $this->assertSame(1, $omCentre['counts']['approval'] ?? 0);
        $this->assertNotNull($omCentre['items']->firstWhere(
            'entity', 'approval-'.$approval->id));
        $ownCentre = $centre->forUser($worker);
        $this->assertSame(1, $ownCentre['counts']['approval'] ?? 0);
        $this->assertNotNull($ownCentre['items']->firstWhere(
            'entity', 'approval-'.$approval->id));
        $this->assertSame('approved',
            $service->decide($om, $approval->fresh(), 'approved')->status);

        // Dedupe: blank pending twin thakle notun approval na.
        $first = $service->request($worker, 'other', 'Dedupe V197',
            ['amount' => 10]);
        DB::table('approval_requests')->where('id', $first->id)
            ->update(['status' => '']);
        $again = $service->request($worker, 'other', 'Dedupe V197',
            ['amount' => 10]);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, ApprovalRequest::where(
            'title', 'Dedupe V197')->count());

        // Leave blank = pending: overlap atkabe, blank mirror
        // diye decideLeave delegate kore duitai sync hobe.
        $from = now('Asia/Dhaka')->addDays(10)->toDateString();
        $to = now('Asia/Dhaka')->addDays(11)->toDateString();
        $leave = $service->requestLeave($worker, [
            'from_date' => $from, 'to_date' => $to,
            'type' => 'casual', 'reason' => 'Leave V197',
        ]);
        DB::table('leave_requests')->where('id', $leave->id)
            ->update(['status' => '']);
        DB::table('approval_requests')
            ->where('requester_id', $worker->id)
            ->where('type', 'leave')->update(['status' => '']);
        try {
            $service->requestLeave($worker, [
                'from_date' => $from, 'to_date' => $to,
                'type' => 'casual', 'reason' => 'Again V197',
            ]);
            $this->fail('Blank leave overlap atkabe.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already', $e->getMessage());
        }
        $this->assertSame('approved',
            $service->decideLeave($om, $leave->fresh(), 'approved')->status);
        $this->assertSame('approved', ApprovalRequest::where(
            'requester_id', $worker->id)->where('type', 'leave')
            ->first()->status);

        // OT blank = pending: duplicate atkabe, blank mirror sync.
        $workDate = now('Asia/Dhaka')->subDay()->toDateString();
        $overtime = $service->requestOvertime($worker, [
            'work_date' => $workDate, 'minutes' => 60,
            'reason' => 'OT V197',
        ]);
        DB::table('overtime_requests')->where('id', $overtime->id)
            ->update(['status' => '']);
        DB::table('approval_requests')
            ->where('requester_id', $worker->id)
            ->where('type', 'overtime')->update(['status' => '']);
        try {
            $service->requestOvertime($worker, [
                'work_date' => $workDate, 'minutes' => 30,
                'reason' => 'Again V197',
            ]);
            $this->fail('Blank OT duplicate atkabe.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already', $e->getMessage());
        }
        $this->assertSame('approved', $service->decideOvertime(
            $om, $overtime->fresh(), 'approved')->status);
        $this->assertSame('approved', ApprovalRequest::where(
            'requester_id', $worker->id)->where('type', 'overtime')
            ->first()->status);

        // Mirror chara blank leave/OT direct decide (assertDecidable),
        // ar blank leave oi din er OT request o atkabe.
        $directDate = now('Asia/Dhaka')->addDays(20)->toDateString();
        $directLeave = LeaveRequest::create([
            'user_id' => $worker->id, 'type' => 'casual',
            'from_date' => $directDate, 'to_date' => $directDate,
            'reason' => 'Direct V197', 'status' => 'pending',
        ]);
        DB::table('leave_requests')->where('id', $directLeave->id)
            ->update(['status' => '']);
        try {
            $service->requestOvertime($worker, [
                'work_date' => $directDate, 'minutes' => 60,
                'reason' => 'Blocked V197',
            ]);
            $this->fail('Blank leave din e OT atkabe.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Leave', $e->getMessage());
        }
        $this->assertSame('rejected', $service->decideLeave(
            $om, $directLeave->fresh(), 'rejected', 'No V197')->status);

        $directOt = OvertimeRequest::create([
            'user_id' => $worker->id,
            'work_date' => now('Asia/Dhaka')->subDays(2)->toDateString(),
            'minutes' => 45, 'reason' => 'Direct OT V197',
            'status' => 'pending',
        ]);
        DB::table('overtime_requests')->where('id', $directOt->id)
            ->update(['status' => '']);
        $this->assertSame('rejected', $service->decideOvertime(
            $om, $directOt->fresh(), 'rejected', 'No V197')->status);
    }

    public function test_v197_blank_status_intake_is_new(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Intake V197');
        $worker = $this->staff(StaffRole::Creative, 'Worker Intake V197');
        $item = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'Blank intake V197',
            'status' => 'new', 'priority' => 'normal',
            'created_by' => $om->id,
        ]);
        DB::table('work_intake_items')->where('id', $item->id)
            ->update(['status' => '']);

        // Blank = new: count, source list, Action Centre sob jaygay.
        $tasks = app(TaskService::class);
        $this->assertSame(1, $tasks->counts()['intake_open']);
        $group = $tasks->intakeBySource()->first();
        $this->assertNotNull($group);
        $this->assertSame(1, $group['count']);
        $this->assertContains($item->id, $group['items']->pluck('id')->all());
        $centre = app(ActionCentreService::class)->forUser($om);
        $this->assertSame(1, $centre['counts']['intake'] ?? 0);
        $row = $centre['items']->firstWhere('entity', 'intake-'.$item->id);
        $this->assertNotNull($row);
        $this->assertStringStartsWith('New intake:', $row['title']);

        // Assign gate eo blank open — task bane, intake assigned.
        $task = $tasks->assign($om, [
            'title' => 'Blank intake task V197',
            'assigned_to' => $worker->id,
            'intake_item_id' => $item->id,
        ], [[
            'type' => 'source_link', 'title' => 'Intake V197',
            'note' => 'Blank intake V197', 'is_required' => true,
        ]]);
        $this->assertSame($item->id, $task->intake_item_id);
        $this->assertSame('assigned', $item->fresh()->status);
    }

    public function test_v197_negative_legacy_payment_clamped_and_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Neg V197');
        $payments = app(PaymentService::class);
        $this->payment($om, ['amount' => 1000]);
        $negative = $this->payment($om, ['amount' => -500]);
        $this->payment($om, ['direction' => 'in', 'amount' => 2000]);
        $this->payment($om, ['direction' => 'in', 'amount' => -300]);
        $this->payment($om, ['status' => 'released', 'amount' => 4000]);
        $this->payment($om, ['status' => 'released', 'amount' => -1000]);
        $this->payment($om, [
            'status' => 'released', 'direction' => 'in', 'amount' => 6000,
        ]);
        $this->payment($om, [
            'status' => 'released', 'direction' => 'in', 'amount' => -2000,
        ]);

        // Per-row clamp: negative onno total komate parbe na.
        $totals = $payments->totals();
        $this->assertSame('1000.00', $totals['due_total']);
        $this->assertSame(2, $totals['due_count']);
        $this->assertSame('2000.00', $totals['due_in_total']);
        $this->assertSame(2, $totals['due_in_count']);
        $this->assertSame('4000.00', $totals['out_released']);
        $this->assertSame('6000.00', $totals['in_released']);

        // Approve/release blocked, hold/cancel diye cleanup hobe.
        foreach (['approve', 'release'] as $action) {
            try {
                $payments->transition($om, $negative->fresh(), $action,
                    'secret-password');
                $this->fail('Negative payment '.$action.' atkabe.');
            } catch (\DomainException $e) {
                $this->assertStringContainsString(
                    'more than zero', $e->getMessage());
            }
        }
        $this->assertSame('pending', $negative->fresh()->status);
        $this->assertSame('held',
            $payments->transition($om, $negative->fresh(), 'hold')->status);

        $zero = $this->payment($om, ['amount' => 0]);
        try {
            $payments->transition($om, $zero->fresh(), 'approve');
            $this->fail('Zero payment approve atkabe.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'more than zero', $e->getMessage());
        }
        $this->assertSame('cancelled',
            $payments->transition($om, $zero->fresh(), 'cancel')->status);
    }
}
