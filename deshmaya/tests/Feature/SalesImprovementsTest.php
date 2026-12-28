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

    public function test_daily_update_offline_draft_script_present(): void
    {
        $sales = $this->staffUser(StaffRole::SalesManager, 'Sales One');

        $this->actingAs($sales)->get('/sales/daily-updates')->assertOk()
            ->assertSee('dm-daily-draft', false)
            ->assertSee('Draft restored from this device');
    }
}
