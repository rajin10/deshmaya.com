<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\AttendanceSession;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V191 Sales: NBSP closed oracle, target/weekly, task, attendance, shipment. */
class V191SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(User $owner, string $status, string $email,
        array $extra = []): QuoteRequest
    {
        $quote = QuoteRequest::create(array_merge([
            'name' => 'Buyer V191', 'company' => 'Imports V191',
            'email' => $email, 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $owner->id,
        ], $extra));
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => $status]);

        return $quote->fresh();
    }

    public function test_v191_nbsp_closed_quote_secret_search_oracle_closed(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Oracle V191');
        $closed = $this->quote($sales, "\u{00A0}closed\u{200B}",
            'oracle191@example.com', ['note' => 'SecretToken191']);
        $open = $this->quote($sales, 'new', 'open191@example.com',
            ['note' => 'SecretToken191']);

        $this->actingAs($sales);
        request()->query->replace(['q' => 'SecretToken191']);
        $page = new SalesQuotes;
        $page->mount();
        $ids = array_column($page->quotes, 'id');
        $this->assertNotContains($closed->id, $ids);
        $this->assertContains($open->id, $ids);
    }

    public function test_v191_nbsp_target_and_weekly_quote_counts(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Target V191');
        $closed = $this->quote($sales, "\u{00A0}Closed\u{200B}",
            'target191@example.com');
        DB::table('quote_requests')->where('id', $closed->id)
            ->update(['closed_at' => now()]);
        $this->quote($sales, "\u{00A0}quoted", 'quoted191@example.com');

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(1, $page->target['closed']);
        $this->assertSame(1, $page->target['quoted']);
        $this->assertSame(1, $page->weekly['quotes_closed']);
    }

    public function test_v191_nbsp_task_done_waiting_counts(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Task V191');
        $done = Task::create([
            'title' => 'Done V191', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'approved',
            'completed_at' => now(),
        ]);
        DB::table('tasks')->where('id', $done->id)
            ->update(['status' => "\u{00A0}approved\u{00A0}"]);
        $waiting = Task::create([
            'title' => 'Waiting V191', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'submitted',
        ]);
        DB::table('tasks')->where('id', $waiting->id)
            ->update(['status' => "qa\u{00A0}review"]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(1, $page->weekly['tasks_done']);
        $this->assertSame(1, $page->scorecard['done_total']);
        $this->assertSame(1, $page->scorecard['waiting']);
        $this->assertSame(1, $page->calendarTotal);
    }

    public function test_v191_nbsp_attendance_weekly_days(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Att V191');
        foreach (["half\u{00A0}day", "\u{00A0}late\u{200B}"] as $i => $status) {
            $row = AttendanceSession::create([
                'user_id' => $sales->id,
                'work_date' => now('Asia/Dhaka')->subDays($i)->toDateString(),
                'status' => 'present',
            ]);
            DB::table('attendance_sessions')->where('id', $row->id)
                ->update(['status' => $status]);
        }

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(2, $page->weekly['attendance_days']);
    }

    public function test_v191_nbsp_shipment_delivered_order_and_held_reason(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Ship V191');
        $delivered = Shipment::create([
            'product' => 'Delivered V191', 'product_name' => 'Delivered V191',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
            'created_by' => $sales->id,
        ]);
        DB::table('shipments')->where('id', $delivered->id)
            ->update(['status' => "\u{00A0}delivered\u{200B}"]);
        $active = Shipment::create([
            'product' => 'Active V191', 'product_name' => 'Active V191',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(9)->toDateString(),
            'created_by' => $sales->id,
        ]);
        $held = Shipment::create([
            'product' => 'Held V191', 'product_name' => 'Held V191',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'held',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            'created_by' => $sales->id,
        ]);
        DB::table('shipments')->where('id', $held->id)
            ->update(['status' => "\u{00A0}held\u{00A0}"]);
        $check = QualityCheck::create([
            'shipment_id' => $held->id, 'product' => 'Held V191',
            'grade' => 'A', 'note' => 'Cold chain check V191',
            'decision' => 'hold', 'checked_by' => $sales->id,
        ]);
        DB::table('quality_checks')->where('id', $check->id)
            ->update(['decision' => "\u{00A0}hold"]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $ids = array_column($page->shipments, 'id');
        $this->assertSame($delivered->id, end($ids));
        $this->assertLessThan(array_search($delivered->id, $ids, true),
            array_search($active->id, $ids, true));
        $heldRow = collect($page->shipments)->firstWhere('id', $held->id);
        $this->assertSame('Cold chain check V191', $heldRow['hold_reason']);
    }
}
