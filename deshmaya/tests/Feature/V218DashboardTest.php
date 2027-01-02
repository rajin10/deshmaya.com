<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\Conversation;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\ConversationService;
use App\Services\ReportService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V218: blank-status OM report/current-task gap, dedupe
 *  limit-5 twin, greeting cross-user OR + legacy-name edit,
 *  message-edit oracle, bracket/thin-space status lock. */
class V218DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v218_blank_intake_counts_open_in_reports(): void
    {
        $item = WorkIntakeItem::create([
            'source' => 'manual', 'title' => 'Blank intake V218',
            'priority' => 'normal', 'status' => 'new',
        ]);
        // Legacy blank status = new/open sob jaygay, Reports
        // intake_open e gonchilo na — queue er sathe milto na.
        DB::table('work_intake_items')->where('id', $item->id)
            ->update(['status' => '']);

        $report = app(ReportService::class)->intake(
            now()->subDay(), now()->addDay());
        $this->assertSame(1, $report['intake_open']);
    }

    public function test_v218_blank_task_is_current_task(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V218');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker V218');
        $task = Task::create([
            'title' => 'Blank task V218', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new',
        ]);
        // Blank status open (OPEN_STATUSES e '' ache) kintu
        // Overview current-task e worker idle dekhato.
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => '']);

        $current = app(TaskService::class)->currentTaskByUser();
        $this->assertSame($task->id, $current[$worker->id]->id ?? null);
    }

    public function test_v218_broadcast_retry_beyond_five_no_duplicate(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager BC V218');
        $this->staff(StaffRole::SalesManager, 'Staff BC V218');

        // Ek-i title e 6 ta alada broadcast, tarpor prothom
        // tar retry — dedupe sudhu latest 5 dekhto bole
        // original baire pore duplicate announcement jeto.
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'A'] as $body) {
            $this->actingAs($om)->post(route('conversations.broadcast'), [
                'audience' => 'all', 'title' => 'Notice V218',
                'body' => 'Body '.$body.' V218',
            ])->assertSessionHas('conversation_status');
        }
        $this->assertSame(6, Conversation::where('type', 'broadcast')->count());
    }

    public function test_v218_greeting_other_user_blank_type_no_block(): void
    {
        $a = $this->staff(StaffRole::SalesManager, 'Sales A V218');
        $b = $this->staff(StaffRole::SalesManager, 'Sales B V218');
        $date = now('Asia/Dhaka')->addDays(10)->toDateString();
        $reminder = GreetingReminder::create([
            'user_id' => $a->id, 'name' => 'Buyer X V218',
            'type' => 'greeting', 'remind_on' => $date, 'note' => 'Hello',
        ]);
        // Legacy blank type — duplicate query er OR user
        // scope er baire chole jeto (AND/OR precedence),
        // onner reminder B er save atke dito.
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['type' => '']);

        $this->actingAs($b)->post(route('greeting-reminders.store'), [
            'name' => 'Buyer X V218', 'type' => 'greeting',
            'remind_on' => $date, 'note' => 'Hello',
        ])->assertSessionHas('sales_status');
        $this->assertSame(2, GreetingReminder::count());
    }

    public function test_v218_message_edit_no_existence_oracle(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Msg V218');
        $a = $this->staff(StaffRole::SalesManager, 'Sales Msg A V218');
        $b = $this->staff(StaffRole::SalesManager, 'Sales Msg B V218');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($a, $om);
        $message = $service->send($a, $direct, 'Private V218');

        // Onner private message id ar na-thaka id — alada
        // error dile id ache kina guess kora jeto.
        $existing = $this->actingAs($b)->post(
            route('messages.update', $message->id), ['body' => 'x'])
            ->getSession()->get('conversation_error');
        $missing = $this->post(
            route('messages.update', 999999), ['body' => 'x'])
            ->getSession()->get('conversation_error');
        $this->assertSame($missing, $existing);
        $this->assertSame('Private V218', $message->fresh()->body);
    }

    public function test_v218_greeting_legacy_contact_name_note_edit(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V218');
        $date = now('Asia/Dhaka')->addDays(10)->toDateString();
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer V218',
            'type' => 'greeting', 'remind_on' => $date, 'note' => 'Old',
        ]);
        // Legacy naam e phone — naam na bodle note edit o
        // atke jeto, user notun kichu lekheni.
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['name' => 'Buyer 01712345678']);

        $this->actingAs($sales)->post(
            route('greeting-reminders.update', $reminder->id), [
                'name' => 'Buyer 01712345678', 'type' => 'greeting',
                'remind_on' => $date, 'note' => 'New note V218',
            ])->assertSessionHas('sales_status');
        $this->assertSame('New note V218', $reminder->fresh()->note);
    }

    public function test_v218_bracket_held_shipment_tick_locked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V218');
        $shipment = Shipment::create([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'held',
            'created_by' => $quality->id,
        ]);
        // CSV/import bracket shoho status '(held)' unknown
        // hoye quality hold faki dito — tick cholto.
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => '(held)']);

        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment), [
                'kind' => 'document', 'item_key' => 'invoice',
                'is_done' => 1,
            ])->assertSessionHas('quality_error');
        $this->assertSame(0, ShipmentCheck::count());
    }

    public function test_v218_quoted_closed_quote_bd_assign_locked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V218');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales BD V218');
        $other = $this->staff(StaffRole::SalesManager, 'Other BD V218');
        $quote = QuoteRequest::create([
            'name' => 'Closed Buyer V218',
            'email' => 'closed218@example.com', 'country' => 'Canada',
            'status' => 'closed', 'assigned_to' => $sales->id,
        ]);
        // Quote shoho status '"closed"' closed dhora hoto
        // na — BD closed enquiry reassign korte parto.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => '"closed"']);

        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $other->id,
        ])->assertSessionHas('bd_error', fn ($e) => str_contains($e, 'Closed'));
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
    }

    public function test_v218_thin_space_closed_quote_no_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer V218');
        $quote = QuoteRequest::create([
            'name' => 'Secret Buyer V218', 'company' => 'Acme V218',
            'email' => 'secret218@example.com', 'country' => 'Canada',
            'status' => 'closed', 'assigned_to' => null,
        ]);
        // Thin-space shoho 'closed' PHP te closed, SQL e
        // open — unowned closed quote search oracle khulto,
        // count eo new hoto.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => "closed\u{2009}"]);

        $this->actingAs($viewer);
        request()->query->replace(['q' => 'Secret Buyer']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(0, $page->quotes);
        $this->assertSame(1, $page->counts['closed'] ?? 0);
    }
}
