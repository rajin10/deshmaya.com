<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Category;
use App\Models\GreetingReminder;
use App\Models\Message;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Sales points 58/59/62/63/67/72/78/84-89/93-100. */
class SalesImprovementsTest extends TestCase
{
    use RefreshDatabase;

    protected function staffUser(StaffRole $role, string $name = 'Staff'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer One', 'company' => 'Fresh Imports',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_quote_owner_note_amount_and_follow_up_due_list(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $bd = $this->staffUser(StaffRole::BusinessDevelopment, 'Bd One');
        $quote = $this->quote();

        $this->actingAs($bd)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
        ])->assertSessionHas('quote_error');
        $this->assertNull($quote->fresh()->assigned_to);

        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
        $this->assertDatabaseHas('audit_logs', ['action' => 'quote.assigned']);

        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Buyer wants weekly supply',
            'amount' => '1250.50', 'currency' => 'USD',
            'follow_up_at' => now('Asia/Dhaka')->toDateString(),
        ])->assertSessionHas('quote_status');
        $fresh = $quote->fresh();
        $this->assertSame('Buyer wants weekly supply', $fresh->note);
        $this->assertSame('1250.50', (string) $fresh->amount);
        $this->assertSame('USD', $fresh->currency);

        $this->get('/sales/quotes')->assertOk()
            ->assertSee('Follow-up due')->assertSee('Today')
            ->assertSee('Owner: Sales One')
            ->assertSee('USD 1,250.50')
            ->assertSee('Reply template')
            ->assertSee('add your price', false);
    }

    public function test_sales_can_create_simple_task_for_a_person(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $other = $this->staffUser(StaffRole::ContentLead, 'Content One');

        $this->actingAs($sales)->get('/sales')->assertOk()
            ->assertSee('New task')->assertSee('Content One');

        $this->post(route('tasks.quick'), [
            'title' => 'Call the buyer', 'assigned_to' => $other->id,
        ])->assertSessionHas('task_status');

        $this->assertDatabaseHas('tasks', [
            'title' => 'Call the buyer',
            'assigned_to' => $other->id,
            'assigned_by' => $sales->id,
            'status' => 'new',
        ]);
    }

    public function test_photo_proof_submit_and_validation(): void
    {
        Storage::fake('public');
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $task = Task::create([
            'title' => 'Pack sample', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);

        $this->actingAs($sales)->post(route('tasks.submit-proof', $task->id), [
            'proof_photo' => UploadedFile::fake()->create('note.txt', 10, 'text/plain'),
        ])->assertSessionHasErrors('proof_photo');
        $this->assertSame('in_progress', $task->fresh()->status);

        $this->post(route('tasks.submit-proof', $task->id), [
            'proof_photo' => UploadedFile::fake()->image('proof.jpg', 100, 100),
        ])->assertSessionHas('task_status');

        $fresh = $task->fresh();
        $this->assertSame('submitted', $fresh->status);
        $this->assertSame('photo', $fresh->proof_type);
        $this->assertStringContainsString('task-proofs/', (string) $fresh->proof_url);
    }

    public function test_own_message_edit_delete_only_and_inbox_single_picker(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $om = $this->staffUser(StaffRole::OperationManager, 'Manager One');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($sales, $om);
        $mine = $service->send($sales, $direct, 'Hello buyer update');
        $theirs = $service->send($om, $direct, 'Manager note');

        // One picker only: people strip stays, select picker is gone.
        $this->actingAs($sales)->get('/sales/inbox?conversation='.$direct->id)
            ->assertOk()->assertSee('Record voice')
            ->assertDontSee('Open 1:1')
            ->assertDontSee('Message an employee');

        // OM cannot edit or delete another person's message.
        $this->actingAs($om)->post(route('messages.update', $mine->id), [
            'body' => 'Changed by manager',
        ])->assertSessionHas('conversation_error');
        $this->assertSame('Hello buyer update', $mine->fresh()->body);
        $this->post(route('messages.delete', $mine->id))
            ->assertSessionHas('conversation_error');
        $this->assertNotNull(Message::find($mine->id));

        // Owner can edit, then soft-delete.
        $this->actingAs($sales)->post(route('messages.update', $mine->id), [
            'body' => 'Hello buyer update, corrected',
        ])->assertSessionHas('conversation_status');
        $this->assertSame('Hello buyer update, corrected', $mine->fresh()->body);
        $this->assertNotNull($mine->fresh()->edited_at);

        $this->post(route('messages.delete', $theirs->id))
            ->assertSessionHas('conversation_error');
        $this->post(route('messages.delete', $mine->id))
            ->assertSessionHas('conversation_status');
        $this->assertNull(Message::find($mine->id));
        $this->assertNotNull(Message::withTrashed()->find($mine->id)->deleted_at);
    }

    public function test_my_payslip_shows_only_own_approved_slips(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $other = $this->staffUser(StaffRole::ContentLead, 'Content One');
        $run = PayrollRun::create(['month' => '2026-12', 'status' => 'released']);
        Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $sales->id,
            'basic' => 30000, 'net' => 31500, 'status' => 'released',
        ]);
        Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $other->id,
            'basic' => 99000, 'net' => 99999, 'status' => 'released',
        ]);
        $draftRun = PayrollRun::create(['month' => '2027-01', 'status' => 'draft']);
        Payslip::create([
            'payroll_run_id' => $draftRun->id, 'user_id' => $sales->id,
            'basic' => 11111, 'net' => 11111, 'status' => 'draft',
        ]);

        $this->actingAs($sales)->get('/sales/my-payslip')->assertOk()
            ->assertSee('31,500.00')
            ->assertDontSee('99,999.00')
            ->assertDontSee('11,111.00');
    }

    public function test_target_progress_weekly_calendar_and_scorecard(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $this->quote(['assigned_to' => $sales->id, 'status' => 'closed']);
        Task::create([
            'title' => 'Deadline task', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'normal',
            'due_at' => now('Asia/Dhaka')->addDay(),
        ]);
        Task::create([
            'title' => 'Done task', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'approved',
            'priority' => 'normal', 'completed_at' => now(),
            'due_at' => now()->addDay(),
        ]);

        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => 2,
        ])->assertSessionHas('sales_status');

        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('My target')->assertSee('50%')
            ->assertSee('My last 7 days')
            ->assertSee('My scorecard')->assertSee('On time')
            ->assertSee('Deadlines')->assertSee('Deadline task');
    }

    public function test_price_list_stock_price_note_and_shipment_view(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $om = $this->staffUser(StaffRole::OperationManager, 'Manager One');
        $category = Category::create(['name' => 'Vegetables']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Green chilli',
            'is_active' => true,
        ]);
        $this->assertSame('unknown', $product->fresh()->stock_status);

        // Sales cannot create shipments; OM can. Sales page only reads.
        $this->actingAs($sales)->post(route('shipments.store'), [
            'product' => 'Green chilli', 'country' => 'United Kingdom',
            'status' => 'shipped',
        ])->assertSessionHas('sales_error');
        $this->assertDatabaseCount('shipments', 0);

        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Green chilli', 'country' => 'United Kingdom',
            'status' => 'shipped', 'eta' => now()->addDays(5)->toDateString(),
        ])->assertSessionHas('sales_status');

        $this->actingAs($sales)->post(route('products.stock-status', $product->id), [
            'stock_status' => 'available',
        ])->assertSessionHas('sales_status');
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id,
            'note' => 'Price up this week, confirm before quoting',
        ])->assertSessionHas('sales_status');

        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('Price on request')
            ->assertSee('Stock: Available')
            ->assertSee('New price note')
            ->assertSee('Price up this week')
            ->assertSee('Shipments')->assertSee('Shipped')
            ->assertSee('United Kingdom');
        $this->assertSame(1, Shipment::count());
    }

    public function test_greeting_reminders_are_own_only(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $other = $this->staffUser(StaffRole::ContentLead, 'Content One');

        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Fresh Imports buyer',
            'remind_on' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'type' => 'new_year',
        ])->assertSessionHas('sales_status');

        $reminder = GreetingReminder::firstOrFail();
        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('Buyer greetings')
            ->assertSee('Due soon')
            ->assertSee('Fresh Imports buyer');

        $this->actingAs($other)->post(
            route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_error');
        $this->assertDatabaseCount('greeting_reminders', 1);

        $this->actingAs($sales)->post(
            route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_status');
        $this->assertDatabaseCount('greeting_reminders', 0);
    }

    public function test_v92_duplicate_greeting_reminder_rejected(): void
    {
        // V92: double submit e ek-i reminder duibar save hoto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $other = $this->staffUser(StaffRole::SalesManager, 'Sales Two');
        $date = now('Asia/Dhaka')->addDays(5)->toDateString();

        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Fresh Imports buyer', 'remind_on' => $date,
            'type' => 'new_year',
        ])->assertSessionHas('sales_status');
        // Case/space alada holeo duplicate.
        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => '  fresh   imports BUYER ', 'remind_on' => $date,
            'type' => 'new_year',
        ])->assertSessionHas('sales_error', 'This reminder is already saved.');
        $this->assertDatabaseCount('greeting_reminders', 1);
        // Onno date / onno manush parbe.
        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Fresh Imports buyer',
            'remind_on' => now('Asia/Dhaka')->addDays(6)->toDateString(),
            'type' => 'new_year',
        ])->assertSessionHas('sales_status');
        $this->actingAs($other)->post(route('greeting-reminders.store'), [
            'name' => 'Fresh Imports buyer', 'remind_on' => $date,
            'type' => 'new_year',
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseCount('greeting_reminders', 3);
    }

    public function test_daily_update_offline_draft_script_present(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');

        $this->actingAs($sales)->get('/sales/daily-updates')->assertOk()
            ->assertSee('dm-daily-draft', false)
            ->assertSee('Draft restored from this device');
    }

    public function test_v93_shipment_and_price_note_duplicate_guard(): void
    {
        // V93: double submit e shipment + price note duibar save hoto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $om = $this->staffUser(StaffRole::OperationManager, 'Manager One');
        $category = Category::create(['name' => 'Vegetables']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Green chilli',
            'is_active' => true,
        ]);
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();

        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Green chilli', 'country' => 'United Kingdom',
            'status' => 'shipped', 'eta' => $eta,
        ])->assertSessionHas('sales_status');
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => '  green   CHILLI ', 'country' => 'united kingdom',
            'status' => 'shipped', 'eta' => $eta,
        ])->assertSessionHas('sales_error', 'This shipment is already saved.');
        $this->assertDatabaseCount('shipments', 1);
        // Onno ETA hole alada shipment chole.
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Green chilli', 'country' => 'United Kingdom',
            'status' => 'shipped',
            'eta' => now('Asia/Dhaka')->addDays(12)->toDateString(),
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseCount('shipments', 2);

        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Price up this week',
        ])->assertSessionHas('sales_status');
        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => '  price   UP this week ',
        ])->assertSessionHas('sales_error', 'This price note is already saved.');
        $this->assertDatabaseCount('price_notes', 1);
    }

    public function test_v94_closed_quote_locked_and_system_message_guard(): void
    {
        // V94: closed quote Sales owner/note/status bodlate parto;
        // system message sender nije edit/delete kore history
        // falsify korte parto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $om = $this->staffUser(StaffRole::OperationManager, 'Manager One');
        $quote = $this->quote([
            'status' => 'closed', 'assigned_to' => $sales->id,
            'note' => 'Old note', 'currency' => 'USD',
        ]);

        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $om->id,
        ])->assertSessionHas('quote_error', 'Closed quote is locked; ask OM.');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Changed after close', 'currency' => 'USD',
        ])->assertSessionHas('quote_error', 'Closed quote is locked; ask OM.');
        $this->assertSame('Old note', $quote->fresh()->note);

        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_error', 'Closed quote is locked; ask OM.');
        $this->assertSame('closed', $quote->fresh()->status);

        // OM closed quote bodlate pare (legit path).
        $this->actingAs($om)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $om->id,
        ])->assertSessionHas('quote_status');
        $this->actingAs($om)->post(route('quotes.details', $quote->id), [
            'note' => 'OM correction', 'currency' => 'USD',
        ])->assertSessionHas('quote_status');
        $this->actingAs($om)->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');
        $this->assertSame('reviewing', $quote->fresh()->status);

        // Open quote Sales close korte pare (legit path).
        // V100 owner guard: OM reopen er pore owner OM, tai age
        // OM Sales ke firiye dey, tarpor Sales nijer quote close.
        $this->actingAs($om)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
        ])->assertSessionHas('quote_status');
        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');
        $this->assertSame('closed', $quote->fresh()->status);

        // System message: sender nijeo edit/delete parbe na.
        $service = app(ConversationService::class);
        $direct = $service->directBetween($sales, $om);
        $system = Message::create([
            'conversation_id' => $direct->id, 'sender_id' => $sales->id,
            'body' => 'Task assigned to Sales One by Manager One.',
            'type' => 'system',
        ]);

        $this->actingAs($sales)->post(route('messages.update', $system->id), [
            'body' => 'Hacked history',
        ])->assertSessionHas('conversation_error',
            'System messages cannot be changed.');
        $this->assertSame('Task assigned to Sales One by Manager One.',
            $system->fresh()->body);

        $this->actingAs($sales)->post(route('messages.delete', $system->id))
            ->assertSessionHas('conversation_error',
                'System messages cannot be changed.');
        $this->assertNotNull(Message::find($system->id));

        // Service level eo badha (OM shoho sob caller).
        try {
            $service->editMessage($om, $system->fresh(), 'Hacked');
            $this->fail('System message must not be editable.');
        } catch (\DomainException $e) {
            $this->assertSame('System messages cannot be changed.',
                $e->getMessage());
        }
        try {
            $service->deleteMessage($om, $system->fresh());
            $this->fail('System message must not be deletable.');
        } catch (\DomainException $e) {
            $this->assertSame('System messages cannot be changed.',
                $e->getMessage());
        }
        $this->assertNotNull(Message::find($system->id));

        // Normal nijer message edit ager motoi chole.
        $mine = $service->send($sales, $direct, 'Normal update');
        $this->actingAs($sales)->post(route('messages.update', $mine->id), [
            'body' => 'Normal update, corrected',
        ])->assertSessionHas('conversation_status');
        $this->assertSame('Normal update, corrected', $mine->fresh()->body);
    }

    public function test_v95_deactivated_sales_blocked_on_direct_post(): void
    {
        // V95: deactivated Sales purono session diye quote assign,
        // status, price note bodlate parto. Ekhon 403.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Ghost Sales');
        $quote = $this->quote();
        $sales->forceFill(['is_active' => false])->save();

        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
        ])->assertForbidden();
        $this->assertNull($quote->fresh()->assigned_to);

        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'closed',
        ])->assertForbidden();
        $this->assertSame('new', $quote->fresh()->status);

        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => 10,
        ])->assertForbidden();
        $this->assertSame(0, \App\Models\SalesTarget::count());

        // Active Sales ager motoi chole.
        $active = $this->staffUser(StaffRole::SalesManager, 'Real Sales');
        $this->actingAs($active)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $active->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($active->id, $quote->fresh()->assigned_to);
    }

    public function test_v96_quote_absent_field_keeps_owner_and_details(): void
    {
        // V96: field na pathale (stale/partial form) owner clear,
        // note/amount/follow-up null hoye jeto. Empty pathale clear.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V96');
        $quote = $this->quote([
            'assigned_to' => $sales->id, 'note' => 'Buyer wants CIF price',
            'amount' => 12500, 'currency' => 'USD',
            'follow_up_at' => '2027-01-05',
        ]);

        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [])
            ->assertSessionHas('quote_error',
                'Owner not changed. Choose an owner first.');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Updated note',
        ])->assertSessionHas('quote_status');
        $fresh = $quote->fresh();
        $this->assertSame('Updated note', $fresh->note);
        $this->assertSame('12500.00', (string) $fresh->amount);
        $this->assertSame('USD', $fresh->currency);
        $this->assertSame('2027-01-05',
            $fresh->follow_up_at?->toDateString());

        // Empty string pathale clear hoy, currency ager tai thake.
        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => '',
        ])->assertSessionHas('quote_status');
        $this->assertNull($quote->fresh()->assigned_to);
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => '', 'amount' => '', 'currency' => '',
            'follow_up_at' => '',
        ])->assertSessionHas('quote_status');
        $fresh = $quote->fresh();
        $this->assertNull($fresh->note);
        $this->assertNull($fresh->amount);
        $this->assertSame('USD', $fresh->currency);
        $this->assertNull($fresh->follow_up_at);
    }

    public function test_v97_owner_currency_task_greeting_price_note_guards(): void
    {
        // V97 Sales: BD owner dead-end, currency-only bodol,
        // quick task duplicate, past greeting, price note window.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $salesTwo = $this->staffUser(StaffRole::SalesManager, 'Sales Two');
        $bd = $this->staffUser(StaffRole::BusinessDevelopment, 'Bd Owner Candidate');
        $quote = $this->quote(['amount' => 12500, 'currency' => 'BDT']);

        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $bd->id,
        ])->assertSessionHas('quote_error', 'Choose Sales or OM as owner.');
        $this->assertNull($quote->fresh()->assigned_to);
        $this->get('/sales/quotes')->assertOk()
            ->assertDontSee('Bd Owner Candidate');

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'currency' => 'USD',
        ])->assertSessionHas('quote_status');
        $this->assertSame('BDT', $quote->fresh()->currency);
        // V102: amount 0 ar cholbe na (gt:0), tai 1 diye check.
        $this->post(route('quotes.details', $quote->id), [
            'amount' => '1', 'currency' => 'USD',
        ])->assertSessionHas('quote_status');
        $this->get('/sales/quotes')->assertOk()->assertSee('USD 1.00');

        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => 'Call the buyer', 'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('task_status');
        $this->post(route('tasks.quick'), [
            'title' => '  call   THE buyer ', 'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('task_error');
        $this->assertSame(1, Task::where('assigned_to', $salesTwo->id)->count());
        Task::where('assigned_to', $salesTwo->id)
            ->update(['status' => 'approved']);
        $this->post(route('tasks.quick'), [
            'title' => 'Call the buyer', 'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('task_status');
        $this->assertSame(2, Task::where('assigned_to', $salesTwo->id)->count());

        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Old buyer',
            'remind_on' => now('Asia/Dhaka')->subDay()->toDateString(),
            'type' => 'new_year',
        ])->assertSessionHasErrors('remind_on');
        $this->assertDatabaseCount('greeting_reminders', 0);

        $category = Category::create(['name' => 'Vegetables']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Green chilli',
            'is_active' => true,
        ]);
        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Price up 5%',
        ])->assertSessionHas('sales_status');
        $this->actingAs($salesTwo)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'price up 5%',
        ])->assertSessionHas('sales_error', 'This price note is already saved.');
        \App\Models\PriceNote::query()->update([
            'created_at' => now()->subDays(2),
        ]);
        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Price up 5%',
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseCount('price_notes', 2);
    }


    public function test_v98_currency_clear_svg_proof_greeting_shipment_window(): void
    {
        // V98 Sales: amount clear e currency bodol na, SVG proof
        // badha, past greeting/delivered shipment window lock na.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $quote = $this->quote(['amount' => 12500, 'currency' => 'BDT']);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'amount' => '', 'currency' => 'USD',
        ])->assertSessionHas('quote_status');
        $this->assertNull($quote->fresh()->amount);
        $this->assertSame('BDT', $quote->fresh()->currency);
        $this->post(route('quotes.details', $quote->id), [
            'amount' => '12500',
        ])->assertSessionHas('quote_status');
        $this->assertSame('BDT', $quote->fresh()->currency);

        $task = Task::create([
            'title' => 'Proof pack', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'accepted',
            'priority' => 'normal',
        ]);
        Storage::fake('public');
        $this->actingAs($sales)->post(route('tasks.submit-proof', $task->id), [
            'proof_photo' => UploadedFile::fake()
                ->create('proof.svg', 10, 'image/svg+xml'),
        ])->assertSessionHasErrors('proof_photo');
        $this->assertSame('accepted', $task->fresh()->status);
        $this->assertSame([], Storage::disk('public')->allFiles());

        for ($i = 1; $i <= 105; $i++) {
            GreetingReminder::create([
                'user_id' => $sales->id, 'name' => 'Past Buyer '.$i,
                'remind_on' => now('Asia/Dhaka')->subDays($i)->toDateString(),
                'type' => 'new_year',
            ]);
        }
        GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Due Buyer',
            'remind_on' => now('Asia/Dhaka')->addDay()->toDateString(),
            'type' => 'new_year',
        ]);
        for ($i = 1; $i <= 55; $i++) {
            Shipment::create([
                'product' => 'Old Ship '.$i, 'country' => 'United Kingdom',
                'status' => 'delivered',
                'eta' => now('Asia/Dhaka')->subDays($i)->toDateString(),
            ]);
        }
        Shipment::create([
            'product' => 'Active Ship', 'country' => 'United Kingdom',
            'status' => 'shipped',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
        ]);

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $this->assertContains('Due Buyer',
            array_column($page->dueGreetings, 'name'));
        $this->assertContains('Active Ship',
            array_column($page->shipments, 'product'));
        $this->assertSame('Active Ship', $page->shipments[0]['product']);
    }

    public function test_v99_whatsapp_country_contact_order_price_note_per_product(): void
    {
        // V99 Sales: foreign number BD hobe na, purono new
        // contact hariye jabe na, product er nijer price note
        // onno product er note e hariye jabe na.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $this->quote(['phone' => '07700 900123', 'company' => 'Uk Local Co']);
        $this->quote(['phone' => '0044 7700 900123', 'company' => 'Uk Intl Co']);
        $this->quote(['phone' => '+44 7700 900124', 'company' => 'Uk Plus Co']);
        $this->quote(['phone' => '01712345678', 'company' => 'Bd Co']);

        $hidden = \App\Models\ContactMessage::create([
            'name' => 'Hidden Buyer', 'company' => 'Hidden Buyer Co',
            'email' => 'hidden@example.com', 'status' => 'new',
            'message' => 'Need chilli',
        ]);
        $hidden->forceFill(['created_at' => now()->subDays(30)])->save();
        for ($i = 1; $i <= 20; $i++) {
            \App\Models\ContactMessage::create([
                'name' => 'Replied '.$i, 'company' => 'Replied Co '.$i,
                'email' => 'replied'.$i.'@example.com', 'status' => 'replied',
                'message' => 'Done',
            ]);
        }

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertDontSee('wa.me/8807700900123', false)
            ->assertSee('wa.me/447700900123', false)
            ->assertSee('wa.me/447700900124', false)
            ->assertSee('wa.me/8801712345678', false)
            ->assertSee('Hidden Buyer Co');

        $category = Category::create(['name' => 'Vegetables']);
        $productA = Product::create([
            'category_id' => $category->id, 'name' => 'Green chilli',
            'is_active' => true,
        ]);
        $productB = Product::create([
            'category_id' => $category->id, 'name' => 'Potato',
            'is_active' => true,
        ]);
        \App\Models\PriceNote::create([
            'product_id' => $productA->id, 'note' => 'Chilli price steady',
            'created_by' => $sales->id,
        ]);
        for ($i = 1; $i <= 21; $i++) {
            \App\Models\PriceNote::create([
                'product_id' => $productB->id, 'note' => 'Potato note '.$i,
                'created_by' => $sales->id,
            ]);
        }
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $rowA = collect($page->products)->firstWhere('id', $productA->id);
        $this->assertSame('Chilli price steady', $rowA['price_note']);
    }


    public function test_v100_quote_owner_guard_closed_at_inbox_redirect(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $salesTwo = $this->staffUser(StaffRole::SalesManager, 'Sales Two');
        $om = $this->staffUser(StaffRole::OperationManager, 'OM One');
        $quote = $this->quote(['assigned_to' => $sales->id,
            'status' => 'quoted']);

        // Other Sales cannot steal, edit or close owned quote.
        $this->actingAs($salesTwo)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('quote_error');
        $this->actingAs($salesTwo)->post(route('quotes.details', $quote->id), [
            'note' => 'Stolen note',
        ])->assertSessionHas('quote_error');
        $this->actingAs($salesTwo)->post(route('quotes.status', $quote->id), [
            'status' => 'closed',
        ])->assertSessionHas('quote_error');
        $fresh = $quote->fresh();
        $this->assertSame($sales->id, $fresh->assigned_to);
        $this->assertSame('quoted', $fresh->status);
        $this->assertNull($fresh->closed_at);

        // Owner closes: closed_at stamped. OM reopens: cleared.
        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');
        $this->assertNotNull($quote->fresh()->closed_at);
        $this->actingAs($om)->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');
        $this->assertNull($quote->fresh()->closed_at);

        // Unowned quote can still be claimed.
        $free = $this->quote(['company' => 'Free Co']);
        $this->actingAs($salesTwo)->post(route('quotes.assign', $free->id), [
            'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($salesTwo->id, $free->fresh()->assigned_to);

        // Direct chat from Sales panel stays in Sales panel.
        $this->actingAs($sales)->post(route('conversations.direct'), [
            'user_id' => $salesTwo->id,
        ])->assertRedirectContains('/sales/inbox?conversation=');
        $bd = $this->staffUser(StaffRole::BusinessDevelopment, 'Bd One');
        $this->actingAs($bd)->post(route('conversations.direct'), [
            'user_id' => $sales->id,
        ])->assertRedirectContains('/business-development/inbox?conversation=');
    }


    public function test_v101_shipment_update_duplicate_contact_next_due(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V101');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V101');
        $worker = $this->staffUser(StaffRole::Creative, 'Worker V101');

        // Shipment status update: OM only, same row.
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(10)->toDateString(),
        ])->assertSessionHas('sales_status');
        $shipment = Shipment::firstOrFail();
        $this->actingAs($sales)->post(
            route('shipments.update', $shipment->id),
            ['status' => 'shipped'])->assertSessionHas('sales_error');
        $this->assertSame('planned', $shipment->fresh()->status);
        $this->actingAs($om)->post(
            route('shipments.update', $shipment->id),
            ['status' => 'shipped',
                'eta' => now('Asia/Dhaka')->addDays(12)->toDateString()])
            ->assertSessionHas('sales_status');
        $this->assertSame('shipped', $shipment->fresh()->status);
        $this->assertSame(1, Shipment::count());

        // Quick task duplicate while submitted/QA: refused.
        Task::create([
            'title' => 'Send price V101', 'assigned_to' => $worker->id,
            'assigned_by' => $sales->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => 'Send price V101', 'assigned_to' => $worker->id,
        ])->assertSessionHas('task_error');
        $this->assertSame(1, Task::where('title', 'Send price V101')->count());

        // Replied contact: Sales cannot reopen, OM can.
        $contact = \App\Models\ContactMessage::create([
            'name' => 'Buyer', 'email' => 'buyer@example.com',
            'country' => 'United Kingdom', 'status' => 'replied',
            'message' => 'Need mango', 'read_at' => now(),
        ]);
        $this->actingAs($sales)->post(
            route('contacts.status', $contact->id), ['status' => 'new'])
            ->assertSessionHas('quote_error');
        $this->assertSame('replied', $contact->fresh()->status);
        $this->actingAs($om)->post(
            route('contacts.status', $contact->id), ['status' => 'new'])
            ->assertSessionHas('quote_status');
        $this->assertSame('new', $contact->fresh()->status);

        // Next deadline behind 12 waiting tasks still shows.
        for ($i = 0; $i < 12; $i++) {
            Task::create([
                'title' => 'Waiting '.$i, 'assigned_to' => $sales->id,
                'assigned_by' => $om->id, 'status' => 'submitted',
                'priority' => 'normal',
                'due_at' => now()->addDay()->setTime(10, 0),
            ]);
        }
        $due = now()->addDays(5)->setTime(17, 0);
        Task::create([
            'title' => 'Actionable V101', 'assigned_to' => $sales->id,
            'assigned_by' => $om->id, 'status' => 'in_progress',
            'priority' => 'normal', 'due_at' => $due,
        ]);
        \Illuminate\Support\Facades\Auth::login($sales);
        $home = new \App\Filament\Staff\Pages\RoleOverview;
        $home->mount();
        $this->assertSame($due->format('d M, h:i A'), $home->nextDue);
    }

    public function test_v102_stale_quote_guard_and_amount_rules(): void
    {
        // V102: stale page theke details/assign/status save
        // hobe na; amount 0/negative/3-decimal cholbe na,
        // empty pathale clear hobe.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V102');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V102');
        $quote = $this->quote([
            'assigned_to' => $sales->id, 'note' => 'Old note',
            'amount' => 100, 'currency' => 'BDT',
        ]);
        $stale = '2026-01-01 00:00:00';

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Stale note', 'expected_updated_at' => $stale,
        ])->assertSessionHas('sales_error')
            ->assertSessionHas('quote_error');
        $this->assertSame('Old note', $quote->fresh()->note);

        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $om->id, 'expected_updated_at' => $stale,
        ])->assertSessionHas('sales_error');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);

        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'quoted', 'expected_updated_at' => $stale,
        ])->assertSessionHas('sales_error');
        $this->assertSame('new', $quote->fresh()->status);

        // Matching updated_at hole save hobe.
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Fresh note', 'amount' => '10.99',
            'currency' => 'USD',
            'expected_updated_at' => $quote->fresh()
                ->updated_at->toDateTimeString(),
        ])->assertSessionHas('quote_status');
        $this->assertSame('Fresh note', $quote->fresh()->note);
        $this->assertSame('10.99', (string) $quote->fresh()->amount);

        // Field na pathale purono form ager motoi cholbe.
        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');

        foreach (['0', '-5', '10.999', '10000000000'] as $bad) {
            $this->actingAs($sales)
                ->post(route('quotes.details', $quote->id), [
                    'amount' => $bad, 'currency' => 'USD',
                ])->assertSessionHasErrors('amount');
        }
        $this->assertSame('10.99', (string) $quote->fresh()->amount);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'amount' => '', 'currency' => 'BDT',
        ])->assertSessionHas('quote_status');
        $this->assertNull($quote->fresh()->amount);
        $this->assertSame('USD', $quote->fresh()->currency);

        // Blade hidden field pathay; template clear e link
        // restore er JS o ache.
        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('name="expected_updated_at"', false)
            ->assertSee('dataset.originalHref', false);
    }

    public function test_v102_follow_up_order_and_whatsapp_trunk(): void
    {
        // V102: purono overdue due-soon follow-up lukiye
        // dito; +880 017... / +44 (0)7700... wa.me vul hoto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V102');
        $today = now('Asia/Dhaka')->startOfDay();
        for ($i = 1; $i <= 20; $i++) {
            $this->quote([
                'company' => 'Old Overdue '.$i,
                'follow_up_at' => $today->copy()->subDays(30 + $i)
                    ->toDateString(),
            ]);
        }
        $this->quote(['company' => 'Week Co',
            'follow_up_at' => $today->copy()->addDays(7)->toDateString()]);
        $this->quote(['company' => 'Older Overdue Co',
            'follow_up_at' => $today->copy()->subDays(5)->toDateString()]);
        $this->quote(['company' => 'Tomorrow Co',
            'follow_up_at' => $today->copy()->addDay()->toDateString()]);
        $this->quote(['company' => 'Recent Overdue Co',
            'follow_up_at' => $today->copy()->subDay()->toDateString()]);
        $this->quote(['company' => 'Today Co',
            'follow_up_at' => $today->toDateString()]);

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $this->assertSame(25, $page->followUpTotal);
        $this->assertCount(20, $page->dueFollowUps);
        $this->assertSame(
            ['Today Co', 'Tomorrow Co', 'Week Co',
                'Recent Overdue Co', 'Older Overdue Co'],
            array_slice(array_column($page->dueFollowUps, 'company'), 0, 5));

        $this->quote(['company' => 'Bd Trunk Co',
            'phone' => '+880 01712345678']);
        $this->quote(['company' => 'Uk Trunk Co',
            'phone' => '+44 (0)7700 900123']);
        $this->quote(['company' => 'Uk Trunk Two Co',
            'phone' => '+44 07700 900124']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/8801712345678', false)
            ->assertSee('wa.me/447700900123', false)
            ->assertSee('wa.me/447700900124', false)
            ->assertDontSee('wa.me/88001712345678', false)
            ->assertDontSee('wa.me/4407700900123', false);
    }

    public function test_v102_shipment_duplicate_contact_and_create_form(): void
    {
        // V102: shipment update e duplicate hoto, field e
        // phone/email dhukto, OM er create form chilo na.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V102');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V102');
        $eta = now('Asia/Dhaka')->addDays(10)->toDateString();
        $later = now('Asia/Dhaka')->addDays(12)->toDateString();
        $first = Shipment::create([
            'product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => $eta,
        ]);
        Shipment::create([
            'product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'shipped', 'eta' => $later,
        ]);

        $this->actingAs($om)->post(
            route('shipments.update', $first->id),
            ['status' => 'shipped', 'eta' => $later])
            ->assertSessionHas('sales_error',
                'This shipment is already saved.');
        $this->assertSame('planned', $first->fresh()->status);
        $this->actingAs($om)->post(
            route('shipments.update', $first->id),
            ['status' => 'shipped',
                'eta' => now('Asia/Dhaka')->addDays(11)->toDateString()])
            ->assertSessionHas('sales_status');
        $this->assertSame('shipped', $first->fresh()->status);

        foreach ([
            ['product' => 'Mango 01712345678',
                'country' => 'United Kingdom'],
            ['product' => 'Mango', 'country' => 'buyer@example.com'],
            ['product' => 'Mango', 'country' => 'United Kingdom',
                'note' => 'Call +880 1712 345678'],
        ] as $bad) {
            $this->actingAs($om)->post(route('shipments.store'),
                $bad + ['status' => 'planned'])
                ->assertSessionHas('sales_error',
                    'Do not add phone or email in shipment details.');
        }
        $this->assertDatabaseCount('shipments', 2);

        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Potato', 'country' => 'Malaysia',
            'status' => 'planned', 'eta' => $eta, 'note' => 'ETA soon',
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseCount('shipments', 3);

        $leaky = Shipment::create([
            'product' => 'Papaya', 'country' => 'Malaysia',
            'status' => 'planned', 'eta' => $eta,
            'note' => 'buyer@example.com',
        ]);
        $this->actingAs($om)->post(
            route('shipments.update', $leaky->id),
            ['status' => 'packing', 'eta' => $eta])
            ->assertSessionHas('sales_error',
                'Do not add phone or email in shipment details.');
        $this->assertSame('planned', $leaky->fresh()->status);

        // Create form sudhu OM/admin dekhbe, Sales na.
        $this->actingAs($sales)->get('/sales/sales-tools')->assertOk()
            ->assertDontSee('Add shipment');
        $this->actingAs($om)->get('/sales/sales-tools')->assertOk()
            ->assertSee('Add shipment')
            ->assertSee('Shipment product');
    }

    public function test_v102_attendance_window_and_price_note_product(): void
    {
        // V102: last 7 days attendance 8 din/future count
        // korto; inactive/deleted product e price note hoto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V102');
        $today = now('Asia/Dhaka')->startOfDay();
        foreach ([
            [$today, true],
            [$today->copy()->subDays(6), true],
            [$today->copy()->subDays(7), true],
            [$today->copy()->addDay(), true],
            [$today->copy()->subDays(3), false],
        ] as [$day, $checkedIn]) {
            \App\Models\AttendanceSession::create([
                'user_id' => $sales->id,
                'work_date' => $day->toDateString(),
                'check_in_at' => $checkedIn ? now() : null,
            ]);
        }

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $this->assertSame(2, $page->weekly['attendance_days']);

        $category = Category::create(['name' => 'Vegetables']);
        $active = Product::create([
            'category_id' => $category->id, 'name' => 'Green chilli',
            'is_active' => true,
        ]);
        $inactive = Product::create([
            'category_id' => $category->id, 'name' => 'Old chilli',
            'is_active' => false,
        ]);
        $deleted = Product::create([
            'category_id' => $category->id, 'name' => 'Gone chilli',
            'is_active' => true,
        ]);
        $deleted->delete();

        foreach ([$inactive, $deleted] as $bad) {
            $this->actingAs($sales)->post(route('price-notes.store'), [
                'product_id' => $bad->id, 'note' => 'Price up',
            ])->assertSessionHasErrors('product_id');
        }
        $this->assertDatabaseCount('price_notes', 0);

        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $active->id, 'note' => 'Price up',
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseCount('price_notes', 1);
    }

}
