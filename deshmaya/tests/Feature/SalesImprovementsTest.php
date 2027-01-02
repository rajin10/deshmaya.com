<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Category;
use App\Models\ContactMessage;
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
        // V136: private proof — auth route URL, path alada.
        $this->assertStringContainsString('/proof-photo', (string) $fresh->proof_url);
        $this->assertStringContainsString('task-proofs/', (string) $fresh->proof_path);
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
        // V148: onner message delete e oracle-safe ek-i
        // "Already deleted." (id ache kina guess na).
        $this->post(route('messages.delete', $mine->id))
            ->assertSessionHas('conversation_status', 'Already deleted.');
        $this->assertNotNull(Message::find($mine->id));

        // Owner can edit, then soft-delete.
        $this->actingAs($sales)->post(route('messages.update', $mine->id), [
            'body' => 'Hello buyer update, corrected',
        ])->assertSessionHas('conversation_status');
        $this->assertSame('Hello buyer update, corrected', $mine->fresh()->body);
        $this->assertNotNull($mine->fresh()->edited_at);

        $this->post(route('messages.delete', $theirs->id))
            ->assertSessionHas('conversation_status', 'Already deleted.');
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

        // OM closed quote bodlate pare (legit path) — V146:
        // owner bodlanor age reopen, na hole close credit
        // onno joner kache chole jeto.
        $this->actingAs($om)->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');
        $this->actingAs($om)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $om->id,
        ])->assertSessionHas('quote_status');
        $this->actingAs($om)->post(route('quotes.details', $quote->id), [
            'note' => 'OM correction', 'currency' => 'USD',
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

        // V163: oracle bondho — na-thaka id er motoi error.
        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $bd->id,
        ])->assertSessionHasErrors(['assigned_to'
            => 'The selected assigned to is invalid.']);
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

        // V172: annual (birthday/new_year) past date cholbe
        // (next occurrence), non-annual past greeting na.
        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Old buyer',
            'remind_on' => now('Asia/Dhaka')->subDay()->toDateString(),
            'type' => 'greeting',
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
        // V106: header deadline o Dhaka (row er moto), UTC na.
        // V122: year shoho format.
        $this->assertSame($due->copy()->setTimezone('Asia/Dhaka')
            ->format('d M Y, h:i A'), $home->nextDue);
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
        // V115: update form e note field nai — legacy note er
        // jonno status edit atke thakbe na (guard store ei).
        $this->actingAs($om)->post(
            route('shipments.update', $leaky->id),
            ['status' => 'packing', 'eta' => $eta])
            ->assertSessionHas('sales_status');
        $this->assertSame('packing', $leaky->fresh()->status);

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
                // V129: count status diye, check-in diye na.
                'status' => $checkedIn ? 'present' : 'absent',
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


    public function test_v106_unowned_close_whatsapp_ext_eta_price_note_delete(): void
    {
        // V106 Sales: owner chara close, extension WhatsApp,
        // ETA clear, bhul price note delete.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V106');
        $salesTwo = $this->staffUser(StaffRole::SalesManager, 'Sales Two V106');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V106');

        $quote = $this->quote();
        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
        $this->assertSame('closed', $quote->fresh()->status);

        $omQuote = $this->quote(['company' => 'Om Close Co']);
        $this->actingAs($om)->post(route('quotes.status', $omQuote->id), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');
        // V146: OM unowned close korleo owner OM-i hobe
        // (credit/dayitto).
        $this->assertSame($om->id, $omQuote->fresh()->assigned_to);

        $this->quote(['phone' => '+44 7700 900123 ext 89',
            'company' => 'Ext Co']);
        $this->quote(['phone' => '+44 7700 900124',
            'company' => 'Plain Co']);
        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertDontSee('wa.me/44770090012389', false)
            ->assertSee('wa.me/447700900124', false);

        $shipment = Shipment::create([
            'product_name' => 'Mango V106', 'destination' => 'United Kingdom',
            'status' => 'planned',
            'arrival_date' => now('Asia/Dhaka')->addDays(9)->toDateString(),
        ]);
        \Illuminate\Support\Facades\Auth::login($om);
        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $row = collect($tools->shipments)
            ->firstWhere('id', $shipment->id);
        $this->assertNull($row['eta_raw']);
        $this->assertNotNull($row['arrival']);

        $category = Category::create(['name' => 'Vegetables V106']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V106',
            'is_active' => true,
        ]);
        $note = \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Wrong price',
            'created_by' => $sales->id,
        ]);
        // V147: onner note delete oracle-safe Already deleted.
        $this->actingAs($salesTwo)->post(
            route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status', 'Already deleted.');
        $this->assertDatabaseHas('price_notes', ['id' => $note->id]);
        $this->actingAs($sales)->post(
            route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status');
        $this->assertDatabaseMissing('price_notes', ['id' => $note->id]);
        $this->assertDatabaseHas('audit_logs',
            ['action' => 'price_note.deleted']);
    }

    public function test_v107_whatsapp_plus_zero_trunk_and_hash_extension(): void
    {
        // V107: +017... wa.me/017... (desh chara), +60/+966
        // trunk 0 shoho, "#89" extension shoho vul number hoto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V107');
        $this->quote(['phone' => '+01712345678',
            'company' => 'Plus Zero Co']);
        $this->quote(['phone' => '+60 012-345 6789',
            'company' => 'Malaysia Co']);
        $this->quote(['phone' => '+966 0512345678',
            'company' => 'Saudi Co']);
        $this->quote(['phone' => '+971 0501234567',
            'company' => 'Uae Co']);
        $this->quote(['phone' => '+44 7700 900125 #89',
            'company' => 'Hash Ext Co']);
        $this->quote(['phone' => '01712345679', 'company' => 'Bd V107 Co']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertDontSee('wa.me/01712345678', false)
            ->assertSee('wa.me/60123456789', false)
            ->assertDontSee('wa.me/600123456789', false)
            ->assertSee('wa.me/966512345678', false)
            ->assertDontSee('wa.me/9660512345678', false)
            ->assertSee('wa.me/971501234567', false)
            ->assertDontSee('wa.me/447700900125', false)
            ->assertSee('wa.me/8801712345679', false);
    }

    public function test_v107_quick_task_contact_and_past_follow_up(): void
    {
        // V107: quick task title e phone/email leak; notun
        // past follow-up save hoto (BD te guard chilo).
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V107');
        $other = $this->staffUser(StaffRole::ContentLead, 'Content V107');

        foreach (['Call buyer 01712345678',
            'Mail buyer@example.com please'] as $badTitle) {
            $this->actingAs($sales)->post(route('tasks.quick'), [
                'title' => $badTitle, 'assigned_to' => $other->id,
            ])->assertSessionHas('task_error',
                'Do not add phone or email in the task title.');
        }
        $this->assertDatabaseCount('tasks', 0);
        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => 'Call the buyer', 'assigned_to' => $other->id,
        ])->assertSessionHas('task_status');
        $this->assertDatabaseCount('tasks', 1);

        $past = now('Asia/Dhaka')->subDays(3)->toDateString();
        $quote = $this->quote([
            'assigned_to' => $sales->id, 'follow_up_at' => $past,
        ]);
        // Notun past date badha, ager date bodlay na.
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Typo date',
            'follow_up_at' => now('Asia/Dhaka')->subDay()->toDateString(),
        ])->assertSessionHas('quote_error',
            'Follow-up date must be today or later.');
        $this->assertSame($past,
            $quote->fresh()->follow_up_at?->toDateString());
        // Ager overdue date unchanged rekhe note save chole.
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Still chasing', 'follow_up_at' => $past,
        ])->assertSessionHas('quote_status');
        $this->assertSame('Still chasing', $quote->fresh()->note);
        $this->assertSame($past,
            $quote->fresh()->follow_up_at?->toDateString());
        // Future date chole.
        $future = now('Asia/Dhaka')->addDays(2)->toDateString();
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'follow_up_at' => $future,
        ])->assertSessionHas('quote_status');
        $this->assertSame($future,
            $quote->fresh()->follow_up_at?->toDateString());
    }

    public function test_v107_inactive_owner_selected_and_kept(): void
    {
        // V107: inactive owner select e chilo na — "No owner"
        // selected dekhe Set owner dile owner muche jeto.
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V107');
        $ghost = $this->staffUser(StaffRole::SalesManager, 'Ghost Owner');
        $ghost->forceFill(['is_active' => false])->save();
        $ghostTwo = $this->staffUser(StaffRole::SalesManager, 'Ghost Two');
        $ghostTwo->forceFill(['is_active' => false])->save();
        $quote = $this->quote(['assigned_to' => $ghost->id]);

        $this->actingAs($om);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)->firstWhere('id', $quote->id);
        $this->assertFalse($row['owner_in_list']);
        $this->assertTrue($row['owner_inactive']);

        $this->actingAs($om)->get('/sales/quotes')->assertOk()
            ->assertSee('Ghost Owner (inactive)');

        // Unchanged rekhe save: owner thake, error na.
        $this->actingAs($om)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $ghost->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($ghost->id, $quote->fresh()->assigned_to);
        // Notun kore onno inactive owner deya ekhono badha.
        $this->actingAs($om)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $ghostTwo->id,
        ])->assertSessionHasErrors(['assigned_to'
            => 'The selected assigned to is invalid.']); // V163
        $this->assertSame($ghost->id, $quote->fresh()->assigned_to);
    }

    public function test_v107_price_note_row_delete_and_stale_guards(): void
    {
        // V107: 20 notun note er pore purono bhul note list
        // theke hariye delete unreachable; shipment/stock
        // stale page theke save hoye onner change muchto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V107');
        $salesTwo = $this->staffUser(StaffRole::SalesManager, 'Sales Two V107');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V107');
        $category = Category::create(['name' => 'Vegetables V107']);
        $productA = Product::create([
            'category_id' => $category->id, 'name' => 'Green chilli V107',
            'is_active' => true,
        ]);
        $productB = Product::create([
            'category_id' => $category->id, 'name' => 'Potato V107',
            'is_active' => true,
        ]);
        $old = \App\Models\PriceNote::create([
            'product_id' => $productA->id, 'note' => 'Wrong old price',
            'created_by' => $sales->id,
        ]);
        $old->forceFill(['created_at' => now()->subDay()])->save();
        for ($i = 1; $i <= 21; $i++) {
            \App\Models\PriceNote::create([
                'product_id' => $productB->id, 'note' => 'Potato note '.$i,
                'created_by' => $salesTwo->id,
            ]);
        }

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $rowA = collect($page->products)->firstWhere('id', $productA->id);
        $this->assertSame($old->id, $rowA['price_note_id']);
        $this->assertTrue($rowA['price_note_mine']);
        $this->assertNotContains($old->id,
            array_column($page->priceNotes, 'id'));

        // Row delete nijer note e dekhay, onner Sales er na.
        $this->actingAs($sales)->get('/sales/sales-tools')->assertOk()
            ->assertSee('Delete price note for Green chilli V107', false);
        $this->actingAs($salesTwo)->get('/sales/sales-tools')->assertOk()
            ->assertDontSee('Delete price note for Green chilli V107', false);
        $this->actingAs($sales)->post(
            route('price-notes.delete', $old->id))
            ->assertSessionHas('sales_status');
        $this->assertDatabaseMissing('price_notes', ['id' => $old->id]);

        // Shipment stale guard (quote pattern: field na
        // pathale purono form chole).
        $shipment = Shipment::create([
            'product' => 'Mango V107', 'country' => 'Malaysia',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
        ]);
        $this->actingAs($om)->post(
            route('shipments.update', $shipment->id), [
                'status' => 'shipped',
                'expected_updated_at' => '2026-01-01 00:00:00',
            ])->assertSessionHas('sales_error',
                'This shipment changed. Refresh the page, then save again.');
        $this->assertSame('planned', $shipment->fresh()->status);
        $this->actingAs($om)->post(
            route('shipments.update', $shipment->id), [
                'status' => 'shipped',
                'expected_updated_at' => $shipment->fresh()
                    ->updated_at->toDateTimeString(),
            ])->assertSessionHas('sales_status');
        $this->assertSame('shipped', $shipment->fresh()->status);
        // V118: shipped -> packing pichone jawa ekhon badha
        // (ExportOps guard Sales Tools eo).
        $this->actingAs($om)->post(
            route('shipments.update', $shipment->id),
            ['status' => 'packing'])->assertSessionHas('sales_error',
                'Shipment cannot move back to packing.');
        $this->assertSame('shipped', $shipment->fresh()->status);

        // Stock stale guard, ek-i pattern.
        $this->actingAs($sales)->post(
            route('products.stock-status', $productA->id), [
                'stock_status' => 'available',
                'expected_updated_at' => '2026-01-01 00:00:00',
            ])->assertSessionHas('sales_error',
                'This product changed. Refresh the page, then save again.');
        $this->assertSame('unknown', $productA->fresh()->stock_status);
        $this->actingAs($sales)->post(
            route('products.stock-status', $productA->id), [
                'stock_status' => 'available',
                'expected_updated_at' => $productA->fresh()
                    ->updated_at->toDateTimeString(),
            ])->assertSessionHas('sales_status');
        $this->assertSame('available', $productA->fresh()->stock_status);
        $this->actingAs($sales)->post(
            route('products.stock-status', $productA->id),
            ['stock_status' => 'low'])->assertSessionHas('sales_status');
        $this->assertSame('low', $productA->fresh()->stock_status);

        // Blade duita form ei hidden field pathay.
        $this->actingAs($om)->get('/sales/sales-tools')->assertOk()
            ->assertSee('name="expected_updated_at"', false);
    }

    public function test_v109_role_overview_old_input_per_task_and_admin_in_people(): void
    {
        // V109: proof/blocked old() sob row te boshto; admin
        // (role null) quick-task list e chilo na.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V109');
        $admin = User::factory()->create(['name' => 'Admin Person V109']);
        $admin->forceFill(['role' => null, 'is_admin' => true,
            'is_active' => true])->save();
        $taskA = Task::create([
            'title' => 'Task A V109', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);
        $taskB = Task::create([
            'title' => 'Task B V109', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);

        $response = $this->actingAs($sales)->withSession([
            '_old_input' => [
                '_form' => 'task-'.$taskA->id.'-proof',
                'proof_url' => 'https://example.com/proof-a-v109',
                'proof_note' => 'Proof note A V109',
                'reason' => 'Reason leak V109',
            ],
        ])->get('/sales')->assertOk()
            ->assertSee('Admin Person V109')
            ->assertSee('name="_form" value="task-'.$taskA->id.'-proof"', false)
            ->assertSee('name="_form" value="task-'.$taskB->id.'-blocked"', false)
            ->assertDontSee('Reason leak V109');
        $this->assertSame(1, substr_count($response->getContent(),
            'https://example.com/proof-a-v109'));
        $this->assertSame(1, substr_count($response->getContent(),
            'Proof note A V109'));

        $response = $this->withSession([
            '_old_input' => [
                '_form' => 'task-'.$taskB->id.'-blocked',
                'reason' => 'Blocked reason B V109',
                'proof_note' => 'Proof leak V109',
            ],
        ])->get('/sales')->assertOk()
            ->assertDontSee('Proof leak V109');
        $this->assertSame(1, substr_count($response->getContent(),
            'Blocked reason B V109'));
    }

    public function test_v109_role_overview_show_all_cap(): void
    {
        // V109: ?all=1 eo limit 50 chilo, "Show all" loop korto.
        // Ekhon all=200, tar beshi hole Showing note, link na.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Cap V109');
        $insert = function (int $from, int $to) use ($sales): void {
            $rows = [];
            for ($i = $from; $i <= $to; $i++) {
                $rows[] = [
                    'title' => 'Bulk task '.$i,
                    'assigned_to' => $sales->id,
                    'assigned_by' => $sales->id,
                    'status' => 'submitted', 'priority' => 'normal',
                    'created_at' => now()->toDateTimeString(),
                    'updated_at' => now()->toDateTimeString(),
                ];
            }
            \Illuminate\Support\Facades\DB::table('tasks')->insert($rows);
        };
        $insert(1, 57);

        $this->actingAs($sales)->get('/sales')->assertOk()
            ->assertSee('Show all 57 tasks');
        $this->get('/sales?all=1')->assertOk()
            ->assertDontSee('Show all 57 tasks')
            ->assertSee('Bulk task 57');

        $insert(58, 205);
        $this->get('/sales?all=1')->assertOk()
            ->assertSee('Showing 200 of 205 tasks')
            ->assertDontSee('Show all 205 tasks');
    }

    public function test_v109_sales_tools_caps_show_totals(): void
    {
        // V109: products 100 / shipments 50 / price notes 20
        // cap chupchap katto — ekhon "Showing X of Y" bole.
        $om = $this->staffUser(StaffRole::OperationManager, 'Om Cap V109');
        $category = Category::create(['name' => 'Vegetables Cap V109']);
        $firstProduct = null;
        for ($i = 1; $i <= 101; $i++) {
            $product = Product::create([
                'category_id' => $category->id,
                'name' => 'Product Cap '.$i, 'is_active' => true,
            ]);
            $firstProduct ??= $product;
        }
        for ($i = 1; $i <= 21; $i++) {
            \App\Models\PriceNote::create([
                'product_id' => $firstProduct->id,
                'note' => 'Cap note '.$i, 'created_by' => $om->id,
            ]);
        }
        for ($i = 1; $i <= 51; $i++) {
            Shipment::create([
                'product' => 'Shipment Cap '.$i, 'country' => 'Malaysia',
                'status' => 'planned',
            ]);
        }

        $this->actingAs($om)->get('/sales/sales-tools')->assertOk()
            ->assertSee('Showing 100 of 101 products')
            ->assertSee('Showing 20 of 21 price notes')
            ->assertSee('Showing 50 of 51 shipments');
    }

    public function test_v109_shipment_create_old_input_gating(): void
    {
        // V109: onno form (update/greeting) fail hole tar
        // status/eta shipment create form e boshto.
        $om = $this->staffUser(StaffRole::OperationManager, 'Om Gate V109');

        $this->actingAs($om)->withSession([
            '_old_input' => [
                '_form' => 'greeting', 'status' => 'delivered',
                'eta' => '2027-03-04',
            ],
        ])->get('/sales/sales-tools')->assertOk()
            ->assertDontSee('2027-03-04')
            ->assertDontSee('value="delivered" selected', false);

        $response = $this->withSession([
            '_old_input' => [
                '_form' => 'shipment', 'status' => 'delivered',
                'eta' => '2027-03-04',
            ],
        ])->get('/sales/sales-tools')->assertOk()
            ->assertSee('2027-03-04');
        $this->assertSame(1, substr_count($response->getContent(),
            'value="delivered" selected'));
    }

    public function test_v109_proof_note_and_reason_contact_guard(): void
    {
        // V109: price note er moto proof note / blocked reason
        // eo buyer phone/email save hobe na; _form fire jay.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Guard V109');
        $task = Task::create([
            'title' => 'Guard task V109', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);

        $this->actingAs($sales)->post(
            route('tasks.submit-proof', $task->id), [
                '_form' => 'task-'.$task->id.'-proof',
                'proof_note' => 'Call buyer 01712345678',
            ])->assertSessionHas('task_error',
                'Do not put a phone number or email in a proof note.')
            ->assertSessionHasInput('_form', 'task-'.$task->id.'-proof');
        $this->assertSame('in_progress', $task->fresh()->status);
        $this->assertNull($task->fresh()->proof_note);

        $this->post(route('tasks.transition', $task->id), [
            '_form' => 'task-'.$task->id.'-proof',
            'status' => 'submitted',
            'proof_note' => 'Mail buyer@example.com',
        ])->assertSessionHas('task_error',
            'Do not put a phone number or email in a proof note.')
            ->assertSessionHasInput('_form', 'task-'.$task->id.'-proof');
        $this->assertSame('in_progress', $task->fresh()->status);

        $this->post(route('tasks.transition', $task->id), [
            '_form' => 'task-'.$task->id.'-blocked',
            'status' => 'blocked',
            'reason' => 'Buyer 01712345678 ke call korte hobe',
        ])->assertSessionHas('task_error',
            'Do not put a phone number or email in the reason.')
            ->assertSessionHasInput('_form', 'task-'.$task->id.'-blocked');
        $this->assertSame('in_progress', $task->fresh()->status);

        // Porishkar reason ager motoi chole.
        $this->post(route('tasks.transition', $task->id), [
            'status' => 'blocked', 'reason' => 'Waiting for packing',
        ])->assertSessionHas('task_status');
        $this->assertSame('blocked', $task->fresh()->status);
    }

    public function test_v109_greeting_remind_on_future_bound(): void
    {
        // V109: future year typo (2 bochorer beshi) save hoto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Greet V109');
        $max = now('Asia/Dhaka')->addYears(2)->toDateString();
        $tooFar = now('Asia/Dhaka')->addYears(2)->addDay()->toDateString();

        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Far Buyer V109', 'remind_on' => $tooFar,
            'type' => 'greeting',
        ])->assertSessionHasErrors('remind_on');
        $this->assertDatabaseMissing('greeting_reminders',
            ['name' => 'Far Buyer V109']);

        $this->post(route('greeting-reminders.store'), [
            'name' => 'Edge Buyer V109', 'remind_on' => $max,
            'type' => 'greeting',
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseHas('greeting_reminders',
            ['name' => 'Edge Buyer V109']);

        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('max="'.$max.'"', false);
    }


    public function test_v110_home_open_session_and_actionable_first(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V110');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V110');

        // Gotokal open session: home e check-out + note.
        \App\Models\AttendanceSession::create([
            'user_id' => $sales->id,
            'work_date' => now('Asia/Dhaka')->subDay()->toDateString(),
            'check_in_at' => now()->subHours(20), 'status' => 'present',
        ]);
        // 12 waiting + 1 actionable late: actionable list e thakbe.
        for ($i = 1; $i <= 12; $i++) {
            Task::create(['title' => 'Waiting V110 '.$i,
                'assigned_to' => $sales->id, 'assigned_by' => $om->id,
                'status' => 'submitted', 'priority' => 'normal',
                'due_at' => now()->subDays(2)]);
        }
        Task::create(['title' => 'Actionable Late V110',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'in_progress', 'priority' => 'normal',
            'due_at' => now()->subHour()]);

        $this->actingAs($sales)->get('/sales')->assertOk()
            ->assertSee('Actionable Late V110')
            ->assertSee('Still open from')
            ->assertSee('Check-out');
    }

    public function test_v110_contact_stale_shipment_old_and_daily_submitted(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Stale V110');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om Stale V110');

        $contact = \App\Models\ContactMessage::create([
            'name' => 'Buyer V110', 'company' => 'Buyer Co V110',
            'email' => 'b110@example.com', 'status' => 'replied',
            'message' => 'Hi', 'read_at' => now(),
        ]);
        // Stale stamp: status bodlabe na.
        $this->actingAs($om)->post(route('contacts.status', $contact->id), [
            'status' => 'read',
            'expected_updated_at' => '2000-01-01 00:00:00',
        ])->assertSessionHas('quote_error');
        $this->assertSame('replied', $contact->fresh()->status);

        // Shipment duplicate edit: typed ETA/status fire asbe.
        Shipment::create(['product' => 'Dup Ship V110',
            'country' => 'United Kingdom', 'status' => 'shipped',
            'eta' => '2027-01-10']);
        $mine = Shipment::create(['product' => 'Dup Ship V110',
            'country' => 'United Kingdom', 'status' => 'planned',
            'eta' => '2027-01-05']);
        $html = $this->actingAs($om)->from('/sales/sales-tools')
            ->followingRedirects()->post(route('shipments.update', $mine->id), [
                '_form' => 'shipment-'.$mine->id,
                'expected_updated_at' => $mine->updated_at->toDateTimeString(),
                'status' => 'shipped', 'eta' => '2027-01-10',
            ])->assertOk()->getContent();
        $this->assertStringContainsString('already saved', $html);
        $this->assertGreaterThanOrEqual(2,
            substr_count($html, 'value="2027-01-10"'));

        // Submitted daily update: form nai, waiting note ache.
        \App\Models\DailyUpdate::create([
            'user_id' => $sales->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'status' => 'submitted', 'done' => 'Done V110',
            'submitted_at' => now(),
        ]);
        $this->actingAs($sales)->get('/sales/daily-updates')->assertOk()
            ->assertSee('Waiting for OM review')
            ->assertSee('Done V110')
            ->assertDontSee('Submit update');
    }

    public function test_v110_scorecard_snapshot_and_cap_notes(): void
    {
        $salesA = $this->staffUser(StaffRole::SalesManager, 'Sales A V110');
        $salesB = $this->staffUser(StaffRole::SalesManager, 'Sales B V110');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om Score V110');
        $task = Task::create(['title' => 'Scored V110',
            'assigned_to' => $salesB->id, 'assigned_by' => $om->id,
            'status' => 'rework', 'priority' => 'normal']);
        $review = new \App\Models\QaReview([
            'task_id' => $task->id, 'reviewer_id' => $om->id,
            'decision' => 'rework', 'score' => 2,
        ]);
        $review->forceFill(['assignee_id' => $salesA->id])->save();

        $this->actingAs($salesA);
        $pageA = new \App\Filament\Staff\Pages\SalesTools;
        $pageA->mount();
        $this->assertSame('2.0 / 5', $pageA->scorecard['quality_label']);

        $this->actingAs($salesB);
        $pageB = new \App\Filament\Staff\Pages\SalesTools;
        $pageB->mount();
        $this->assertSame('—', $pageB->scorecard['quality_label']);
    }


    public function test_v111_amount_digits_far_followup_stock_and_waiting(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V111');
        $quote = $this->quote(['assigned_to' => $sales->id]);

        // Bangla digit + comma amount save hobe.
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'amount' => '১২,৫০০.৫০', 'currency' => 'USD',
            'follow_up_at' => now('Asia/Dhaka')->addDays(2)->toDateString(),
        ])->assertSessionHas('quote_status');
        $this->assertSame('12500.50', (string) $quote->fresh()->amount);

        // 2036 typo follow-up save hobe na.
        $this->post(route('quotes.details', $quote->id), [
            'follow_up_at' => now('Asia/Dhaka')->addYears(10)->toDateString(),
        ])->assertSessionHas('quote_error');

        // Inactive product e stock na.
        $category = Category::create(['name' => 'Veg V111']);
        $inactive = Product::create(['category_id' => $category->id,
            'name' => 'Old V111', 'is_active' => false]);
        $this->post(route('products.stock-status', $inactive->id), [
            'stock_status' => 'in_stock',
        ])->assertSessionHas('sales_error');
        $this->assertSame('unknown', $inactive->fresh()->stock_status);

        // Waiting task calendar e Overdue na.
        Task::create(['title' => 'Waiting Cal V111',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'submitted', 'priority' => 'normal',
            'due_at' => now()->subDay()]);
        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('Waiting for review')
            ->assertSee('Waiting Cal V111');
    }

    public function test_v112_lakh_amount_grouping_and_text_input(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V112');
        $quote = $this->quote(['assigned_to' => $sales->id]);

        // BD lakh grouping amount save hobe.
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'amount' => '1,25,000.50', 'currency' => 'BDT',
        ])->assertSessionHas('quote_status');
        $this->assertSame('125000.50', (string) $quote->fresh()->amount);

        // Bhul comma group validation ei atke jabe.
        $this->post(route('quotes.details', $quote->id), [
            'amount' => '12,50,0',
        ])->assertSessionHasErrors('amount');
        $this->assertSame('125000.50', (string) $quote->fresh()->amount);

        // Amount input text — comma/Bangla digit type kora jabe.
        $this->get('/sales/quotes')->assertOk()
            ->assertSee('name="amount" type="text"', false);
    }

    public function test_v112_whatsapp_paren_plus_trunk_and_phone_search(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Wa V112');
        $this->quote(['company' => 'Paren Buyer V112',
            'phone' => '(+44) 7700 900123']);
        $this->quote(['company' => 'India Buyer V112',
            'email' => 'india@example.com', 'phone' => '+91 098765 43210']);
        $this->quote(['company' => 'Phone Search Co V112',
            'email' => 'phone@example.com', 'phone' => '01799998888']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/447700900123', false)
            ->assertSee('wa.me/919876543210', false);

        // Phone number diye search e quote paoa jabe.
        $this->get('/sales/quotes?q=01799998888')->assertOk()
            ->assertSee('Phone Search Co V112')
            ->assertDontSee('Paren Buyer V112');
    }

    public function test_v112_delivered_shipment_future_eta_blocked(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager, 'Om Ship V112');
        $future = now('Asia/Dhaka')->addDays(5)->toDateString();

        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Future Delivered V112', 'country' => 'Malaysia',
            'status' => 'delivered', 'eta' => $future,
        ])->assertSessionHas('sales_error');
        $this->assertDatabaseCount('shipments', 0);

        $shipment = Shipment::create([
            'product' => 'Planned V112', 'country' => 'Malaysia',
            'status' => 'planned', 'eta' => $future,
        ]);
        $this->post(route('shipments.update', $shipment->id), [
            'status' => 'delivered', 'eta' => $future,
        ])->assertSessionHas('sales_error');
        $this->assertSame('planned', $shipment->fresh()->status);

        $this->post(route('shipments.update', $shipment->id), [
            'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->toDateString(),
        ])->assertSessionHas('sales_status');
        $this->assertSame('delivered', $shipment->fresh()->status);

        // Age thekei delivered row er unchanged ETA re-save cholbe.
        $legacy = Shipment::create([
            'product' => 'Legacy Delivered V112', 'country' => 'Malaysia',
            'status' => 'delivered', 'eta' => $future,
        ]);
        $this->post(route('shipments.update', $legacy->id), [
            'status' => 'delivered', 'eta' => $future,
        ])->assertSessionHas('sales_status');
    }

    public function test_v112_invisible_note_proof_and_message_blocked(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Inv V112');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om Inv V112');
        $quote = $this->quote(['assigned_to' => $sales->id]);
        $invisible = "\u{00A0}\u{200B}";

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => $invisible,
        ])->assertSessionHas('quote_error');
        $this->assertNull($quote->fresh()->note);

        $task = Task::create([
            'title' => 'Proof Inv V112', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'normal',
        ]);
        $this->post(route('tasks.submit-proof', $task->id), [
            'proof_note' => $invisible,
        ])->assertSessionHas('task_error');
        $this->assertSame('in_progress', $task->fresh()->status);

        $service = app(ConversationService::class);
        $direct = $service->directBetween($sales, $om);
        $message = $service->send($sales, $direct, 'Real message V112');
        $this->post(route('messages.update', $message->id), [
            'body' => $invisible,
        ])->assertSessionHas('conversation_error');
        $this->assertSame('Real message V112', $message->fresh()->body);
    }

    public function test_v112_public_quote_and_contact_double_submit(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $payload = [
            'name' => 'Double Buyer', 'email' => 'double@example.com',
            'country' => 'Canada', 'quantity' => '500', 'unit' => 'kg',
            'message' => 'Weekly supply please',
        ];
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::count());

        $contact = [
            'name' => 'Double Buyer', 'company' => 'Double Co',
            'country' => 'Canada', 'email' => 'double@example.com',
            'products' => 'Green chilli', 'message' => 'Price please',
        ];
        $this->post(route('contact.submit'), $contact)
            ->assertSessionHas('status');
        $this->post(route('contact.submit'), $contact)
            ->assertSessionHas('status');
        $this->assertSame(1, ContactMessage::count());
    }

    public function test_v112_payslip_month_order_calendar_and_product_options(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Ord V112');
        $decRun = PayrollRun::create(['month' => '2026-12', 'status' => 'released']);
        Payslip::create(['payroll_run_id' => $decRun->id,
            'user_id' => $sales->id, 'basic' => 30000, 'net' => 31000,
            'status' => 'released']);
        // Purono mash pore banano — id boro, kintu niche thakbe.
        $novRun = PayrollRun::create(['month' => '2026-11', 'status' => 'released']);
        Payslip::create(['payroll_run_id' => $novRun->id,
            'user_id' => $sales->id, 'basic' => 30000, 'net' => 30000,
            'status' => 'released']);

        $this->actingAs($sales);
        $payslipPage = new \App\Filament\Staff\Pages\MyPayslip;
        $payslipPage->mount();
        // V122: month display format 'M Y', order ager motoi.
        $this->assertSame(['Dec 2026', 'Nov 2026'],
            array_column($payslipPage->payslips, 'month'));

        Task::create(['title' => 'Waiting Ord V112',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'submitted', 'priority' => 'normal',
            'due_at' => now()->subDays(3)]);
        Task::create(['title' => 'Overdue Ord V112',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal',
            'due_at' => now()->subDay()]);

        $category = Category::create(['name' => 'Veg Ord V112']);
        for ($i = 1; $i <= 101; $i++) {
            Product::create(['category_id' => $category->id,
                'name' => 'Product Ord '.$i, 'is_active' => true]);
        }

        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $this->assertSame('Overdue', array_key_first($tools->calendar));
        $this->assertSame('Waiting for review', array_key_last($tools->calendar));
        $this->assertCount(100, $tools->products);
        $this->assertCount(101, $tools->productOptions);
    }

    public function test_v112_same_status_tap_no_audit_noise(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Same V112');
        $quote = $this->quote(['assigned_to' => $sales->id]);

        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');
        $this->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');
        $this->assertSame(1, \App\Models\AuditLog::query()
            ->where('action', 'quote.status_updated')->count());

        $contact = ContactMessage::create([
            'name' => 'Buyer Same', 'company' => 'Same Co',
            'country' => 'Canada', 'email' => 'same@example.com',
            'message' => 'Hello',
        ]);
        $this->post(route('contacts.status', $contact->id), [
            'status' => 'read',
        ])->assertSessionHas('quote_status');
        $this->post(route('contacts.status', $contact->id), [
            'status' => 'read',
        ])->assertSessionHas('quote_status');
        $this->assertSame(1, \App\Models\AuditLog::query()
            ->where('action', 'contact.status_updated')->count());
    }


    public function test_v114_target_digits_legacy_values_and_noop_audit(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V114');
        $om = $this->staffUser(StaffRole::OperationManager, 'OM V114');

        // Fullwidth digit + comma target cholbe.
        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => '１,０００',
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseHas('sales_targets', [
            'user_id' => $sales->id, 'target_quotes' => 1000]);
        $auditCount = \App\Models\AuditLog::where('action', 'sales_target.saved')->count();
        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => '1000',
        ]);
        $this->assertSame($auditCount,
            \App\Models\AuditLog::where('action', 'sales_target.saved')->count());

        // Legacy currency unchanged save e EUR thakbe.
        $quote = $this->quote(['currency' => 'EUR', 'amount' => 100]);
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'V114 note', 'amount' => '100', 'currency' => 'EUR',
        ])->assertSessionHas('quote_status');
        $this->assertSame('EUR', $quote->fresh()->currency);

        // BD-field shipment duplicate dhora hobe, note alada hole na.
        Shipment::create(['product_name' => 'Mango', 'destination' => 'United Kingdom',
            'status' => 'planned', 'arrival_date' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            'note' => 'Cold chain']);
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Mango', 'country' => 'United Kingdom', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(), 'note' => 'Cold chain',
        ])->assertSessionHas('sales_error');
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Mango', 'country' => 'United Kingdom', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(), 'note' => 'Fragile',
        ])->assertSessionHas('sales_status');
    }

    public function test_v114_held_payslip_label_and_month(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Slip');
        $run = PayrollRun::create(['month' => '2026-12', 'status' => 'approved']);
        Payslip::create(['payroll_run_id' => $run->id, 'user_id' => $sales->id,
            'basic' => 30000, 'net' => 30000, 'status' => 'held']);
        $this->actingAs($sales)->get('/sales/my-payslip')->assertOk()
            ->assertSee('Dec 2026')
            ->assertSee('Held — not paid yet. Ask OM.');
    }

    public function test_v115_shipment_note_duplicate_and_noop_saves(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V115');
        $om = $this->staffUser(StaffRole::OperationManager, 'OM V115');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $a = Shipment::create(['product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => $eta, 'note' => 'Cold chain']);
        Shipment::create(['product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => $eta, 'note' => 'Fragile']);

        // Note alada legit shipment er ETA edit cholbe.
        $newEta = now('Asia/Dhaka')->addDays(6)->toDateString();
        $this->actingAs($om)->post(route('shipments.update', $a->id), [
            'status' => 'planned', 'eta' => $newEta,
        ])->assertSessionHas('sales_status');
        $this->assertSame($newEta, $a->fresh()->eta->format('Y-m-d'));

        // Same status+ETA re-save e false audit na.
        $audit = \App\Models\AuditLog::where('action', 'shipment.updated')->count();
        $this->actingAs($om)->post(route('shipments.update', $a->id), [
            'status' => 'planned', 'eta' => $newEta,
        ])->assertSessionHas('sales_status');
        $this->assertSame($audit,
            \App\Models\AuditLog::where('action', 'shipment.updated')->count());

        // Currency-only change amount chara hole bolo, save na.
        $quote = $this->quote(['amount' => null, 'currency' => 'BDT']);
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => '', 'amount' => '', 'currency' => 'USD',
        ])->assertSessionHas('quote_status',
            'Currency not changed — add an amount first.');
        $this->assertSame('BDT', $quote->fresh()->currency);

        // Bangla digit phone search + owner search.
        $this->actingAs($sales)->get('/sales/quotes?q='.urlencode('০১৭১২৩৪৫৬৭৮'))
            ->assertOk()->assertSee('Fresh Imports');
    }


    public function test_v116_whatsapp_trunk_countries_and_rejects(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V116 WA');
        // Trunk 0 after country code: DE / ID / IE strip it.
        $this->quote(['company' => 'Berlin Buyer', 'phone' => '+49 030 1234567']);
        $this->quote(['company' => 'Jakarta Buyer', 'phone' => '+62 0812 3456 7890']);
        $this->quote(['company' => 'Dublin Buyer', 'phone' => '+353 087 123 4567']);
        // Italy keeps its significant 0 (39 not a trunk code).
        $this->quote(['company' => 'Rome Buyer', 'phone' => '+39 06 12345678']);
        // Letters / slash / wrong-length 880: no button at all.
        $this->quote(['company' => 'Office Buyer', 'phone' => '+44 7700 900123 office']);
        $this->quote(['company' => 'Slash Buyer', 'phone' => '+31 06 12345678 / 87654321']);
        $this->quote(['company' => 'Long BD Buyer', 'phone' => '+880 17123456789']);
        $this->quote(['company' => 'Short BD Buyer', 'phone' => '+880 171234567']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/49301234567', false)
            ->assertSee('wa.me/6281234567890', false)
            ->assertSee('wa.me/353871234567', false)
            ->assertSee('wa.me/390612345678', false)
            ->assertDontSee('wa.me/490301234567', false)
            ->assertDontSee('wa.me/447700900123', false)
            ->assertDontSee('wa.me/31612345678', false)
            ->assertDontSee('wa.me/88017123456789', false)
            ->assertDontSee('wa.me/880171234567', false);
    }

    public function test_v116_open_quote_exact_and_tel_sanitized(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V116 Open');
        $target = $this->quote([
            'company' => 'Alpha Target Co', 'status' => 'new',
            'phone' => '+44 20 7946 0958 ext 89',
            'follow_up_at' => now('Asia/Dhaka')->toDateString(),
        ]);
        $this->quote(['company' => 'Beta Other Co', 'phone' => '12345']);
        $this->quote([
            'company' => 'Gamma Ext Co', 'phone' => '01712-345 678 x42',
        ]);

        // Follow-up link carries the exact id, filters cleared.
        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('quote='.$target->id, false)
            ->assertSee('tel:+442079460958;ext=89', false)
            ->assertSee('tel:01712345678;ext=42', false)
            ->assertDontSee('tel:12345', false);

        // Exact quote wins over a stale status/search filter.
        $this->get('/sales/quotes?quote='.$target->id
            .'&status=closed&q='.urlencode('Beta Other'))
            ->assertOk()->assertSee('Alpha Target Co')
            ->assertDontSee('Beta Other Co');
    }

    public function test_v116_double_delete_says_already_deleted(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V116 Del');

        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Del',
            'remind_on' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'type' => 'greeting',
        ]);
        $this->actingAs($sales)->post(
            route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_status', 'Reminder deleted.');
        $this->post(route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_status', 'Already deleted.');

        $category = Category::create(['name' => 'Vegetables V116']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V116',
            'is_active' => true,
        ]);
        $note = \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Price V116',
            'created_by' => $sales->id,
        ]);
        $this->post(route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status', 'Price note deleted.');
        $this->post(route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status', 'Already deleted.');

        // Message double delete (soft-deleted row) too.
        $service = app(ConversationService::class);
        $om = $this->staffUser(StaffRole::OperationManager, 'OM V116 Del');
        $direct = $service->directBetween($sales, $om);
        $message = $service->send($sales, $direct, 'Hello V116');
        $this->post(route('messages.delete', $message->id))
            ->assertSessionHas('conversation_status');
        $this->post(route('messages.delete', $message->id))
            ->assertSessionHas('conversation_status', 'Already deleted.');
    }

    public function test_v116_long_message_phone_and_message_search(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V116 Msg');
        $long = str_repeat('Need weekly cold-chain supply. ', 12)
            .'Final line marker V116.';
        $this->quote([
            'company' => 'Long Message Co', 'message' => $long,
            'phone' => '+44 (20) 7946-0958',
        ]);
        $this->quote(['company' => 'Other Search Co']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('Read full message')
            ->assertSee('Final line marker V116.');
        // Message text is searchable.
        $this->get('/sales/quotes?q='.urlencode('cold-chain'))
            ->assertOk()->assertSee('Long Message Co')
            ->assertDontSee('Other Search Co');
        // Digit search matches separator-stored phone.
        $this->get('/sales/quotes?q=442079460958')
            ->assertOk()->assertSee('Long Message Co')
            ->assertDontSee('Other Search Co');
    }

    public function test_v116_shipment_arrival_order_calendar_and_greetings(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V116 Tools');
        $today = now('Asia/Dhaka');
        // V215: travel age — noon er pore run hole shipment
        // created_at travelled now er future hoye list theke
        // hariye jeto (flake).
        $this->travelTo($today->copy()->setTime(12, 0));
        $etaLate = Shipment::create(['product' => 'Eta Late', 'status' => 'planned',
            'eta' => $today->copy()->addDays(5)->toDateString()]);
        $arrival = Shipment::create(['product_name' => 'Arrival Soon',
            'status' => 'planned',
            'arrival_date' => $today->copy()->addDay()->toDateString()]);
        $noDate = Shipment::create(['product' => 'No Date', 'status' => 'planned']);

        // Due earlier today = Overdue, not Today.
        Task::create([
            'title' => 'Late today task', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'in_progress',
            'priority' => 'normal', 'due_at' => now()->subHour(),
        ]);
        // Due-soon greetings beyond the 100-row list cap.
        foreach (range(1, 105) as $i) {
            GreetingReminder::create([
                'user_id' => $sales->id, 'name' => 'Buyer '.$i,
                'remind_on' => $today->copy()->addDay()->toDateString(),
                'type' => 'greeting',
            ]);
        }

        \Illuminate\Support\Facades\Auth::login($sales);
        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $this->assertSame(
            [$arrival->id, $etaLate->id, $noDate->id],
            array_column($tools->shipments, 'id'));
        $this->assertArrayHasKey('Overdue', $tools->calendar);
        $this->assertArrayNotHasKey('Today', $tools->calendar);
        // V119: due list 20 cap, total alada.
        $this->assertCount(20, $tools->dueGreetings);
        $this->assertSame(105, $tools->dueGreetingsTotal);
    }

    public function test_v117_past_eta_shipped_ok_planned_blocked(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager, 'OM One');
        $past = now('Asia/Dhaka')->subDays(3)->toDateString();
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'V117 shipped mango', 'country' => 'United Kingdom',
            'status' => 'in_transit', 'eta' => $past,
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseHas('shipments', ['product' => 'V117 shipped mango']);
        $this->post(route('shipments.store'), [
            'product' => 'V117 planned mango', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => $past,
        ])->assertSessionHas('sales_error');
        $this->assertDatabaseMissing('shipments', ['product' => 'V117 planned mango']);
    }

    public function test_v117_search_text_not_phone_and_dead_form_hidden(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $other = $this->staffUser(StaffRole::SalesManager, 'Sales Two');
        $this->quote(['company' => 'V117 Mango Co', 'phone' => '01712500500',
            'product_name' => 'Mango']);
        $closed = $this->quote(['company' => 'V117 Closed Co',
            'status' => 'closed', 'assigned_to' => $other->id]);
        // "Mango 500" phone variant diye onno quote tanbe na;
        // closed/onnor quote e lock note, dead form na.
        $this->actingAs($sales)->get('/sales/quotes?q='.urlencode('Mango 500'))
            ->assertOk()->assertDontSee('V117 Mango Co');
        $this->get('/sales/quotes?quote='.$closed->id)->assertOk()
            ->assertSee('Closed — ask OM to change.')
            ->assertDontSee('Set owner');
    }

    public function test_v117_target_percent_text_uncapped(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        \App\Models\SalesTarget::create(['user_id' => $sales->id,
            'month' => now('Asia/Dhaka')->format('Y-m'), 'target_quotes' => 1]);
        foreach ([1, 2] as $i) {
            $this->quote(['company' => 'V117 Closed '.$i, 'status' => 'closed',
                'assigned_to' => $sales->id, 'closed_at' => now()]);
        }
        $this->actingAs($sales)->get('/sales/sales-tools')->assertOk()
            ->assertSee('(200%)');
    }

    public function test_v118_quick_task_recreates_after_approved(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $worker = $this->staffUser(StaffRole::ContentLead, 'Content One');

        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => 'Repeat job V118', 'assigned_to' => $worker->id,
        ])->assertSessionHas('task_status');
        Task::where('title', 'Repeat job V118')
            ->update(['status' => 'approved', 'completed_at' => now()]);

        // Done task abar banano: V118 dedupe approved bad dey,
        // tai notun task toiri hoy, purono ta ferot ase na.
        $this->post(route('tasks.quick'), [
            'title' => 'Repeat job V118', 'assigned_to' => $worker->id,
        ])->assertSessionHas('task_status');
        $this->assertSame(2, Task::where('title', 'Repeat job V118')->count());
        $this->assertSame('new', Task::where('title', 'Repeat job V118')
            ->latest('id')->first()->status);
    }

    public function test_v118_password_change_keeps_current_session(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');

        $this->actingAs($sales)->post(route('profile.password'), [
            'current_password' => 'password',
            'password' => 'new-secret-118',
            'password_confirmation' => 'new-secret-118',
        ])->assertSessionHas('profile_status')
            // Session holds the framework HMAC of the new hash,
            // matching AuthenticateSession (not raw bcrypt).
            ->assertSessionHas('password_hash_web',
                \Illuminate\Support\Facades\Auth::guard()
                    ->hashPasswordForCookie($sales->fresh()->password));
    }

    public function test_v118_shipment_transition_guard_sales_tools(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager, 'OM One');
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $held = Shipment::create(['product' => 'Held V118',
            'country' => 'Malaysia', 'status' => 'held', 'eta' => $eta]);
        $delivered = Shipment::create(['product' => 'Delivered V118',
            'country' => 'Malaysia', 'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->toDateString()]);
        $shipped = Shipment::create(['product' => 'Shipped V118',
            'country' => 'Malaysia', 'status' => 'shipped', 'eta' => $eta]);
        $transit = Shipment::create(['product' => 'Transit V118',
            'country' => 'Malaysia', 'status' => 'in_transit', 'eta' => $eta]);
        $planned = Shipment::create(['product' => 'Planned V118',
            'country' => 'Malaysia', 'status' => 'planned', 'eta' => $eta]);

        // Hold bypass, delivered bodlano, shipped->held,
        // pichone jawa — sob badha.
        $this->actingAs($om)->post(route('shipments.update', $held->id),
            ['status' => 'shipped', 'eta' => $eta])
            ->assertSessionHas('sales_error',
                'Shipment is on quality hold. Use Release hold first.');
        $this->post(route('shipments.update', $delivered->id),
            ['status' => 'packing'])->assertSessionHas('sales_error',
                'Delivered shipment status cannot change.');
        $this->post(route('shipments.update', $shipped->id),
            ['status' => 'held', 'eta' => $eta])
            ->assertSessionHas('sales_error');
        $this->post(route('shipments.update', $transit->id),
            ['status' => 'planned', 'eta' => $eta])
            ->assertSessionHas('sales_error',
                'Shipment cannot move back to planned.');
        $this->assertSame('held', $held->fresh()->status);
        $this->assertSame('delivered', $delivered->fresh()->status);
        $this->assertSame('shipped', $shipped->fresh()->status);
        $this->assertSame('in_transit', $transit->fresh()->status);

        // Same status ETA edit + planned->held cholbe.
        $newEta = now('Asia/Dhaka')->addDays(6)->toDateString();
        $this->post(route('shipments.update', $held->id),
            ['status' => 'held', 'eta' => $newEta,
                'note' => 'Wet carton hold']) // V167 hold reason
            ->assertSessionHas('sales_status');
        $this->assertSame($newEta, $held->fresh()->eta->format('Y-m-d'));
        $this->post(route('shipments.update', $planned->id),
            ['status' => 'held', 'eta' => $eta,
                'note' => 'Wet carton hold'])
            ->assertSessionHas('sales_status');
        $this->assertSame('held', $planned->fresh()->status);
    }

    public function test_v118_double_submit_already_saved_success(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $today = now('Asia/Dhaka')->toDateString();
        $quote = $this->quote(['assigned_to' => $sales->id,
            'status' => 'quoted', 'note' => 'Saved note V118',
            'amount' => '1250.50', 'currency' => 'USD',
            'follow_up_at' => $today]);
        $stale = '2000-01-01 00:00:00';
        $audit = \App\Models\AuditLog::count();

        // Details hubohu + stale stamp: success, audit na.
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Saved note V118', 'amount' => '1250.50',
            'currency' => 'USD', 'follow_up_at' => $today,
            'expected_updated_at' => $stale,
        ])->assertSessionHas('quote_status', 'Quote note already saved.');
        // Partial: sudhu note pathaleo tai.
        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Saved note V118', 'expected_updated_at' => $stale,
        ])->assertSessionHas('quote_status', 'Quote note already saved.');
        // Currency alada (amount faka) already-saved na.
        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Saved note V118', 'amount' => '',
            'currency' => 'BDT', 'expected_updated_at' => $stale,
        ])->assertSessionHas('quote_error');

        // Assign/status hubohu + stale: success.
        $this->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $sales->id, 'expected_updated_at' => $stale,
        ])->assertSessionHas('quote_status');
        $this->post(route('quotes.status', $quote->id), [
            'status' => 'quoted', 'expected_updated_at' => $stale,
        ])->assertSessionHas('quote_status', 'Quote updated: Quoted.');

        // Closed double submit o success (lock error na).
        $closed = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed']);
        $this->post(route('quotes.status', $closed->id), [
            'status' => 'closed', 'expected_updated_at' => $stale,
        ])->assertSessionHas('quote_status', 'Quote updated: Closed.');

        // Contact replied double submit success. Already
        // claimed by this Sales (V137: an unclaimed replied
        // message would be claimed + audited on this touch,
        // which is a real change, not a double submit).
        $contact = ContactMessage::create(['name' => 'Buyer',
            'email' => 'buyer@example.com', 'country' => 'Malaysia',
            'status' => 'replied', 'message' => 'Hi', 'read_at' => now(),
            'handled_by' => $sales->id]);
        $this->post(route('contacts.status', $contact->id), [
            'status' => 'replied', 'expected_updated_at' => $stale,
        ])->assertSessionHas('quote_status', 'Message updated: Replied.');

        $this->assertSame($audit, \App\Models\AuditLog::count());
    }

    public function test_v118_locked_quote_hides_contact_and_mailto_encoded(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $owner = $this->staffUser(StaffRole::SalesManager, 'Sales Two');
        $quote = $this->quote(['company' => 'Locked V118 Co',
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'email' => 'a?bcc=evil@example.com',
            'phone' => '01712345678',
            'follow_up_at' => now('Asia/Dhaka')->toDateString()]);

        // Onner quote: lock note ache, contact/template/WA nai.
        $this->actingAs($sales)->get('/sales/quotes?quote='.$quote->id)
            ->assertOk()->assertSee('Locked V118 Co')
            ->assertSee('ask OM to reassign')
            ->assertDontSee('Reply template')
            // JS template string e 'mailto:'/'wa.me/' thakei;
            // asol contact link/data thakbe na.
            ->assertDontSee('href="mailto:', false)
            ->assertDontSee('href="https://wa.me', false)
            ->assertDontSee('a?bcc=evil@example.com', false)
            ->assertDontSee('8801712345678', false);

        // Owner: sob ache, mailto ? encode kora.
        $this->actingAs($owner)->get('/sales/quotes?quote='.$quote->id)
            ->assertOk()->assertSee('Reply template')
            ->assertSee('mailto:a%3Fbcc=evil@example.com', false)
            ->assertDontSee('mailto:a?bcc', false)
            ->assertSee('wa.me', false);
    }

    public function test_v118_target_resave_single_row(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');

        $this->actingAs($sales)->post(route('sales-target.store'),
            ['target_quotes' => 10])->assertSessionHas('sales_status');
        $this->post(route('sales-target.store'),
            ['target_quotes' => 12])->assertSessionHas('sales_status');
        $this->assertDatabaseCount('sales_targets', 1);
        $this->assertDatabaseHas('sales_targets',
            ['user_id' => $sales->id, 'target_quotes' => 12]);
    }

    public function test_v118_future_rows_not_counted_and_banner_query(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');

        // Quote count: future created_at bad.
        $this->quote(['company' => 'Now V118']);
        $future = $this->quote(['company' => 'Future V118']);
        $future->forceFill(['created_at' => now()->addDays(2)])->save();

        // Scorecard: future completed bad, null legacy thakbe.
        foreach ([now(), null, now()->addDays(2)] as $doneAt) {
            Task::create(['title' => 'Done V118',
                'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
                'status' => 'approved', 'priority' => 'normal',
                'completed_at' => $doneAt]);
        }

        // Banner: 21 inactive notun note + future active note
        // thakleo active sesh-7-diner note tai dekhabe.
        $category = Category::create(['name' => 'Vegetables V118']);
        $active = Product::create(['category_id' => $category->id,
            'name' => 'Active V118', 'is_active' => true]);
        $inactive = Product::create(['category_id' => $category->id,
            'name' => 'Inactive V118', 'is_active' => false]);
        $note = \App\Models\PriceNote::create(['product_id' => $active->id,
            'note' => 'Active banner note V118', 'created_by' => $sales->id]);
        $note->forceFill(['created_at' => now()->subDay()])->save();
        $futureNote = \App\Models\PriceNote::create([
            'product_id' => $active->id, 'note' => 'Future note V118',
            'created_by' => $sales->id]);
        $futureNote->forceFill(['created_at' => now()->addDay()])->save();
        for ($i = 0; $i < 21; $i++) {
            \App\Models\PriceNote::create(['product_id' => $inactive->id,
                'note' => 'Inactive note V118 '.$i,
                'created_by' => $sales->id]);
        }

        \Illuminate\Support\Facades\Auth::login($sales);
        $quotes = new \App\Filament\Staff\Pages\SalesQuotes;
        $quotes->mount();
        $this->assertSame(1, $quotes->counts['new']);

        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $this->assertSame(2, $tools->scorecard['done_total']);
        $this->assertSame(1, $tools->scorecard['done_month']);
        $this->assertSame('Active banner note V118',
            $tools->newPriceNote['note'] ?? null);
    }

    public function test_v118_profile_name_phone_and_remove_photo_old(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');

        // Invisible name badha.
        $this->actingAs($sales)->post(route('profile.update'), [
            'name' => "\u{00A0}\u{200B}", 'phone' => '01712345678',
        ])->assertSessionHasErrors('name');

        // Bangla digit phone cholbe, ASCII save hobe.
        $this->post(route('profile.update'), [
            'name' => 'Sales One', 'phone' => '০১৭১২-৩৪৫৬৭৮',
        ])->assertSessionHas('profile_status');
        $this->assertSame('01712-345678', $sales->fresh()->phone);

        // Trailing separator phone badha.
        $this->post(route('profile.update'), [
            'name' => 'Sales One', 'phone' => '01712-345678-',
        ])->assertSessionHasErrors('phone');
        $this->assertSame('01712-345678', $sales->fresh()->phone);

        // Validation fail e remove-photo tick fire asbe.
        $sales->forceFill(['photo_path' => 'profile/v118.jpg'])->save();
        $this->from('/sales/my-profile')->followingRedirects()
            ->post(route('profile.update'), [
                'name' => 'Sales One', 'phone' => 'bad-phone',
                'remove_photo' => '1',
            ])->assertOk()->assertSee('value="1" checked', false);
    }


    public function test_v119_locked_quote_and_replied_contact_values_hidden(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $owner = $this->staffUser(StaffRole::SalesManager, 'Sales Two');
        $quote = $this->quote(['company' => 'Locked V119 Co',
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'email' => 'secret-buyer@example.com', 'phone' => '01799998888']);
        ContactMessage::create(['name' => 'Replied Buyer',
            'company' => 'Replied V119 Co', 'email' => 'replied-secret@example.com',
            'phone' => '01777776666', 'country' => 'Malaysia',
            'subject' => 'Mango', 'message' => 'Need mango', 'status' => 'replied']);

        $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()
            ->assertDontSee('secret-buyer@example.com')
            ->assertDontSee('01799998888')
            ->assertDontSee('replied-secret@example.com')
            ->assertDontSee('01777776666');

        $this->actingAs($owner)->get('/sales/quotes?quote='.$quote->id)
            ->assertOk()->assertSee('secret-buyer@example.com');
    }

    public function test_v119_quote_note_contact_guard_and_phone_search_variants(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $quote = $this->quote(['company' => 'Note V119 Co',
            'assigned_to' => $sales->id]);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Buyer WhatsApp 01712345678',
        ])->assertSessionHas('quote_error');
        $this->assertNull($quote->fresh()->note);

        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Buyer wants weekly supply',
        ])->assertSessionHas('quote_status');

        // Stored Bangla-digit / slash phone found by ASCII search.
        $this->quote(['company' => 'Bangla Phone V119', 'phone' => '০১৭১২৩৪৫৬৭৮']);
        $this->quote(['company' => 'Slash Phone V119', 'phone' => '01712/345678']);
        $this->get('/sales/quotes?q=01712345678')->assertOk()
            ->assertSee('Bangla Phone V119')
            ->assertSee('Slash Phone V119');
    }

    public function test_v119_sales_shipment_hold_audit_and_legacy_guard(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager, 'OM One');
        $shipment = Shipment::create(['product' => 'Mango V119',
            'country' => 'Malaysia', 'status' => 'planned',
            'created_by' => $om->id]);

        $this->actingAs($om)->post(route('shipments.update', $shipment->id), [
            'status' => 'held', 'note' => 'Wet carton hold', // V167
            'expected_updated_at' => $shipment->updated_at->toDateTimeString(),
        ])->assertSessionHas('sales_status');
        $this->assertSame('held', $shipment->fresh()->status);
        $hold = \App\Models\AuditLog::where('action', 'shipment.quality_hold')
            ->where('subject_id', $shipment->id)->latest('id')->first();
        $this->assertSame('planned', $hold->before['status'] ?? null);

        $legacy = Shipment::create(['product' => 'Legacy V119',
            'country' => 'Malaysia', 'status' => 'dispatched',
            'created_by' => $om->id]);
        $this->post(route('shipments.update', $legacy->id), [
            'status' => 'held',
            'expected_updated_at' => $legacy->updated_at->toDateTimeString(),
        ])->assertSessionHas('sales_error');
        $this->assertSame('dispatched', $legacy->fresh()->status);
    }

    public function test_v119_future_quote_and_price_note_hidden_due_greetings_capped(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $this->quote(['company' => 'Now V119 Co']);
        $future = $this->quote(['company' => 'Future V119 Co']);
        $future->forceFill(['created_at' => now()->addDays(2)])->save();

        $category = Category::create(['name' => 'Vegetables V119']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'Active V119', 'is_active' => true]);
        \App\Models\PriceNote::create(['product_id' => $product->id,
            'note' => 'Current note V119', 'created_by' => $sales->id]);
        $futureNote = \App\Models\PriceNote::create(['product_id' => $product->id,
            'note' => 'Future note V119', 'created_by' => $sales->id]);
        $futureNote->forceFill(['created_at' => now()->addDay()])->save();

        for ($i = 0; $i < 25; $i++) {
            GreetingReminder::create(['user_id' => $sales->id,
                'name' => 'Buyer '.$i, 'type' => 'greeting',
                'remind_on' => now('Asia/Dhaka')->addDays(5)->toDateString()]);
        }

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('Now V119 Co')->assertDontSee('Future V119 Co');

        \Illuminate\Support\Facades\Auth::login($sales);
        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $this->assertSame('Current note V119', $tools->products[0]['price_note']);
        $this->assertCount(20, $tools->dueGreetings);
        $this->assertSame(25, $tools->dueGreetingsTotal);
    }

    public function test_v119_profile_noop_and_same_password_blocked(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $sales->forceFill(['phone' => '01712345678',
            'password' => \Illuminate\Support\Facades\Hash::make('secret-password')])->save();

        $this->actingAs($sales)->post(route('profile.update'), [
            'name' => 'Sales One', 'phone' => '01712345678',
        ])->assertSessionHas('profile_status');
        $this->assertSame(0, \App\Models\AuditLog::where(
            'action', 'profile.updated')->count());

        $this->post(route('profile.password'), [
            'current_password' => 'secret-password',
            'password' => 'secret-password',
            'password_confirmation' => 'secret-password',
        ])->assertSessionHasErrors('password');
    }

    public function test_v119_held_pill_and_late_deadline_label(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        Shipment::create(['product' => 'Held V119', 'country' => 'Malaysia',
            'status' => 'held', 'created_by' => $sales->id]);
        Task::create(['title' => 'Late V119 task', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'new',
            'priority' => 'normal', 'due_at' => now()->subDay()]);

        $this->actingAs($sales)->get('/sales/sales-tools')->assertOk()
            ->assertSee('dm-pill dm-pill-late', false);
        $this->get('/sales')->assertOk()->assertSee('Late deadline');
    }

    public function test_v120_legacy_contact_masked_for_other_owner(): void
    {
        $owner = $this->staffUser(StaffRole::SalesManager, 'Owner V120');
        $other = $this->staffUser(StaffRole::SalesManager, 'Other V120');
        $quote = $this->quote(['assigned_to' => $owner->id,
            'company' => 'Legacy V120 Co',
            'follow_up_at' => now('Asia/Dhaka')->toDateString()]);
        $quote->forceFill(['note' => 'Call 01712345678 soon',
            'status' => 'ring 01712345678'])->save();
        ContactMessage::create(['name' => 'Msg V120',
            'company' => 'Msg V120 Co', 'email' => 'msg120@example.com',
            'message' => 'Need mango'])
            ->forceFill(['status' => 'ring 01712345678'])->save();

        $category = Category::create(['name' => 'Veg V120']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'Mango V120', 'is_active' => true]);
        $product->forceFill(['stock_status' => 'call 01712345678'])->save();
        \App\Models\PriceNote::create(['product_id' => $product->id,
            'note' => 'Price call 01712345678', 'created_by' => $owner->id]);
        Shipment::create(['product' => 'Mango 01712345678',
            'country' => 'UK 01712345678', 'status' => 'planned',
            'note' => 'Call 01712345678 soon', 'created_by' => $owner->id]);

        // Onner owned quote er legacy note/status, contact
        // status, price note, stock, shipment — kichui raw na.
        $this->actingAs($other)->get('/sales/quotes')->assertOk()
            ->assertSee('Call Hidden soon')
            ->assertDontSee('01712345678');
        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('Hidden')
            ->assertSee('legacy:', false)
            ->assertDontSee('01712345678');

        // Owner nijer quote note raw dekhbe (edit form e lagbe).
        $this->actingAs($owner)->get('/sales/quotes')->assertOk()
            ->assertSee('Call 01712345678 soon');

        // Legacy stock token diye save cholbe, value bodlabe na.
        $token = \App\Support\ContactGuard::statusToken(
            'call 01712345678', Product::STOCK_STATUSES);
        $this->actingAs($other)->post(
            route('products.stock-status', $product->id),
            ['stock_status' => $token])->assertSessionHas('sales_status');
        $this->assertSame('call 01712345678',
            $product->fresh()->stock_status);
    }

    public function test_v120_future_followup_and_contact_hidden(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        $today = now('Asia/Dhaka')->toDateString();
        $this->quote(['company' => 'Now Follow V120',
            'follow_up_at' => $today]);
        $future = $this->quote(['company' => 'Future Follow V120',
            'follow_up_at' => $today]);
        $future->forceFill(['created_at' => now()->addDays(2)])->save();
        ContactMessage::create(['name' => 'Now Msg V120',
            'company' => 'Now Msg V120 Co', 'email' => 'now120@example.com',
            'status' => 'new', 'message' => 'Need mango']);
        ContactMessage::create(['name' => 'Future Msg V120',
            'company' => 'Future Msg V120 Co',
            'email' => 'future120@example.com',
            'status' => 'new', 'message' => 'Need mango'])
            ->forceFill(['created_at' => now()->addDay()])->save();

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('Now Follow V120')
            ->assertSee('Now Msg V120 Co')
            ->assertDontSee('Future Follow V120')
            ->assertDontSee('Future Msg V120 Co');
        // Exact-quote view teo future quote asbe na.
        $this->get('/sales/quotes?quote='.$future->id)->assertOk()
            ->assertDontSee('Future Follow V120');

        \Illuminate\Support\Facades\Auth::login($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $this->assertSame(1, $page->followUpTotal);
        $this->assertSame(1, $page->contactTotal);
    }

    public function test_v120_same_second_stale_stamp_blocked(): void
    {
        $this->travelTo(now('Asia/Dhaka')->setTime(12, 0));
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V120');
        $quote = $this->quote(['assigned_to' => $sales->id]);
        $stamp = \App\Support\StaleStamp::make($quote->fresh(),
            \App\Support\StaleStamp::QUOTE);
        // Ek-i second e onno change — updated_at same, hash alada.
        $quote->forceFill(['note' => 'Newer note V120'])->save();
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Stale overwrite V120',
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('quote_error');
        $this->assertSame('Newer note V120', $quote->fresh()->note);

        // Purono bare timestamp stamp ager motoi cholbe.
        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Bare stamp V120',
            'expected_updated_at' => $quote->fresh()
                ->updated_at->toDateTimeString(),
        ])->assertSessionHas('quote_status');
        $this->assertSame('Bare stamp V120', $quote->fresh()->note);

        $contact = ContactMessage::create(['name' => 'Msg V120',
            'email' => 'msg120@example.com', 'status' => 'new',
            'message' => 'Need mango']);
        $contactStamp = \App\Support\StaleStamp::make($contact->fresh(),
            \App\Support\StaleStamp::CONTACT);
        $contact->forceFill(['status' => 'read', 'read_at' => now()])->save();
        $this->post(route('contacts.status', $contact->id), [
            'status' => 'replied',
            'expected_updated_at' => $contactStamp,
        ])->assertSessionHas('quote_error');
        $this->assertSame('read', $contact->fresh()->status);

        $shipment = Shipment::create(['product' => 'Mango V120',
            'country' => 'Malaysia', 'status' => 'planned',
            'created_by' => $om->id]);
        $shipmentStamp = \App\Support\StaleStamp::make($shipment->fresh(),
            \App\Support\StaleStamp::SHIPMENT);
        $shipment->forceFill(['eta' => now('Asia/Dhaka')
            ->addDays(3)->toDateString()])->save();
        $this->actingAs($om)->post(route('shipments.update', $shipment->id), [
            'status' => 'packing',
            'expected_updated_at' => $shipmentStamp,
        ])->assertSessionHas('sales_error');
        $this->assertSame('planned', $shipment->fresh()->status);

        $category = Category::create(['name' => 'Veg V120']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'Chilli V120', 'is_active' => true]);
        $stockStamp = \App\Support\StaleStamp::make($product->fresh(),
            \App\Support\StaleStamp::STOCK);
        $product->forceFill(['stock_status' => 'available'])->save();
        $this->actingAs($sales)->post(
            route('products.stock-status', $product->id), [
                'stock_status' => 'low',
                'expected_updated_at' => $stockStamp,
            ])->assertSessionHas('sales_error');
        $this->assertSame('available', $product->fresh()->stock_status);
    }

    public function test_v120_contact_guard_letter_phone_and_comma_email(): void
    {
        foreach (['01712a345678', 'call 01712a345678 soon',
            '+880a1712345678', 'john@gmail,com',
            'mail john@gmail,com please'] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        foreach (['1200x800x600', 'Pack 1200x800x600 mm', '0.5kg',
            'Mango 120, 130, 140, 150', 'mango@1200,1300',
            'Price 1250, 1300, 1400'] as $ok) {
            $this->assertFalse(\App\Support\ContactGuard::contains($ok), $ok);
        }
        $this->assertSame('Call Hidden soon',
            \App\Support\ContactGuard::maskText('Call 01712a345678 soon'));
        $this->assertSame('Mail Hidden soon',
            \App\Support\ContactGuard::maskText('Mail john@gmail,com soon'));
        $this->assertSame('Size 1200x800x600',
            \App\Support\ContactGuard::maskText('Size 1200x800x600'));
    }

    public function test_v120_array_old_input_no_500(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        $quote = $this->quote(['assigned_to' => $sales->id]);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => ['x'],
        ])->assertSessionHasErrors('note');
        $this->assertIsNotArray(session('_old_input.note'));
        $this->get('/sales/quotes')->assertOk();

        $this->post(route('sales-target.store'), [
            'target_quotes' => ['5'],
        ])->assertSessionHasErrors('target_quotes');
        $this->get('/sales/sales-tools')->assertOk();
    }

    public function test_v120_proof_photo_link_kept_and_note_type(): void
    {
        Storage::fake('public');
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        $task = Task::create(['title' => 'Proof V120',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal']);

        $this->actingAs($sales)->post(route('tasks.submit-proof', $task->id), [
            'proof_photo' => UploadedFile::fake()->image('proof.jpg', 100, 100),
            'proof_url' => 'https://example.com/proof-v120',
            'proof_note' => 'Done V120',
        ])->assertSessionHas('task_status');
        $fresh = $task->fresh();
        $this->assertSame('photo', $fresh->proof_type);
        $this->assertStringContainsString('Done V120', $fresh->proof_note);
        $this->assertStringContainsString(
            'Link: https://example.com/proof-v120', $fresh->proof_note);

        $noteTask = Task::create(['title' => 'Note proof V120',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal']);
        $this->post(route('tasks.submit-proof', $noteTask->id), [
            'proof_note' => 'Only note V120',
        ])->assertSessionHas('task_status');
        $this->assertSame('note', $noteTask->fresh()->proof_type);
    }

    public function test_v120_nbsp_duplicate_quick_task_and_price_note(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        $other = $this->staffUser(StaffRole::ContentLead, 'Content V120');

        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => "Call\u{00A0}buyer V120", 'assigned_to' => $other->id,
        ])->assertSessionHas('task_status');
        $this->post(route('tasks.quick'), [
            'title' => 'Call buyer V120', 'assigned_to' => $other->id,
        ])->assertSessionHas('task_error');
        $this->assertSame(1, Task::where('assigned_to', $other->id)->count());

        $category = Category::create(['name' => 'Veg V120']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'Mango V120', 'is_active' => true]);
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id,
            'note' => "Mango\u{00A0}120 V120",
        ])->assertSessionHas('sales_status');
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Mango 120 V120',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, \App\Models\PriceNote::count());
    }

    public function test_v120_checklist_locked_in_review(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        $review = Task::create(['title' => 'Review V120',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $locked = \App\Models\TaskChecklist::create([
            'task_id' => $review->id, 'label' => 'Tick locked V120']);
        $open = Task::create(['title' => 'Open V120',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal']);
        $free = \App\Models\TaskChecklist::create([
            'task_id' => $open->id, 'label' => 'Tick open V120']);

        $this->actingAs($sales)->get('/sales')->assertOk()
            ->assertSee('Tick locked V120')
            ->assertSee('Tick open V120')
            ->assertSee(route('checklist.toggle', $free->id), false)
            ->assertDontSee(route('checklist.toggle', $locked->id), false);
    }

    public function test_v120_whatsapp_trunk_zero_countries(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        foreach ([
            '+972 0501234567', '+855 012345678', '+358 0401234567',
            '+93 0701234567', '+95 0912345678',
        ] as $i => $phone) {
            $this->quote(['company' => 'Trunk V120 '.$i, 'phone' => $phone]);
        }

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/972501234567', false)
            ->assertSee('wa.me/85512345678', false)
            ->assertSee('wa.me/358401234567', false)
            ->assertSee('wa.me/93701234567', false)
            ->assertSee('wa.me/95912345678', false)
            ->assertDontSee('wa.me/9720501234567', false)
            ->assertDontSee('wa.me/3580401234567', false);
    }

    public function test_v120_replied_confirm_present(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        ContactMessage::create(['name' => 'Msg V120',
            'company' => 'Msg V120 Co', 'email' => 'msg120@example.com',
            'status' => 'new', 'message' => 'Need mango']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('Mark replied? You cannot undo this.', false);
    }

    public function test_v120_target_month_guard(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V120');
        $month = now('Asia/Dhaka')->format('Y-m');
        // subMonth() Dec 31 e overflow kore December ei fire.
        $lastMonth = now('Asia/Dhaka')->subMonthNoOverflow()->format('Y-m');

        $this->actingAs($sales)->post(route('sales-target.store'), [
            'target_quotes' => '7', 'month' => $month,
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseHas('sales_targets', [
            'user_id' => $sales->id, 'month' => $month, 'target_quotes' => 7]);

        // Purono month er form notun month e target bosabe na,
        // input fire asbe.
        $this->post(route('sales-target.store'), [
            'target_quotes' => '9', 'month' => $lastMonth,
        ])->assertSessionHas('sales_error',
            'Month changed. Refresh the page.')
            ->assertSessionHasInput('target_quotes', '9');
        $this->assertDatabaseHas('sales_targets', [
            'user_id' => $sales->id, 'month' => $month, 'target_quotes' => 7]);

        $this->post(route('sales-target.store'), [
            'target_quotes' => '8', 'month' => '2026-13',
        ])->assertSessionHasErrors('month');

        // Month na pathale ager moto current month ei save.
        $this->post(route('sales-target.store'), [
            'target_quotes' => '8',
        ])->assertSessionHas('sales_status');
        $this->assertDatabaseHas('sales_targets', [
            'user_id' => $sales->id, 'month' => $month, 'target_quotes' => 8]);

        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('name="month" value="'.$month.'"', false);
    }

    public function test_v121_locked_quote_and_replied_contact_masked(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V121');
        $owner = $this->staffUser(StaffRole::SalesManager, 'Owner V121');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V121');
        $locked = $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'name' => 'Buyer 01712345678',
            'company' => 'Co buyer@example.com',
            'country' => 'UK 01712345678',
            'product_name' => 'Mango 01712345678',
            'quantity' => 500, 'unit' => 'kg 01712345678',
            'message' => 'Need mango call 01712345678 please',
            'follow_up_at' => now('Asia/Dhaka')->toDateString(),
        ]);
        $normal = $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'Normal Locked Co V121',
            'product_name' => 'Normal Mango V121',
        ]);
        $contact = ContactMessage::create([
            'name' => 'Msg 01712345678',
            'company' => 'MsgCo buyer@example.com',
            'country' => 'UK 01712345678',
            'email' => 'msgv121@example.com', 'status' => 'replied',
            'subject' => 'Order call 01712345678 now',
            'message' => 'Hello mail buyer@example.com please',
        ]);

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)->firstWhere('id', $locked->id);
        $this->assertFalse($row['can_edit']);
        $this->assertSame('Hidden', $row['company']);
        $this->assertSame('Hidden', $row['name']);
        $this->assertSame('Hidden', $row['country']);
        $this->assertSame('Hidden', $row['product']);
        $this->assertSame('Hidden', $row['quantity']);
        $this->assertSame('Need mango call Hidden please', $row['message']);
        $this->assertNull($row['email']);
        // Contact na thakle locked row o normal lekha dekhabe.
        $normalRow = collect($page->quotes)->firstWhere('id', $normal->id);
        $this->assertSame('Normal Locked Co V121', $normalRow['company']);
        $this->assertSame('Normal Mango V121', $normalRow['product']);
        $due = collect($page->dueFollowUps)->firstWhere('id', $locked->id);
        $this->assertSame('Hidden', $due['company']);
        $this->assertSame('Hidden', $due['product']);
        $this->assertNull($due['whatsapp']);
        $msg = collect($page->contacts)->firstWhere('id', $contact->id);
        $this->assertFalse($msg['can_edit']);
        $this->assertSame('Hidden', $msg['company']);
        $this->assertSame('Hidden', $msg['country']);
        $this->assertSame('Order call Hidden now', $msg['subject']);
        $this->assertSame('Hello mail Hidden please', $msg['message']);

        // Owner ar OM raw pabe.
        $this->actingAs($owner);
        $ownerPage = new \App\Filament\Staff\Pages\SalesQuotes;
        $ownerPage->mount();
        $ownerRow = collect($ownerPage->quotes)->firstWhere('id', $locked->id);
        $this->assertSame('Co buyer@example.com', $ownerRow['company']);
        $this->assertSame('Need mango call 01712345678 please',
            $ownerRow['message']);

        $this->actingAs($om);
        $omPage = new \App\Filament\Staff\Pages\SalesQuotes;
        $omPage->mount();
        $omMsg = collect($omPage->contacts)->firstWhere('id', $contact->id);
        $this->assertSame('MsgCo buyer@example.com', $omMsg['company']);
        $this->assertSame('Order call 01712345678 now', $omMsg['subject']);
    }

    public function test_v121_quote_search_oracle_locked_fields(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V121');
        $owner = $this->staffUser(StaffRole::SalesManager, 'Owner V121');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V121');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'name' => 'SecretnameV121', 'company' => 'GlobalcoV121',
            'country' => 'GlobalcountryV121',
            'product_name' => 'GlobalmangoV121',
            'email' => 'secretlockedv121@example.com',
            'phone' => '01799998888',
            'message' => 'secretmessageV121', 'note' => 'secretnoteV121',
        ]);
        $this->quote([
            'company' => 'OpencoV121', 'status' => 'new',
            'email' => 'secretopenv121@example.com',
        ]);
        $this->quote([
            'assigned_to' => $sales->id, 'status' => 'closed',
            'company' => 'ClosedcoV121',
            'email' => 'secretclosedv121@example.com',
        ]);

        $this->actingAs($sales);
        foreach (['secretlockedv121@example.com', 'secretnoteV121',
            'secretmessageV121', 'SecretnameV121', '01799998888'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))->assertOk()
                ->assertDontSee('GlobalcoV121');
        }
        // Company/product/country global search ei thakbe.
        foreach (['GlobalcoV121', 'GlobalmangoV121', 'GlobalcountryV121'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))->assertOk()
                ->assertSee('GlobalcoV121');
        }
        // Owner nai + open hole secret field o search hobe.
        $this->get('/sales/quotes?q='.urlencode('secretopenv121@example.com'))
            ->assertOk()->assertSee('OpencoV121');
        // Nijer holeo closed quote editable na.
        $this->get('/sales/quotes?q='.urlencode('secretclosedv121@example.com'))
            ->assertOk()->assertDontSee('ClosedcoV121');

        $this->actingAs($owner)
            ->get('/sales/quotes?q='.urlencode('secretlockedv121@example.com'))
            ->assertOk()->assertSee('GlobalcoV121');
        $this->actingAs($om)
            ->get('/sales/quotes?q='.urlencode('secretclosedv121@example.com'))
            ->assertOk()->assertSee('ClosedcoV121');
    }

    public function test_v121_legacy_masking_tools_and_home(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V121');
        $category = Category::create(['name' => 'Cat 01712345678']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Mango 01712345678', 'is_active' => true,
        ]);
        \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Price steady V121',
            'created_by' => $sales->id,
        ]);
        $legacy = Task::create([
            'title' => 'Legacy task V121', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'call_01712345678',
            'priority' => 'a@b.com', 'due_at' => now()->addDay(),
        ]);
        $normal = Task::create([
            'title' => 'Normal task V121', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'new',
            'priority' => 'normal', 'due_at' => now()->addDays(2),
        ]);
        GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer V121',
            'remind_on' => now('Asia/Dhaka')->addDay()->toDateString(),
            'type' => 'eid_01712345678', 'note' => 'Hi',
        ]);

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $row = collect($page->products)->firstWhere('id', $product->id);
        // V122: masked product name e id (duplicate bojhar jonno).
        $this->assertSame('Hidden #'.$product->id, $row['name']);
        $this->assertSame('Hidden', $row['category']);
        $this->assertSame('Hidden #'.$product->id,
            collect($page->productOptions)->firstWhere('id', $product->id)['name']);
        $this->assertSame('Hidden', $page->priceNotes[0]['product']);
        $this->assertSame('Hidden', $page->newPriceNote['product']);
        $calendarRow = collect($page->calendar)->flatten(1)
            ->firstWhere('title', 'Legacy task V121');
        $this->assertSame('Hidden', $calendarRow['status']);
        $this->assertSame('Hidden', $page->greetings[0]['type']);

        \Illuminate\Support\Facades\Auth::login($sales);
        $home = new \App\Filament\Staff\Pages\RoleOverview;
        $home->mount();
        $legacyRow = collect($home->myTasks)->firstWhere('id', $legacy->id);
        $this->assertStringStartsWith('legacy:', $legacyRow['status']);
        $this->assertSame('Hidden', $legacyRow['status_label']);
        $this->assertSame('Hidden', $legacyRow['priority']);
        // Known status jemon ache — blade compare kaj korbe.
        $normalRow = collect($home->myTasks)->firstWhere('id', $normal->id);
        $this->assertSame('new', $normalRow['status']);
        $this->assertSame('New', $normalRow['status_label']);
        $this->assertSame('Normal', $normalRow['priority']);
    }

    public function test_v121_delete_twice_invisible_optional_shipment_update(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V121');
        $other = $this->staffUser(StaffRole::SalesManager, 'Other V121');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V121');

        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Delete Buyer V121',
            'remind_on' => now('Asia/Dhaka')->addDay()->toDateString(),
            'type' => 'greeting',
        ]);
        // V147: onner reminder delete na-thaka row er motoi
        // "Already deleted" — existence oracle bondho.
        $this->actingAs($other)
            ->post(route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_status', 'Already deleted.');
        $this->assertDatabaseHas('greeting_reminders', ['id' => $reminder->id]);
        $this->actingAs($sales)
            ->post(route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_status', 'Reminder deleted.');
        $this->post(route('greeting-reminders.delete', $reminder->id))
            ->assertSessionHas('sales_status', 'Already deleted.');
        $this->assertSame(1, \App\Models\AuditLog::where(
            'action', 'greeting_reminder.deleted')->count());

        $category = Category::create(['name' => 'Veg V121']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V121',
            'is_active' => true,
        ]);
        $note = \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Delete note V121',
            'created_by' => $sales->id,
        ]);
        $this->actingAs($other)->post(route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status', 'Already deleted.');
        $this->assertDatabaseHas('price_notes', ['id' => $note->id]);
        $this->actingAs($sales)->post(route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status', 'Price note deleted.');
        $this->post(route('price-notes.delete', $note->id))
            ->assertSessionHas('sales_status', 'Already deleted.');
        $this->assertSame(1, \App\Models\AuditLog::where(
            'action', 'price_note.deleted')->count());

        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Invisible Ship V121',
            'country' => "\u{00A0}\u{200B}", 'status' => 'planned',
            'eta' => $eta, 'note' => "\u{00A0}\u{200B}",
        ])->assertSessionHas('sales_status');
        $shipment = Shipment::where('product', 'Invisible Ship V121')->first();
        $this->assertNotNull($shipment);
        $this->assertNull($shipment->country);
        $this->assertNull($shipment->note);
        // Faka country/note diye abar dile duplicate-i dhora hobe.
        $this->post(route('shipments.store'), [
            'product' => 'Invisible Ship V121', 'country' => '',
            'status' => 'planned', 'eta' => $eta, 'note' => '',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1,
            Shipment::where('product', 'Invisible Ship V121')->count());
        $this->post(route('shipments.update', $shipment->id), [
            'status' => 'packing', 'eta' => $eta,
        ])->assertSessionHas('sales_status');
        $this->assertSame('packing', $shipment->fresh()->status);

        $remindOn = now('Asia/Dhaka')->addDays(2)->toDateString();
        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Invisible Buyer V121', 'remind_on' => $remindOn,
            'type' => 'greeting', 'note' => "\u{00A0}\u{200B}",
        ])->assertSessionHas('sales_status');
        $saved = GreetingReminder::where('name', 'Invisible Buyer V121')->first();
        $this->assertNotNull($saved);
        $this->assertNull($saved->note);
        $this->post(route('greeting-reminders.store'), [
            'name' => 'Invisible Buyer V121', 'remind_on' => $remindOn,
            'type' => 'greeting', 'note' => '',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1,
            GreetingReminder::where('name', 'Invisible Buyer V121')->count());
    }

    public function test_v121_latest_price_note_and_bounded_counts(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V121');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V121');
        $category = Category::create(['name' => 'Veg V121']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V121',
            'is_active' => true,
        ]);
        $latest = \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Latest by time V121',
            'created_by' => $sales->id,
        ]);
        $latest->forceFill(['created_at' => now()->subHour()])->save();
        $backdated = \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Backdated later id V121',
            'created_by' => $sales->id,
        ]);
        $backdated->forceFill(['created_at' => now()->subDays(2)])->save();
        $future = \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Future note V121',
            'created_by' => $sales->id,
        ]);
        $future->forceFill(['created_at' => now()->addDay()])->save();

        $this->quote(['company' => 'Quoted Now V121', 'status' => 'quoted',
            'assigned_to' => $sales->id]);
        $futureQuote = $this->quote(['company' => 'Quoted Future V121',
            'status' => 'quoted', 'assigned_to' => $sales->id]);
        $futureQuote->forceFill(['created_at' => now()->addDay()])->save();

        $task = Task::create([
            'title' => 'Qa V121', 'assigned_to' => $sales->id,
            'assigned_by' => $om->id, 'status' => 'rework',
            'priority' => 'normal',
        ]);
        foreach ([4, 9, 0] as $score) {
            \App\Models\QaReview::create([
                'task_id' => $task->id, 'reviewer_id' => $om->id,
                'decision' => 'rework', 'score' => $score,
            ]);
        }
        $futureReview = \App\Models\QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $om->id,
            'decision' => 'approved', 'score' => 5,
        ]);
        $futureReview->forceFill(['created_at' => now()->addDay()])->save();

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $row = collect($page->products)->firstWhere('id', $product->id);
        $this->assertSame('Latest by time V121', $row['price_note']);
        $this->assertSame($latest->id, $row['price_note_id']);
        $this->assertSame(1, $page->target['quoted']);
        $this->assertSame('4.0 / 5', $page->scorecard['quality_label']);
    }

    public function test_v121_whatsapp_sg_pl_and_progressbar_aria(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V121');
        $salesTwo = $this->staffUser(StaffRole::SalesManager, 'Sales Two V121');
        foreach ([
            ['+65 01234567', 'Sg Trunk V121'],
            ['+48 012345678', 'Pl Trunk V121'],
            ['+65 91234567', 'Sg Ok V121'],
            ['+48 512345678', 'Pl Ok V121'],
        ] as [$phone, $company]) {
            $this->quote(['phone' => $phone, 'company' => $company]);
        }

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/6591234567', false)
            ->assertSee('wa.me/48512345678', false)
            ->assertDontSee('wa.me/6501234567', false)
            ->assertDontSee('wa.me/651234567', false)
            ->assertDontSee('wa.me/48012345678', false)
            ->assertDontSee('wa.me/4812345678', false);

        \App\Models\SalesTarget::create(['user_id' => $sales->id,
            'month' => now('Asia/Dhaka')->format('Y-m'), 'target_quotes' => 1]);
        foreach ([1, 2] as $i) {
            $this->quote(['company' => 'V121 Closed '.$i, 'status' => 'closed',
                'assigned_to' => $sales->id, 'closed_at' => now()]);
        }
        $this->get('/sales/sales-tools')->assertOk()
            ->assertSee('(200%)')
            ->assertSee('aria-valuenow="200" aria-valuemin="0" aria-valuemax="200"', false);

        \App\Models\SalesTarget::create(['user_id' => $salesTwo->id,
            'month' => now('Asia/Dhaka')->format('Y-m'), 'target_quotes' => 2]);
        $this->quote(['company' => 'V121 Closed Two', 'status' => 'closed',
            'assigned_to' => $salesTwo->id, 'closed_at' => now()]);
        $this->actingAs($salesTwo)->get('/sales/sales-tools')->assertOk()
            ->assertSee('(50%)')
            ->assertSee('aria-valuenow="50" aria-valuemin="0" aria-valuemax="100"', false);
    }

    public function test_v122_counts_legacy_status_and_company_search_oracle(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V122');
        $owner = $this->staffUser(StaffRole::SalesManager, 'Owner V122');
        $locked = $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'Co 01799998888', 'product_name' => 'OracleMangoV122',
            'email' => 'oracle122@example.com', 'phone' => '01711112222',
        ]);
        $legacy = $this->quote(['company' => 'Legacy Status Co']);
        $legacy->forceFill(['status' => 'ring 01799998888'])->save();

        // Legacy status counts key hisebe snapshot e jabe na.
        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $this->assertSame(['new', 'reviewing', 'quoted', 'closed'],
            array_keys($page->counts));
        $this->get('/sales/quotes')->assertOk()->assertDontSee('01799998888');

        // Company te thaka phone diye locked quote khuje paoa jabe na.
        $this->get('/sales/quotes?q=01799998888')->assertOk()
            ->assertDontSee('OracleMangoV122');
        // Owner nije khujle pabe; company name search sobar jonno thakbe.
        $this->actingAs($owner)->get('/sales/quotes?q=01799998888')
            ->assertOk()->assertSee('OracleMangoV122');
        $this->actingAs($sales)->get('/sales/quotes?q=OracleMangoV122')
            ->assertOk()->assertSee('OracleMangoV122');
    }

    public function test_v122_public_quote_correction_and_email_case_dedupe(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $payload = [
            'name' => 'Correct Buyer', 'company' => 'Correct Co',
            'email' => 'Correct@Example.com', 'phone' => '01712345678',
            'country' => 'Canada', 'quantity' => '500', 'unit' => 'kg',
            'message' => 'Weekly supply please',
        ];
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        // Hubhu same, sudhu email case alada — duplicate na.
        $this->post(route('request-quote.submit'),
            array_merge($payload, ['email' => 'correct@example.com']))
            ->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::count());

        // Phone thik kore abar pathale correction save hobe.
        $this->post(route('request-quote.submit'),
            array_merge($payload, ['phone' => '01812345678']))
            ->assertSessionHas('status');
        $this->assertSame(2, QuoteRequest::count());
        $this->assertDatabaseHas('quote_requests', ['phone' => '01812345678']);
    }

    public function test_v122_public_quote_visible_and_phone_guards(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $base = [
            'name' => 'Guard Buyer', 'email' => 'guard122@example.com',
            'country' => 'Canada', 'quantity' => '500', 'unit' => 'kg',
        ];
        $this->post(route('request-quote.submit'), array_merge($base, [
            'name' => "\u{00A0}\u{200B}", 'country' => "\u{200B}",
            'phone' => 'call-me',
        ]))->assertSessionHasErrors(['name', 'country', 'phone']);
        $this->assertSame(0, QuoteRequest::count());

        // Bangla digit phone cholbe, ASCII hoye save hobe.
        $this->post(route('request-quote.submit'), array_merge($base, [
            'phone' => '০১৭১২৩৪৫৬৭৮',
        ]))->assertSessionHas('status');
        $this->assertDatabaseHas('quote_requests', ['phone' => '01712345678']);
    }

    public function test_v122_payslip_legacy_month_and_show_more(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Slip V122');
        $badRun = PayrollRun::create(['month' => '2026-13', 'status' => 'released']);
        Payslip::create(['payroll_run_id' => $badRun->id,
            'user_id' => $sales->id, 'basic' => 1000, 'net' => 1000,
            'status' => 'released']);
        $this->actingAs($sales)->get('/sales/my-payslip')->assertOk()
            ->assertSee('2026-13')->assertDontSee('Jan 2027');

        $garbageRun = PayrollRun::create(['month' => 'garbage', 'status' => 'released']);
        Payslip::create(['payroll_run_id' => $garbageRun->id,
            'user_id' => $sales->id, 'basic' => 1000, 'net' => 1000,
            'status' => 'released']);
        $this->get('/sales/my-payslip')->assertOk();

        // 24 er beshi slip hole purono gula show more e asbe.
        for ($i = 0; $i < 25; $i++) {
            $month = \Carbon\Carbon::create(2024, 1, 1)->addMonths($i)
                ->format('Y-m');
            $run = PayrollRun::create(['month' => $month, 'status' => 'released']);
            Payslip::create(['payroll_run_id' => $run->id,
                'user_id' => $sales->id, 'basic' => 1000, 'net' => 1000,
                'status' => 'released']);
        }
        $this->get('/sales/my-payslip')->assertOk()
            ->assertDontSee('Jan 2024')
            ->assertSee('aria-label="Show more payslips"', false);
        $this->get('/sales/my-payslip?payslips=all')->assertOk()
            ->assertSee('Jan 2024');
    }

    public function test_v122_legacy_amount_null_and_note_save(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Amount V122');
        $quote = $this->quote(['assigned_to' => $sales->id, 'status' => 'quoted']);
        $quote->forceFill(['amount' => 0])->save();

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)->firstWhere('id', $quote->id);
        $this->assertNotNull($row);
        $this->assertNull($row['amount']);

        // Note-only save amount gt:0 te atke jabe na.
        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Note after legacy amount', 'amount' => '',
        ])->assertSessionHas('quote_status');
        $this->assertSame('Note after legacy amount', $quote->fresh()->note);
    }

    public function test_v122_proof_url_credentials_rejected(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Proof V122');
        $task = Task::create(['title' => 'Proof link task',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal']);

        $this->actingAs($sales)->post(route('tasks.submit-proof', $task->id), [
            'proof_url' => 'https://user:pass@example.com/proof',
        ])->assertSessionHas('task_error');
        $this->assertSame('in_progress', $task->fresh()->status);
        $this->assertNull($task->fresh()->proof_url);

        $this->post(route('tasks.submit-proof', $task->id), [
            'proof_url' => 'https://example.com/proof',
        ])->assertSessionHas('task_status');
        $this->assertSame('submitted', $task->fresh()->status);
    }

    public function test_v122_close_unowned_quote_audit_has_owner(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Closer V122');
        $quote = $this->quote(['assigned_to' => null, 'status' => 'quoted']);

        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);

        $audit = \App\Models\AuditLog::where('action', 'quote.status_updated')
            ->latest('id')->firstOrFail();
        $this->assertNull($audit->before['assigned_to']);
        $this->assertSame($sales->id, $audit->after['assigned_to']);
    }

    public function test_v122_home_due_year_progress_clamp_and_labels(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Home V122');
        $task = Task::create(['title' => 'Year boundary task',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal',
            'due_at' => '2027-01-02 04:00:00']);
        $task->forceFill(['progress_percent' => 150])->save();

        $this->actingAs($sales)->get('/sales')->assertOk()
            ->assertSee('02 Jan 2027')
            ->assertSee('Progress 100%')
            ->assertDontSee('150%')
            ->assertSee('name="proof_note" maxlength="2000"', false);

        // Show more link gula alada aria-label pabe.
        for ($i = 0; $i < 21; $i++) {
            ContactMessage::create(['name' => 'Msg '.$i,
                'email' => 'msg'.$i.'@example.com', 'subject' => 'Hi '.$i,
                'message' => 'Hello', 'status' => 'new']);
        }
        $this->get('/sales/quotes')->assertOk()
            ->assertSee('aria-label="Show more contact messages"', false);
    }

    public function test_v122_shipment_eta_arrival_and_hidden_product_ids(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Tools V122');
        Shipment::create(['product' => 'Delivered Mango V122',
            'country' => 'United Kingdom', 'status' => 'delivered',
            'eta' => '2027-01-10', 'arrival_date' => '2027-01-12']);
        $category = Category::create(['name' => 'V122 Category']);
        $one = Product::create(['category_id' => $category->id, 'name' => 'Mango 01711111111',
            'is_active' => true]);
        $two = Product::create(['category_id' => $category->id, 'name' => 'Chilli 01722222222',
            'is_active' => true]);

        $this->actingAs($sales)->get('/sales/sales-tools')->assertOk()
            ->assertSee('ETA 10 Jan 2027')
            ->assertSee('Arrival 12 Jan 2027')
            ->assertSee('Hidden #'.$one->id)
            ->assertSee('Hidden #'.$two->id)
            ->assertDontSee('01711111111')
            ->assertDontSee('01722222222');
    }


    public function test_v123_locked_quote_amount_hidden(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $owner = $this->staffUser(StaffRole::SalesManager, 'Owner V123');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V123');
        $locked = $this->quote(['assigned_to' => $owner->id,
            'status' => 'quoted', 'company' => 'Locked Amount V123',
            'amount' => '9876.54', 'currency' => 'USD']);
        $closedOwned = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed', 'company' => 'Closed Own V123',
            'amount' => '1111.11', 'currency' => 'USD']);
        $closedUnowned = $this->quote(['assigned_to' => null,
            'status' => 'closed', 'company' => 'Closed Free V123',
            'amount' => '2222.22', 'currency' => 'USD']);
        $openUnowned = $this->quote(['assigned_to' => null,
            'status' => 'new', 'company' => 'Open Free V123',
            'amount' => '3333.33', 'currency' => 'USD']);

        // Onner locked + owner chara closed: amount null,
        // currency default. Nijer closed + khola unowned: dekha jabe.
        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $rows = collect($page->quotes)->keyBy('id');
        $this->assertNull($rows[$locked->id]['amount']);
        $this->assertSame('BDT', $rows[$locked->id]['currency']);
        $this->assertSame('1111.11', $rows[$closedOwned->id]['amount']);
        $this->assertSame('USD', $rows[$closedOwned->id]['currency']);
        $this->assertNull($rows[$closedUnowned->id]['amount']);
        $this->assertSame('BDT', $rows[$closedUnowned->id]['currency']);
        $this->assertSame('3333.33', $rows[$openUnowned->id]['amount']);
        $this->get('/sales/quotes')->assertOk()
            ->assertDontSee('9,876.54')->assertDontSee('2,222.22')
            ->assertSee('1,111.11');

        // Owner ar OM locked quote er amount dekhbe.
        $this->actingAs($owner)->get('/sales/quotes')->assertOk()
            ->assertSee('9,876.54');
        $this->actingAs($om);
        $omPage = new \App\Filament\Staff\Pages\SalesQuotes;
        $omPage->mount();
        $this->assertSame('9876.54',
            collect($omPage->quotes)->firstWhere('id', $locked->id)['amount']);
    }

    public function test_v123_public_quote_future_row_and_phone_digits_dedupe(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $payload = [
            'name' => 'Future Buyer V123', 'company' => 'Future Co V123',
            'email' => 'Future123@Example.com',
            'phone' => '+880 1712-345678', 'country' => 'Canada',
            'quantity' => '500', 'unit' => 'kg',
            'message' => 'Weekly supply V123',
        ];
        // Future created_at row asol lead kheye felbe na.
        $future = QuoteRequest::create(array_merge($payload, [
            'email' => 'future123@example.com', 'status' => 'new',
        ]));
        $future->forceFill(['created_at' => now()->addDays(2)])->save();

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        $this->assertSame(2, QuoteRequest::count());

        // Phone separator, email case, quantity format alada
        // holeo ek-i request — duplicate.
        $this->post(route('request-quote.submit'), array_merge($payload, [
            'email' => 'future123@example.com',
            'phone' => '8801712345678', 'quantity' => '500.00',
        ]))->assertSessionHas('status');
        $this->assertSame(2, QuoteRequest::count());

        // Phone digit bodlale correction save hobe.
        $this->post(route('request-quote.submit'), array_merge($payload, [
            'phone' => '8801812345678',
        ]))->assertSessionHas('status');
        $this->assertSame(3, QuoteRequest::count());
    }

    public function test_v123_quote_details_already_saved_not_oracle(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $owner = $this->staffUser(StaffRole::SalesManager, 'Owner V123');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V123');
        $locked = $this->quote(['assigned_to' => $owner->id,
            'status' => 'quoted', 'note' => 'Secret note V123']);

        // Exact note guess korleo onner quote e success na;
        // bhul guess eo ek-i error (oracle na).
        $this->actingAs($sales)->post(route('quotes.details', $locked->id), [
            'note' => 'Secret note V123',
        ])->assertSessionHas('quote_error',
            'This quote has another owner. Ask OM to reassign.');
        $this->post(route('quotes.details', $locked->id), [
            'note' => 'Wrong guess V123',
        ])->assertSessionHas('quote_error',
            'This quote has another owner. Ask OM to reassign.');

        // Owner chara closed quote eo exact note success na.
        $closedFree = $this->quote(['assigned_to' => null,
            'status' => 'closed', 'note' => 'Closed secret V123']);
        $this->post(route('quotes.details', $closedFree->id), [
            'note' => 'Closed secret V123',
        ])->assertSessionHas('quote_error',
            'Closed quote is locked; ask OM.');

        // Owner closed double submit success, bodlate gele lock.
        $closedOwn = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed', 'note' => 'Own closed V123']);
        $this->post(route('quotes.details', $closedOwn->id), [
            'note' => 'Own closed V123',
        ])->assertSessionHas('quote_status', 'Quote note already saved.');
        $this->post(route('quotes.details', $closedOwn->id), [
            'note' => 'Changed closed V123',
        ])->assertSessionHas('quote_error',
            'Closed quote is locked; ask OM.');

        // OM already-saved success ager motoi.
        $this->actingAs($om)->post(route('quotes.details', $locked->id), [
            'note' => 'Secret note V123',
        ])->assertSessionHas('quote_status', 'Quote note already saved.');
    }

    public function test_v123_stock_flash_masks_product_name(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $category = Category::create(['name' => 'V123 Category']);
        $hidden = Product::create(['category_id' => $category->id,
            'name' => 'Mango 01711111111', 'is_active' => true]);
        $plain = Product::create(['category_id' => $category->id,
            'name' => 'Plain Mango V123', 'is_active' => true]);

        $this->actingAs($sales)->post(
            route('products.stock-status', $hidden->id),
            ['stock_status' => 'available'])
            ->assertSessionHas('sales_status',
                'Stock status saved: Hidden #'.$hidden->id.'.');
        $this->post(route('products.stock-status', $plain->id),
            ['stock_status' => 'available'])
            ->assertSessionHas('sales_status',
                'Stock status saved: Plain Mango V123.');
    }

    public function test_v123_whatsapp_trunk_zero_more_countries(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123 WA');
        foreach ([
            '+886 0912345678', '+856 02012345678', '+212 0612345678',
            '+233 0241234567', '+86 013812345678',
        ] as $i => $phone) {
            $this->quote(['company' => 'Trunk V123 '.$i, 'phone' => $phone]);
        }

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/886912345678', false)
            ->assertSee('wa.me/8562012345678', false)
            ->assertSee('wa.me/212612345678', false)
            ->assertSee('wa.me/233241234567', false)
            ->assertSee('wa.me/8613812345678', false)
            ->assertDontSee('wa.me/8860912345678', false)
            ->assertDontSee('wa.me/85602012345678', false)
            ->assertDontSee('wa.me/2120612345678', false)
            ->assertDontSee('wa.me/2330241234567', false)
            ->assertDontSee('wa.me/86013812345678', false);
    }

    public function test_v123_quick_task_double_submit_single_row(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $worker = $this->staffUser(StaffRole::ContentLead, 'Worker V123');

        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => 'Quick lock V123', 'assigned_to' => $worker->id,
        ])->assertSessionHas('task_status');
        $this->post(route('tasks.quick'), [
            'title' => 'Quick lock V123', 'assigned_to' => $worker->id,
        ])->assertSessionHas('task_error',
            'This open task is already saved for this person.');
        $this->assertSame(1,
            Task::where('title', 'Quick lock V123')->count());
    }

    public function test_v123_delete_message_fresh_row_and_single_audit(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V123');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($sales, $om);
        $mine = $service->send($sales, $direct, 'Delete fresh V123');

        // Sender DB te bodle geche — stale model diye delete na.
        Message::whereKey($mine->id)->update(['sender_id' => $om->id]);
        try {
            $service->deleteMessage($sales, $mine);
            $this->fail('Stale sender must not delete.');
        } catch (\DomainException $e) {
            $this->assertSame('You can only delete your own messages.',
                $e->getMessage());
        }
        $this->assertNotNull(Message::find($mine->id));
        $this->assertSame(0, \App\Models\AuditLog::where(
            'action', 'message.deleted')->count());

        // Asol sender delete korbe; ditiyo bar chupchap,
        // audit ekta-i.
        $service->deleteMessage($om, $mine);
        $service->deleteMessage($om, $mine);
        $this->assertNull(Message::find($mine->id));
        $this->assertNotNull(
            Message::withTrashed()->find($mine->id)->deleted_at);
        $this->assertSame(1, \App\Models\AuditLog::where(
            'action', 'message.deleted')->count());
    }

    public function test_v123_future_price_note_does_not_block_readd(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $category = Category::create(['name' => 'V123 Category']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'Mango V123', 'is_active' => true]);
        $future = \App\Models\PriceNote::create([
            'product_id' => $product->id, 'note' => 'Price steady V123',
            'created_by' => $sales->id,
        ]);
        $future->forceFill(['created_at' => now()->addDay()])->save();

        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Price steady V123',
        ])->assertSessionHas('sales_status');
        $this->assertSame(2, \App\Models\PriceNote::count());

        // Ekhon asol note ache — abar dile duplicate.
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Price steady V123',
        ])->assertSessionHas('sales_error');
        $this->assertSame(2, \App\Models\PriceNote::count());
    }

    public function test_v123_legacy_task_manager_can_cancel(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V123');
        $task = Task::create(['title' => 'Legacy stuck V123',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'legacy_open_v123', 'priority' => 'normal']);

        // Home e open count hoto.
        \Illuminate\Support\Facades\Auth::login($sales);
        $home = new \App\Filament\Staff\Pages\RoleOverview;
        $home->mount();
        $this->assertSame(1, $home->openTasks);

        $tasks = app(\App\Services\TaskService::class);
        // Assignee cancel parbe na, OM onno move o parbe na.
        try {
            $tasks->transition($sales, $task, 'cancelled');
            $this->fail('Assignee must not cancel.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Only the Operation Manager', $e->getMessage());
        }
        try {
            $tasks->transition($om, $task->fresh(), 'accepted');
            $this->fail('Legacy task must not move to accepted.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString(
                'Task cannot move from legacy_open_v123', $e->getMessage());
        }
        $this->assertSame('legacy_open_v123', $task->fresh()->status);

        // OM legacy -> cancelled parbe, home count nambe.
        $tasks->transition($om, $task->fresh(), 'cancelled');
        $this->assertSame('cancelled', $task->fresh()->status);
        \Illuminate\Support\Facades\Auth::login($sales);
        $homeAfter = new \App\Filament\Staff\Pages\RoleOverview;
        $homeAfter->mount();
        $this->assertSame(0, $homeAfter->openTasks);
    }

    public function test_v123_stale_stamp_null_updated_at_hash_only(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V123');
        $quote = $this->quote(['assigned_to' => $sales->id,
            'status' => 'quoted', 'note' => 'Legacy stamp V123']);
        $quote->forceFill(['updated_at' => null])->save();
        $this->assertNull($quote->fresh()->updated_at);

        $stamp = \App\Support\StaleStamp::make($quote->fresh(),
            \App\Support\StaleStamp::QUOTE);
        $this->assertNotNull($stamp);
        $this->assertStringStartsWith('legacy|', $stamp);
        $this->assertFalse(\App\Support\StaleStamp::isStale(
            $stamp, $quote->fresh(), \App\Support\StaleStamp::QUOTE));

        // Field bodlale (updated_at ekhono null) stale dhora porbe.
        $quote->forceFill(['note' => 'Changed V123',
            'updated_at' => null])->save();
        $this->assertTrue(\App\Support\StaleStamp::isStale(
            $stamp, $quote->fresh(), \App\Support\StaleStamp::QUOTE));
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Stale overwrite V123',
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('quote_error',
            'This quote changed. Refresh the page, then save again.');
        $this->assertSame('Changed V123', $quote->fresh()->note);

        // Fresh stamp diye save cholbe.
        $freshStamp = \App\Support\StaleStamp::make($quote->fresh(),
            \App\Support\StaleStamp::QUOTE);
        $this->post(route('quotes.details', $quote->id), [
            'note' => 'Fresh save V123',
            'expected_updated_at' => $freshStamp,
        ])->assertSessionHas('quote_status');
        $this->assertSame('Fresh save V123', $quote->fresh()->note);
    }

    public function test_v124_whatsapp_trunk_no_trunk_and_fixed_length(): void
    {
        // V124: Croatia/Ukraine/Romania trunk 0 strip hoto na;
        // Spain/Portugal/Greece e trunk nai bole vul wa.me
        // hoto; UK/France fixed length ar NANP rule chilo na.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V124');
        foreach ([
            '+385 091 234 5678', '+380 050 123 4567',
            '+40 0721 234 567', '+34 0612 345 678',
            '+351 0912 345 678', '+30 0691 234 5678',
            '+1 415 555 0132', '+1 0415 555 0132',
            '+1 415 155 0132', '+44 7700 90012',
            '+44 7700 9001234', '+33 6 12 34 56 78',
            '+33 69876543',
        ] as $phone) {
            $this->quote(['phone' => $phone]);
        }

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('wa.me/385912345678', false)
            ->assertSee('wa.me/380501234567', false)
            ->assertSee('wa.me/40721234567', false)
            ->assertSee('wa.me/14155550132', false)
            ->assertSee('wa.me/33612345678', false)
            ->assertDontSee('wa.me/340612345678', false)
            ->assertDontSee('wa.me/3510912345678', false)
            ->assertDontSee('wa.me/3006912345678', false)
            ->assertDontSee('wa.me/104155550132', false)
            ->assertDontSee('wa.me/14151550132', false)
            ->assertDontSee('wa.me/44770090012', false)
            ->assertDontSee('wa.me/4477009001234', false)
            ->assertDontSee('wa.me/3369876543', false);
    }

    public function test_v124_duplicate_select_names_and_locked_follow_up(): void
    {
        // V124: ek-i namer owner/product select e alada
        // bojha jeto na; locked quote er follow-up date
        // snapshot e jeto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Same Name V124');
        $twin = $this->staffUser(StaffRole::SalesManager, 'Same Name V124');
        $unique = $this->staffUser(StaffRole::SalesManager, 'Unique V124');
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        $mine = $this->quote(['assigned_to' => $sales->id,
            'follow_up_at' => $tomorrow]);
        $locked = $this->quote(['assigned_to' => $twin->id,
            'follow_up_at' => $tomorrow]);

        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $ownerNames = array_column($page->owners, 'name', 'id');
        $this->assertSame('Same Name V124 #'.$sales->id, $ownerNames[$sales->id]);
        $this->assertSame('Same Name V124 #'.$twin->id, $ownerNames[$twin->id]);
        $this->assertSame('Unique V124', $ownerNames[$unique->id]);
        $quotes = array_column($page->quotes, null, 'id');
        $this->assertSame($tomorrow, $quotes[$mine->id]['follow_up_at']);
        $this->assertNull($quotes[$locked->id]['follow_up_at']);

        $category = Category::create(['name' => 'Vegetables V124']);
        $first = Product::create(['category_id' => $category->id,
            'name' => 'Twin chilli V124', 'is_active' => true]);
        $second = Product::create(['category_id' => $category->id,
            'name' => 'Twin chilli V124', 'is_active' => true]);
        $solo = Product::create(['category_id' => $category->id,
            'name' => 'Solo chilli V124', 'is_active' => true]);
        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $options = array_column($tools->productOptions, 'name', 'id');
        $this->assertSame('Twin chilli V124 #'.$first->id, $options[$first->id]);
        $this->assertSame('Twin chilli V124 #'.$second->id, $options[$second->id]);
        $this->assertSame('Solo chilli V124', $options[$solo->id]);
    }

    public function test_v124_future_created_closed_count_and_payslip_month_mask(): void
    {
        // V124: future created_at closed quote target/weekly
        // count e asto; legacy payslip month e email thakle
        // heading e raw jeto.
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V124b');
        $normal = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed']);
        $normal->forceFill(['closed_at' => now()])->save();
        $future = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed']);
        $future->forceFill(['created_at' => now()->addDay(),
            'closed_at' => now()])->save();

        $this->actingAs($sales);
        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $this->assertSame(1, $tools->target['closed']);
        $this->assertSame(1, $tools->weekly['quotes_closed']);

        $run = PayrollRun::create(['month' => 'a@b.com',
            'status' => 'released']);
        Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $sales->id, 'basic' => 30000,
            'net' => 30000, 'status' => 'released']);
        $payslip = new \App\Filament\Staff\Pages\MyPayslip;
        $payslip->mount();
        $this->assertSame('Hidden', $payslip->payslips[0]['month']);
        $this->get('/sales/my-payslip')->assertOk()
            ->assertDontSee('a@b.com');
    }

    public function test_v124_same_status_and_future_quote_not_false_success(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');
        $other = $this->staffUser(StaffRole::SalesManager, 'Sales Two');

        // Onner owned quote e same status direct POST e
        // false success na, lock error.
        $owned = $this->quote(['assigned_to' => $other->id,
            'status' => 'reviewing']);
        $this->actingAs($sales)->post(route('quotes.status', $owned->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_error')
            ->assertSessionMissing('quote_status');

        // Owner nijer closed quote e double submit success.
        $closed = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed']);
        $this->actingAs($sales)->post(route('quotes.status', $closed->id), [
            'status' => 'closed',
        ])->assertSessionHas('quote_status');

        // Future created_at quote status/assign/details badha.
        $future = $this->quote();
        $future->forceFill(['created_at' => now()->addDay(),
            'updated_at' => now()->addDay()])->save();
        $this->actingAs($sales)->post(route('quotes.status', $future->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_error');
        $this->actingAs($sales)->post(route('quotes.assign', $future->id), [
            'assigned_to' => $sales->id,
        ])->assertSessionHas('quote_error');
        $this->actingAs($sales)->post(route('quotes.details', $future->id), [
            'note' => 'Hello',
        ])->assertSessionHas('quote_error');
        $this->assertSame('new', $future->fresh()->status);
        $this->assertNull($future->fresh()->assigned_to);

        // Future contact message replied kora jabe na.
        $contact = ContactMessage::create([
            'name' => 'Visitor', 'email' => 'v@example.com',
            'message' => 'Hi', 'status' => 'new',
        ]);
        $contact->forceFill(['created_at' => now()->addDay(),
            'updated_at' => now()->addDay()])->save();
        $this->actingAs($sales)->post(
            route('contacts.status', $contact->id),
            ['status' => 'replied'],
        )->assertSessionHas('quote_error');
        $this->assertSame('new', $contact->fresh()->status);
    }

    public function test_v125_legacy_closed_status_locked_and_no_fake_closed_at(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V125');
        $quote = $this->quote(['assigned_to' => $sales->id]);
        // Legacy row: case variant + closed_at null (direct DB).
        \Illuminate\Support\Facades\DB::table('quote_requests')
            ->where('id', $quote->id)
            ->update(['status' => 'Closed', 'closed_at' => null]);
        $this->actingAs($sales)->post(route('quotes.status', $quote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_error');
        $this->assertSame('Closed', $quote->fresh()->status);

        // OM note edit e closed_at ajker stamp bosbe na, status
        // canonical hobe.
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V125');
        $fresh = $quote->fresh();
        $fresh->note = 'Checked';
        $fresh->save();
        $this->assertSame('closed', $fresh->fresh()->status);
        $this->assertNull($fresh->fresh()->closed_at);
    }

    public function test_v125_tel_and_whatsapp_length_guards(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Tel');
        $mk = fn (string $phone) => $this->quote([
            'assigned_to' => $sales->id, 'phone' => $phone,
            'company' => 'Co '.$phone]);
        $uk = $mk('+44 (0)7700 900123');
        $localUk = $mk('07700 900123');
        $indiaBad = $mk('+91 98765 432100');
        $indiaOk = $mk('+91 98765 43210');
        \Illuminate\Support\Facades\Auth::login($sales);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $byId = collect($page->quotes)->keyBy('id');
        $this->assertSame('+447700900123', $byId[$uk->id]['tel']);
        // V166: country (UK) jana thakle bare local eo
        // Call button thakbe — age null chilo.
        $this->assertSame('+447700900123', $byId[$localUk->id]['tel']);
        $this->assertNull($byId[$indiaBad->id]['whatsapp']);
        $this->assertSame('919876543210', $byId[$indiaOk->id]['whatsapp']);
    }

    public function test_v125_stock_double_submit_success_and_duplicate_people(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Same Name');
        $other = $this->staffUser(StaffRole::BusinessDevelopment, 'Same Name');
        $category = Category::create(['name' => 'Veg V125']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Chilli V125',
            'is_active' => true,
        ]);
        $product->forceFill(['stock_status' => 'available'])->save();
        $payload = ['stock_status' => $product->stock_status,
            'expected_updated_at' => 'stale-stamp'];
        $this->actingAs($sales)->post(
            route('products.stock-status', $product->id), $payload)
            ->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');

        \Illuminate\Support\Facades\Auth::login($sales);
        $page = new \App\Filament\Staff\Pages\RoleOverview;
        $page->mount();
        $names = collect($page->people)->pluck('name')->all();
        $this->assertContains('Same Name (me) #'.$sales->id, $names);
        $this->assertContains('Same Name #'.$other->id, $names);
        $this->assertStringNotContainsString('nearest deadline', $page->focus);
    }


    public function test_v126_legacy_closed_locked_and_contact_correction_kept(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager);
        $quote = \App\Models\QuoteRequest::create([
            'name' => 'Buyer', 'email' => 'b@example.com', 'country' => 'UK',
            'quantity' => 10, 'unit' => 'kg', 'status' => ' Closed ',
        ]);
        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
        ])->assertSessionHas('quote_error');
        $this->assertNull($quote->fresh()->assigned_to);

        $payload = ['name' => 'Buyer', 'company' => 'Co', 'country' => 'UK',
            'email' => 'c@example.com', 'phone' => '07700 900123',
            'products' => 'Mango', 'message' => 'Hello'];
        $this->post(route('contact.submit'), $payload)->assertSessionHas('status');
        $this->post(route('contact.submit'),
            array_merge($payload, ['phone' => '+44 7700.900.124']))
            ->assertSessionHas('status');
        $this->assertSame(2, \App\Models\ContactMessage::count());
        $this->post(route('contact.submit'),
            array_merge($payload, ['email' => 'd@example.com', 'phone' => 'call-me']))
            ->assertSessionHasErrors('phone');
    }


    public function test_v127_legacy_shipment_and_quote_counts_and_bangla_phone(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $shipment = \App\Models\Shipment::create(['product' => 'Mango',
            'country' => 'UK', 'status' => 'Delivered', 'created_by' => $om->id]);
        // V131: model save e status canonical hoy — legacy row raw bosao.
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $shipment->id)->update(['status' => 'Delivered']);
        $this->actingAs($om)->post(route('shipments.update', $shipment->id),
            ['status' => 'shipped'])->assertSessionHas('sales_error');
        $this->assertSame('Delivered', $shipment->fresh()->status);

        \App\Models\QuoteRequest::create(['name' => 'Buyer',
            'email' => 'q@example.com', 'country' => 'UK', 'quantity' => 10,
            'unit' => 'kg', 'status' => ' Closed ']);
        \Illuminate\Support\Facades\Auth::login($om);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $this->assertSame(1, $page->counts['closed']);

        $payload = ['name' => 'Buyer', 'company' => 'Co', 'country' => 'BD',
            'email' => 'bangla@example.com', 'phone' => '০১৭১২৩৪৫৬৭৮',
            'products' => 'Mango', 'message' => 'Hello'];
        $this->post(route('contact.submit'), $payload)->assertSessionHas('status');
        $this->assertSame('01712345678',
            \App\Models\ContactMessage::first()->phone);
        // Same lead, +880 form: duplicate, notun row na.
        $this->post(route('contact.submit'),
            array_merge($payload, ['phone' => '+8801712345678']))
            ->assertSessionHas('status');
        $this->assertSame(1, \App\Models\ContactMessage::count());
    }


    public function test_v128_null_created_counts_price_note_and_legacy_eta(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V128');
        $om = $this->staffUser(StaffRole::OperationManager, 'OM V128');

        // created_at null legacy quote close/quoted credit count hobe.
        $closed = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed', 'closed_at' => now()]);
        $closed->forceFill(['created_at' => null])->saveQuietly();
        $quoted = $this->quote(['assigned_to' => $sales->id,
            'email' => 'quoted128@example.com', 'status' => 'quoted']);
        $quoted->forceFill(['created_at' => null])->saveQuietly();

        $category = Category::create(['name' => 'V128 Veg']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'V128 Chilli', 'is_active' => true]);
        $note = \App\Models\PriceNote::create(['product_id' => $product->id,
            'note' => 'Legacy price note V128', 'created_by' => $sales->id]);
        $note->forceFill(['created_at' => null])->saveQuietly();

        \Illuminate\Support\Facades\Auth::login($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $this->assertSame(1, $page->target['closed']);
        $this->assertSame(1, $page->target['quoted']);
        $this->assertSame(1, $page->weekly['quotes_closed']);
        $this->assertSame(1, $page->priceNotesTotal);
        $row = collect($page->products)->firstWhere('id', $product->id);
        $this->assertSame($note->id, $row['price_note_id']);

        // Legacy "Delivered" shipment e ETA-only edit cholbe.
        $shipment = Shipment::create(['product' => 'Mango V128',
            'country' => 'UK', 'status' => 'Delivered',
            'eta' => now('Asia/Dhaka')->subDay()->toDateString(),
            'created_by' => $om->id]);
        // V131: model save e status canonical hoy — legacy row raw bosao.
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $shipment->id)->update(['status' => 'Delivered']);
        $newEta = now('Asia/Dhaka')->subDays(2)->toDateString();
        $this->actingAs($om)->post(route('shipments.update', $shipment->id), [
            'status' => 'Delivered', 'eta' => $newEta,
        ])->assertSessionHas('sales_status');
        $this->assertSame($newEta, $shipment->fresh()->eta?->format('Y-m-d'));
        $this->assertSame('delivered', $shipment->fresh()->status);

        // Delete hoye jawa quote e stale form raw 404 na.
        $this->actingAs($sales)->from('/sales/quotes')
            ->post(route('quotes.status', 999999), ['status' => 'reviewing'])
            ->assertRedirect('/sales/quotes')
            ->assertSessionHas('quote_error');
    }

    public function test_v128_lead_saved_when_notification_fails(): void
    {
        $this->mock(\App\Services\SubmissionNotifier::class,
            function ($mock) {
                $mock->shouldReceive('recipient')
                    ->andThrow(new \RuntimeException('Mail not configured'));
            });

        $this->post(route('request-quote.submit'), [
            'name' => 'Buyer V128', 'email' => 'buyer128@example.com',
            'country' => 'Canada', 'quantity' => '500', 'unit' => 'kg',
            'message' => 'Weekly supply please',
        ])->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::count());

        $this->post(route('contact.submit'), [
            'name' => 'Buyer V128', 'company' => 'V128 Co',
            'country' => 'Canada', 'email' => 'buyer128@example.com',
            'products' => 'Green chilli', 'message' => 'Price please',
        ])->assertSessionHas('status');
        $this->assertSame(1, ContactMessage::count());
    }


    public function test_v129_legacy_closed_no_fake_stamp_ph_whatsapp_future_shipment(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V129');
        $quote = $this->quote(['status' => 'new']);
        \Illuminate\Support\Facades\DB::table('quote_requests')
            ->where('id', $quote->id)
            ->update(['status' => 'Closed', 'closed_at' => null]);
        $quote->fresh()->update(['note' => 'Edited note V129']);
        $this->assertSame('closed', $quote->fresh()->status);
        $this->assertNull($quote->fresh()->closed_at);

        // Philippines +63 + 10 digit = 12, WhatsApp button ashbe.
        $method = new \ReflectionMethod(
            \App\Filament\Staff\Pages\SalesQuotes::class, 'whatsapp');
        $method->setAccessible(true);
        // V130: whatsapp() sudhu digit ferot dey, blade
        // wa.me/ bosay — ager assertion URL cheye fail korto.
        $this->assertSame('639171234567',
            $method->invoke(null, '+63 917 123 4567'));

        // Future shipment Sales list e na, direct update o na.
        $future = Shipment::create([
            'product' => 'Future mango V129', 'country' => 'UK',
            'status' => 'planned', 'created_by' => $sales->id]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $future->id)
            ->update(['created_at' => now()->addDay()]);
        $this->actingAs($sales)->get('/sales/sales-tools')
            ->assertOk()->assertDontSee('Future mango V129');
    }

    public function test_v130_shipment_legacy_dup_hold_audit_status_chip_whatsapp_dedupe_qa_greeting(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V130');
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V130');
        $eta = now('Asia/Dhaka')->subDay()->toDateString();

        // V133: duplicate status-free — pair age thekei duplicate,
        // ETA unchanged status-only edit atkabe na.
        Shipment::create(['product' => 'Mango V130', 'country' => 'UK',
            'status' => 'Delivered ', 'eta' => $eta,
            'created_by' => $om->id]);
        $planned = Shipment::create(['product' => 'Mango V130',
            'country' => 'UK', 'status' => 'planned', 'eta' => $eta,
            'created_by' => $om->id]);
        $this->actingAs($om)->post(route('shipments.update', $planned->id), [
            'status' => 'delivered', 'eta' => $eta,
        ])->assertSessionHas('sales_status');
        $this->assertSame('delivered', $planned->fresh()->status);

        // Future row legit edit atke dibe na.
        $papaya = Shipment::create(['product' => 'Papaya V130',
            'country' => 'UK', 'status' => 'planned', 'eta' => $eta,
            'created_by' => $om->id]);
        $futureDup = Shipment::create(['product' => 'Papaya V130',
            'country' => 'UK', 'status' => 'delivered', 'eta' => $eta,
            'created_by' => $om->id]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $futureDup->id)
            ->update(['created_at' => now()->addDay()]);
        $this->actingAs($om)->post(route('shipments.update', $papaya->id), [
            'status' => 'delivered', 'eta' => $eta,
        ])->assertSessionHas('sales_status');
        $this->assertSame('delivered', $papaya->fresh()->status);

        // Legacy "Held " row er ETA edit e notun hold audit na.
        $held = Shipment::create(['product' => 'Held V130',
            'country' => 'UK', 'status' => 'Held ',
            'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
            'created_by' => $om->id]);
        $this->actingAs($om)->post(route('shipments.update', $held->id), [
            'status' => 'held', 'note' => 'Wet carton hold', // V167
            'eta' => now('Asia/Dhaka')->addDays(2)->toDateString(),
        ])->assertSessionHas('sales_status');
        $this->assertSame(0, \App\Models\AuditLog::query()
            ->where('action', 'shipment.quality_hold')
            ->where('subject_id', $held->id)->count());

        // Legacy status chip selected dekhabe.
        $quote = $this->quote(['company' => 'Chip V130']);
        \Illuminate\Support\Facades\DB::table('quote_requests')
            ->where('id', $quote->id)->update(['status' => 'Quoted ']);
        $contact = ContactMessage::create([
            'name' => 'Buyer V130', 'company' => 'Chip Co V130',
            'country' => 'Canada', 'email' => 'chip130@example.com',
            'subject' => 'Hi', 'message' => 'Hello', 'status' => 'read',
        ]);
        \Illuminate\Support\Facades\DB::table('contact_messages')
            ->where('id', $contact->id)->update(['status' => 'Read ']);
        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('dm-chip-on', false);

        // Fixed-length desh: ek digit kom hole WhatsApp na.
        $method = new \ReflectionMethod(
            \App\Filament\Staff\Pages\SalesQuotes::class, 'whatsapp');
        $method->setAccessible(true);
        $this->assertSame('201001234567',
            $method->invoke(null, '+20 100 123 4567'));
        $this->assertNull($method->invoke(null, '+20 100 123 456'));
        $this->assertSame('819012345678',
            $method->invoke(null, '+81 90 1234 5678'));
        $this->assertNull($method->invoke(null, '+81 90 1234 567'));
        $this->assertSame('393331234567',
            $method->invoke(null, '+39 333 1234567'));
        // V194: Italy mot 11 digit o legit (landline/short
        // mobile) — 10 digit holei onno subscriber, null.
        $this->assertSame('39333123456',
            $method->invoke(null, '+39 333 123456'));
        $this->assertNull($method->invoke(null, '+39 333 12345'));

        // Case/double-space variant double submit duplicate na.
        $payload = [
            'name' => 'Buyer V130', 'company' => 'V130 Co',
            'email' => 'dedupe130@example.com', 'country' => 'Canada',
            'quantity' => '500', 'unit' => 'kg',
            'message' => 'Weekly supply',
        ];
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        $this->post(route('request-quote.submit'), array_merge($payload, [
            'name' => 'BUYER  V130', 'company' => 'V130  CO',
            'country' => 'CANADA', 'message' => 'WEEKLY  SUPPLY',
        ]))->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::query()
            ->where('email', 'dedupe130@example.com')->count());

        $contactPayload = [
            'name' => 'Buyer V130', 'company' => 'V130 Co',
            'country' => 'Canada', 'email' => 'contact130@example.com',
            'products' => 'Green chilli', 'message' => 'Price please',
        ];
        $this->post(route('contact.submit'), $contactPayload)
            ->assertSessionHas('status');
        $this->post(route('contact.submit'), array_merge($contactPayload, [
            'name' => 'BUYER  V130', 'company' => 'V130  CO',
            'country' => 'CANADA', 'products' => 'GREEN  CHILLI',
            'message' => 'PRICE  PLEASE',
        ]))->assertSessionHas('status');
        $this->assertSame(1, ContactMessage::query()
            ->where('email', 'contact130@example.com')->count());

        // created_at null legacy QA review scorecard e thakbe.
        $task = Task::create([
            'title' => 'Qa V130', 'assigned_to' => $sales->id,
            'assigned_by' => $om->id, 'status' => 'rework',
            'priority' => 'normal',
        ]);
        $review = \App\Models\QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $om->id,
            'decision' => 'rework', 'score' => 4,
        ]);
        $review->forceFill(['created_at' => null])->save();
        $this->actingAs($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $this->assertSame('4.0 / 5', $page->scorecard['quality_label']);

        // Greeting name e phone audit log e jabe na.
        $this->actingAs($sales)->post(route('greeting-reminders.store'), [
            'name' => 'Buyer 01712345678',
            'remind_on' => now('Asia/Dhaka')->addDay()->toDateString(),
            'type' => 'greeting',
        ])->assertSessionHas('sales_error');
        $this->assertSame(0, GreetingReminder::count());
    }



    public function test_v131_fallback_whatsapp_punctuation_legacy_task_shipment(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V131');
        $om = $this->staffUser(StaffRole::OperationManager, 'Om V131');

        // Deleted shipment e no-referer POST asol page e firbe.
        $this->actingAs($om)->post(route('shipments.update', 999999), [
            'status' => 'shipped',
        ])->assertRedirect('/sales/sales-tools');

        // BD vul prefix + Norway/Denmark lomba number e wa.me nai.
        $this->quote(['email' => 'badbd@example.com',
            'phone' => '+8801234567890']);
        $this->quote(['email' => 'norway@example.com',
            'phone' => '+47 123456789']);
        $this->quote(['email' => 'denmark@example.com',
            'phone' => '+45 12345678']);
        $this->actingAs($sales)->get('/sales/quotes')
            ->assertOk()
            ->assertDontSee('wa.me/8801234567890', false)
            ->assertDontSee('wa.me/47123456789', false)
            ->assertSee('wa.me/4512345678', false);

        // Punctuation-only name/title save hobe na.
        $this->post(route('request-quote.submit'), [
            'name' => '---', 'email' => 'junk@example.com',
            'country' => 'United Kingdom', 'quantity' => 10,
            'unit' => 'kg',
        ])->assertSessionHasErrors('name');
        $this->actingAs($sales)->post(route('tasks.quick'), [
            'title' => '---', 'assigned_to' => $sales->id,
        ])->assertSessionHasErrors('title');

        // Legacy 'Approved'/'Submitted' task count/calendar e.
        $done = Task::create(['title' => 'Done V131',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'new', 'completed_at' => now()]);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $done->id)->update(['status' => ' Approved ']);
        $waiting = Task::create(['title' => 'Waiting V131',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'new']);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $waiting->id)->update(['status' => 'Submitted']);
        $this->app->instance('request',
            \Illuminate\Http\Request::create('/sales/sales-tools'));
        \Illuminate\Support\Facades\Auth::login($sales);
        $page = new \App\Filament\Staff\Pages\SalesTools;
        $page->mount();
        $this->assertSame(1, $page->weekly['tasks_done']);
        $this->assertSame(1, $page->scorecard['waiting']);
        $this->assertArrayNotHasKey('Overdue', $page->calendar);

        // Arrival alada legit shipment er status update atkabe na.
        $eta = now('Asia/Dhaka')->addDays(9)->toDateString();
        $a = Shipment::create(['product' => 'Mango V131',
            'country' => 'United Kingdom', 'status' => 'planned',
            'eta' => $eta, 'created_by' => $om->id]);
        $b = Shipment::create(['product' => 'Mango V131',
            'country' => 'United Kingdom', 'status' => 'planned',
            'eta' => $eta, 'created_by' => $om->id,
            'arrival_date' => now('Asia/Dhaka')->addDays(3)->toDateString()]);
        $this->actingAs($om)->post(route('shipments.update', $b->id), [
            'status' => 'packing', 'eta' => $eta,
        ])->assertSessionHas('sales_status');
        $this->assertSame('packing', $b->fresh()->status);
        $this->assertSame('planned', $a->fresh()->status);
    }


    public function test_v133_held_past_eta_and_status_free_shipment_duplicate(): void
    {
        $om = $this->staffUser(StaffRole::OperationManager);
        $eta = now('Asia/Dhaka')->addDays(6)->toDateString();
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Mango V133', 'country' => 'UK',
            'status' => 'planned', 'eta' => $eta, 'note' => 'Lot A',
        ])->assertSessionHas('sales_status');
        // Status alada holeo ek-i consignment abar na.
        $this->post(route('shipments.store'), [
            'product' => 'Mango V133', 'country' => 'UK',
            'status' => 'packing', 'eta' => $eta, 'note' => 'Lot A',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, Shipment::where('product', 'Mango V133')->count());
        // Held shipment past ETA te na.
        $this->post(route('shipments.store'), [
            'product' => 'Held V133', 'country' => 'UK', 'status' => 'held',
            'eta' => now('Asia/Dhaka')->subDay()->toDateString(),
        ])->assertSessionHas('sales_error');
        $this->assertSame(0, Shipment::where('product', 'Held V133')->count());
    }


    public function test_v134_trashed_owner_assign_rejected_and_legacy_date_ok(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager);
        $gone = $this->staffUser(StaffRole::SalesManager);
        $quote = \App\Models\QuoteRequest::create([
            'name' => 'Buyer V134', 'email' => 'v134@example.com',
            'country' => 'UK', 'quantity' => 10, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $sales->id,
        ]);
        $gone->delete();
        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => $gone->id,
        ])->assertSessionHasErrors('assigned_to');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
        // Legacy follow-up 2040 unchanged rekhe note save hobe.
        \Illuminate\Support\Facades\DB::table('quote_requests')
            ->where('id', $quote->id)->update(['follow_up_at' => '2040-01-01']);
        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Note V134', 'follow_up_at' => '2040-01-01',
        ])->assertSessionHas('quote_status');
        $this->assertSame('Note V134', $quote->fresh()->note);
    }


    public function test_v136_product_name_spoof_contact_claim_and_delivered_repeat(): void
    {
        // Public form e spoofed product_name save hobe na.
        $this->post('/request-a-quote', [
            'name' => 'Buyer Spoof', 'company' => 'Spoof Ltd',
            'email' => 'spoof@example.com', 'country' => 'United Kingdom',
            'product_name' => str_repeat('X', 500),
            'quantity' => 10, 'unit' => 'kg',
        ]);
        $lead = QuoteRequest::where('email', 'spoof@example.com')->first();
        $this->assertNotNull($lead);
        $this->assertNull($lead->product_name);
        // Contact claim: prothom Sales read korle onno Sales atke.
        $salesA = $this->staffUser(StaffRole::SalesManager, 'Sales A');
        $salesB = $this->staffUser(StaffRole::SalesManager, 'Sales B');
        $contact = ContactMessage::create([
            'name' => 'Buyer', 'email' => 'buyer2@example.com',
            'subject' => 'Price?', 'message' => 'Need price',
            'status' => 'new',
        ]);
        $this->actingAs($salesA)->post(route('contacts.status', $contact->id), [
            'status' => 'read',
        ])->assertSessionHas('quote_status');
        $this->assertSame($salesA->id, $contact->fresh()->handled_by);
        $this->actingAs($salesB)->post(route('contacts.status', $contact->id), [
            'status' => 'replied',
        ])->assertSessionHas('quote_error');
        $this->assertSame('read', $contact->fresh()->status);
        // Delivered consignment er pore ek-i product/country
        // notun shipment legit.
        $om = $this->staffUser(StaffRole::OperationManager, 'OM');
        Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'country' => 'United Kingdom', 'destination' => 'United Kingdom',
            'status' => 'delivered',
        ]);
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'planned',
        ])->assertSessionHas('sales_status');
        $this->assertSame(2, Shipment::where('product', 'Mango')->count());
    }

    public function test_v137_contact_same_status_claim_viewer_turkey_legacy_eta(): void
    {
        // Same-status read eo unclaimed contact claim hobe;
        // onno Sales same status pathale lock error.
        $salesA = $this->staffUser(StaffRole::SalesManager, 'Sales A V137');
        $salesB = $this->staffUser(StaffRole::SalesManager, 'Sales B V137');
        $contact = ContactMessage::create([
            'name' => 'Buyer V137', 'email' => 'v137@example.com',
            'subject' => 'Price?', 'message' => 'Need price',
            'status' => 'read',
        ]);
        $this->actingAs($salesA)->post(route('contacts.status', $contact->id), [
            'status' => 'read',
        ])->assertSessionHas('quote_status');
        $this->assertSame($salesA->id, $contact->fresh()->handled_by);
        $this->actingAs($salesB)->post(route('contacts.status', $contact->id), [
            'status' => 'read',
        ])->assertSessionHas('quote_error');
        $this->assertSame($salesA->id, $contact->fresh()->handled_by);

        // Viewer read-only — quick task banate parbe na.
        $viewer = $this->staffUser(StaffRole::Viewer, 'Viewer V137');
        $this->actingAs($viewer)->post(route('tasks.quick'), [
            'title' => 'Viewer task V137', 'assigned_to' => $salesA->id,
        ])->assertSessionHas('task_error');
        $this->assertDatabaseMissing('tasks', ['title' => 'Viewer task V137']);

        // Turkey +90 mobile mot 12 digit — whatsapp button thakbe.
        $turkey = $this->quote([
            'assigned_to' => $salesA->id, 'phone' => '+90 532 123 4567',
            'company' => 'Turkey V137']);
        $turkeyBad = $this->quote([
            'assigned_to' => $salesA->id, 'phone' => '+90 532 123 45678',
            'company' => 'Turkey Bad V137']);
        \Illuminate\Support\Facades\Auth::login($salesA);
        $page = new \App\Filament\Staff\Pages\SalesQuotes;
        $page->mount();
        $byId = collect($page->quotes)->keyBy('id');
        $this->assertSame('905321234567', $byId[$turkey->id]['whatsapp']);
        $this->assertNull($byId[$turkeyBad->id]['whatsapp']);

        // Legacy ETA 2040 unchanged rekhe status-only update hobe.
        $om = $this->staffUser(StaffRole::OperationManager, 'OM V137');
        $shipment = Shipment::create([
            'product' => 'Mango V137', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => '2040-01-01',
        ]);
        $this->actingAs($om)->post(route('shipments.update', $shipment->id), [
            'status' => 'packing', 'eta' => '2040-01-01',
        ])->assertSessionHas('sales_status');
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertSame('2040-01-01',
            $shipment->fresh()->eta?->format('Y-m-d'));
    }


    public function test_v138_role_overview_legacy_casing_and_proof_path_bound(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales V138');
        $done = Task::create(['title' => 'Done V138',
            'assigned_to' => $sales->id, 'status' => 'approved',
            'priority' => 'normal']);
        $waiting = Task::create(['title' => 'Waiting V138',
            'assigned_to' => $sales->id, 'status' => 'submitted',
            'priority' => 'normal']);
        $open = Task::create(['title' => 'Open V138',
            'assigned_to' => $sales->id, 'status' => 'accepted',
            'priority' => 'normal']);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $done->id)->update(['status' => ' Approved ']);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $waiting->id)->update(['status' => 'Submitted']);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $open->id)->update(['status' => 'Accepted']);
        \Illuminate\Support\Facades\Auth::login($sales);
        $page = new \App\Filament\Staff\Pages\RoleOverview;
        $page->mount();
        $this->assertSame(1, $page->openTasks);
        $this->assertSame(1, $page->waitingTasks);
        $byId = collect($page->myTasks)->keyBy('id');
        $this->assertSame('accepted', $byId[$open->id]['status']);
        $this->assertFalse($byId[$open->id]['legacy_status']);

        // Onno task er proof path diye file pora jabe na.
        Storage::fake('local');
        Storage::disk('local')->put(
            'task-proofs/'.$waiting->id.'/secret.jpg', 'img');
        $open->forceFill(['proof_path' =>
            'task-proofs/'.$waiting->id.'/secret.jpg'])->save();
        $this->actingAs($sales)
            ->get(route('tasks.proof-photo', $open->id))
            ->assertNotFound();
    }

    public function test_v138_contact_claim_dead_handler_and_empty_shipment_status(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales Claim V138');
        $dead = $this->staffUser(StaffRole::SalesManager, 'Dead Handler V138');
        $contact = ContactMessage::create([
            'name' => 'Buyer V138', 'email' => 'buyer138@example.com',
            'message' => 'Hello', 'status' => 'read',
            'handled_by' => $dead->id]);
        $dead->delete();
        $this->actingAs($sales)
            ->post(route('contacts.status', $contact->id), ['status' => 'replied'])
            ->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $contact->fresh()->handled_by);

        // Status faka legacy shipment ETA edit planned diye hobe.
        $om = $this->staffUser(StaffRole::OperationManager, 'OM V138');
        $shipment = Shipment::create(['product' => 'Mango V138',
            'country' => 'United Kingdom', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString()]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $shipment->id)->update(['status' => '']);
        $eta = now('Asia/Dhaka')->addDays(9)->toDateString();
        $this->actingAs($om)->post(route('shipments.update', $shipment->id), [
            'status' => 'planned', 'eta' => $eta,
        ])->assertSessionHas('sales_status');
        $this->assertSame($eta, $shipment->fresh()->eta?->format('Y-m-d'));
    }

    public function test_v138_quote_dedupe_inactive_product_name(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $category = Category::create(['name' => 'Fruit V138']);
        $mango = Product::create(['category_id' => $category->id,
            'name' => 'Mango V138',
            'slug' => 'mango-v138', 'is_active' => false]);
        $chilli = Product::create(['category_id' => $category->id,
            'name' => 'Chilli V138',
            'slug' => 'chilli-v138', 'is_active' => false]);
        $payload = [
            'name' => 'Buyer V138', 'company' => 'Imports V138',
            'email' => 'buyer138@example.com', 'phone' => '01712345678',
            'country' => 'United Kingdom', 'quantity' => 500,
            'unit' => 'kg', 'message' => 'Quote please',
        ];
        $this->post(route('request-quote.submit'),
            $payload + ['product_id' => $mango->id])->assertRedirect();
        $this->post(route('request-quote.submit'),
            $payload + ['product_id' => $chilli->id])->assertRedirect();
        // Alada inactive product — duita lead-i thakbe.
        $this->assertSame(2, QuoteRequest::where(
            'email', 'buyer138@example.com')->count());
        // Hubohu same abar — duplicate, notun row na.
        $this->post(route('request-quote.submit'),
            $payload + ['product_id' => $mango->id])->assertRedirect();
        $this->assertSame(2, QuoteRequest::where(
            'email', 'buyer138@example.com')->count());
    }

}
