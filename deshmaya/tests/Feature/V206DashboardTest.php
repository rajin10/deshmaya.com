<?php

namespace Tests\Feature;

use App\Models\ApprovalRequest;
use App\Models\Payment;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ApprovalService;
use App\Services\PaymentService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V206: baki SQL status/type compare punctuation fold (sqlStatusKey). */
class V206DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_v206_approval_pending_semicolon_counts(): void
    {
        $user = User::factory()->create();
        $row = ApprovalRequest::create([
            'type' => 'other', 'title' => 'V206 approval',
            'requester_id' => $user->id, 'status' => 'pending',
        ]);
        DB::table('approval_requests')->where('id', $row->id)
            ->update(['status' => 'pending;']);

        $this->assertSame(1, app(ApprovalService::class)->pendingCount());
        $this->assertCount(1, app(ApprovalService::class)->pending());
    }

    public function test_v206_payment_released_direction_punctuation_totals(): void
    {
        $user = User::factory()->create();
        $row = Payment::create([
            'type' => 'other', 'direction' => 'in', 'party_name' => 'V206',
            'amount' => '100.00', 'currency' => 'BDT', 'status' => 'released',
            'created_by' => $user->id,
        ]);
        DB::table('payments')->where('id', $row->id)
            ->update(['status' => 'released;', 'direction' => 'in;']);

        $totals = app(PaymentService::class)->totals();
        $this->assertSame('100.00', $totals['in_released']);
    }

    public function test_v206_payment_due_question_status_counts(): void
    {
        $user = User::factory()->create();
        $row = Payment::create([
            'type' => 'other', 'direction' => 'out', 'party_name' => 'V206 due',
            'amount' => '50.00', 'currency' => 'BDT', 'status' => 'pending',
            'created_by' => $user->id,
        ]);
        DB::table('payments')->where('id', $row->id)
            ->update(['status' => 'pending?']);

        $this->assertSame(1, app(PaymentService::class)->dueCount());
    }

    public function test_v206_quote_new_semicolon_syncs_to_intake(): void
    {
        $quote = QuoteRequest::create([
            'name' => 'V206 Buyer', 'email' => 'v206@example.com',
            'product_name' => 'Mango', 'country' => 'United Kingdom',
            'status' => QuoteRequest::STATUS_NEW,
        ]);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => 'new;']);

        $created = app(TaskService::class)->syncWebsiteIntake();
        $this->assertSame(1, $created);
        $this->assertSame(1, WorkIntakeItem::where('linked_id', $quote->id)->count());
    }

    public function test_v206_intake_new_semicolon_action_centre_counts(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => \App\Enums\StaffRole::OperationManager,
            'is_active' => true])->save();
        $item = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'V206 intake', 'status' => 'new',
            'created_by' => $user->id,
        ]);
        DB::table('work_intake_items')->where('id', $item->id)
            ->update(['status' => 'new;']);

        $counts = app(\App\Services\ActionCentreService::class)->countsFor($user);
        $this->assertGreaterThanOrEqual(1, (int) ($counts['intake'] ?? 0));
    }
}
