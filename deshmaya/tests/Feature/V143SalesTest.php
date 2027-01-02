<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkIntakeItem;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V143 Sales: split contact display/task, legacy role/status, intake, duplicates. */
class V143SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports',
            'email' => 'buyer143@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v143_split_contact_locked_rows_masked_owner_sees(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Sales Viewer');
        $owner = $this->staff(StaffRole::SalesManager, 'Quote Owner');
        $om = $this->staff(StaffRole::OperationManager, 'Manager');

        // Phone company + country te bhag: alada pass, jora dhora.
        $quote = $this->quote([
            'company' => '017123', 'country' => '45678',
            'status' => 'reviewing', 'assigned_to' => $owner->id,
            'message' => 'Need price please',
        ]);
        $contact = ContactMessage::create([
            'name' => 'Buyer', 'company' => '017123', 'country' => '45678',
            'email' => 'contact143@example.com', 'phone' => '01712345678',
            'subject' => 'Mango enquiry', 'message' => 'Hello there',
            'status' => 'read', 'handled_by' => $owner->id,
        ]);
        $shipment = Shipment::create([
            'product' => '017123', 'country' => '45678',
            'status' => 'planned', 'note' => 'Road freight',
            'created_by' => $om->id,
        ]);
        $category = Category::create([
            'name' => 'Fruit', 'slug' => 'fruit-v143', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango 017123',
            'slug' => 'mango-v143', 'is_active' => true]);
        PriceNote::create([
            'product_id' => $product->id, 'note' => '45678 road price up',
            'created_by' => $viewer->id]);

        // Locked viewer: duita half-i Hidden (row mask).
        $this->actingAs($viewer);
        $page = new SalesQuotes;
        $page->mount();
        $quotes = array_column($page->quotes, null, 'id');
        $this->assertFalse($quotes[$quote->id]['can_edit']);
        $this->assertSame('Hidden', $quotes[$quote->id]['company']);
        $this->assertSame('Hidden', $quotes[$quote->id]['country']);
        $this->assertNull($quotes[$quote->id]['email']);
        $contacts = array_column($page->contacts, null, 'id');
        $this->assertSame('Hidden', $contacts[$contact->id]['company']);
        $this->assertSame('Hidden', $contacts[$contact->id]['country']);

        $tools = new SalesTools;
        $tools->mount();
        $shipments = array_column($tools->shipments, null, 'id');
        $this->assertSame('Hidden', $shipments[$shipment->id]['product']);
        $this->assertSame('Hidden', $shipments[$shipment->id]['country']);
        $this->assertSame('Hidden', $tools->priceNotes[0]['product']);
        $this->assertSame('Hidden', $tools->priceNotes[0]['note']);
        $products = array_column($tools->products, null, 'id');
        $this->assertSame('Hidden #'.$product->id,
            $products[$product->id]['name']);
        $this->assertSame('Hidden', $products[$product->id]['price_note']);

        // Owner ar OM raw-i dekhbe (can_edit row te mask na).
        $this->actingAs($owner);
        $ownerPage = new SalesQuotes;
        $ownerPage->mount();
        $ownerQuotes = array_column($ownerPage->quotes, null, 'id');
        $this->assertTrue($ownerQuotes[$quote->id]['can_edit']);
        $this->assertSame('017123', $ownerQuotes[$quote->id]['company']);
        $this->assertSame('45678', $ownerQuotes[$quote->id]['country']);

        $this->actingAs($om);
        $omPage = new SalesQuotes;
        $omPage->mount();
        $omQuotes = array_column($omPage->quotes, null, 'id');
        $this->assertSame('017123', $omQuotes[$quote->id]['company']);
        $this->assertSame('45678', $omQuotes[$quote->id]['country']);
    }

    public function test_v143_split_contact_task_reassign_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager V143');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V143');
        $salesTwo = $this->staff(StaffRole::SalesManager, 'Sales Two V143');
        $content = $this->staff(StaffRole::ContentLead, 'Content V143');
        $task = Task::create([
            'title' => 'Call buyer 017123', 'brief' => '45678 after packing',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);

        $service = app(TaskService::class);
        $this->assertTrue($service->taskHasBuyerContact($task->fresh()));
        // Demotion check eo ek-i split dhora porbe.
        $this->assertTrue($service->hasOpenContactTask($sales));

        $this->actingAs($om)->post(route('tasks.reassign', $task->id), [
            'assigned_to' => $content->id,
        ])->assertSessionHas('task_error');
        $this->assertSame($sales->id, $task->fresh()->assigned_to);

        // Sales er kache reassign ekhono cholbe.
        $this->post(route('tasks.reassign', $task->id), [
            'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('task_status');
        $this->assertSame($salesTwo->id, $task->fresh()->assigned_to);
    }

    public function test_v143_assign_legacy_role_clean_error_admin_unmasked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Assign V143');
        $legacy = $this->staff(StaffRole::Social, 'Legacy Assign V143');
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => 'legacy_role']);
        $admin = $this->staff(StaffRole::Social, 'Admin Assign V143');
        DB::table('users')->where('id', $admin->id)
            ->update(['role' => 'legacy_role', 'is_admin' => true]);

        // Legacy role: enum cast 500 na, clean task_error.
        $this->actingAs($om)->post(route('tasks.store'), [
            'title' => 'Legacy task V143', 'assigned_to' => $legacy->id,
            'brief' => 'Buyer 01712345678 call',
        ])->assertStatus(302)->assertSessionHas('task_error');
        $this->assertSame(0, Task::count());

        // Admin assignee contact raw-i pabe (mask na).
        $this->post(route('tasks.store'), [
            'title' => 'Admin task V143', 'assigned_to' => $admin->id,
            'brief' => 'Buyer 01712345678 call',
        ])->assertSessionHas('task_status');
        $task = Task::firstOrFail();
        $this->assertSame('Buyer 01712345678 call', $task->brief);
        $this->assertSame('Buyer 01712345678 call',
            $task->assets()->first()?->note);
    }

    public function test_v143_intake_sync_future_skipped_legacy_new_picked(): void
    {
        $futureQuote = $this->quote(['email' => 'future143@example.com']);
        $legacyQuote = $this->quote(['email' => 'legacy143@example.com']);
        DB::table('quote_requests')->where('id', $futureQuote->id)->update([
            'status' => 'new',
            'created_at' => now()->addDays(2)->toDateTimeString()]);
        DB::table('quote_requests')->where('id', $legacyQuote->id)->update([
            'status' => ' New ',
            'created_at' => now()->subDay()->toDateTimeString()]);

        $futureContact = ContactMessage::create([
            'name' => 'Future', 'email' => 'futurec143@example.com',
            'subject' => 'Future enquiry', 'message' => 'Hello',
            'status' => 'new']);
        $legacyContact = ContactMessage::create([
            'name' => 'Legacy', 'email' => 'legacyc143@example.com',
            'subject' => 'Legacy enquiry', 'message' => 'Hello',
            'status' => 'new']);
        DB::table('contact_messages')->where('id', $futureContact->id)
            ->update(['created_at' => now()->addDays(2)->toDateTimeString()]);
        DB::table('contact_messages')->where('id', $legacyContact->id)
            ->update(['status' => ' New ',
                'created_at' => now()->subDay()->toDateTimeString()]);

        $service = app(TaskService::class);
        $this->assertSame(2, $service->syncWebsiteIntake());
        $this->assertSame(0, $service->syncWebsiteIntake());
        $linked = WorkIntakeItem::query()
            ->get(['linked_type', 'linked_id'])
            ->map(fn ($i) => $i->linked_type.':'.$i->linked_id)->all();
        $this->assertContains(QuoteRequest::class.':'.$legacyQuote->id, $linked);
        $this->assertContains(ContactMessage::class.':'.$legacyContact->id, $linked);
        $this->assertNotContains(QuoteRequest::class.':'.$futureQuote->id, $linked);
        $this->assertNotContains(ContactMessage::class.':'.$futureContact->id, $linked);
    }

    public function test_v143_quick_task_duplicate_across_creators(): void
    {
        $salesA = $this->staff(StaffRole::SalesManager, 'Sales A V143');
        $salesB = $this->staff(StaffRole::SalesManager, 'Sales B V143');
        $assignee = $this->staff(StaffRole::ContentLead, 'Worker Quick V143');

        $this->actingAs($salesA)->post(route('tasks.quick'), [
            'title' => 'Pack cartons V143', 'assigned_to' => $assignee->id,
        ])->assertSessionHas('task_status');
        $this->assertSame(1, Task::count());

        // Onno creator ek-i kaj dileo duplicate.
        $this->actingAs($salesB)->post(route('tasks.quick'), [
            'title' => 'Pack cartons V143', 'assigned_to' => $assignee->id,
        ])->assertSessionHas('task_error');
        $this->assertSame(1, Task::count());

        // Future-dated row legit task atkabe na.
        $future = Task::create([
            'title' => 'Future job V143', 'assigned_to' => $assignee->id,
            'assigned_by' => $salesA->id, 'status' => 'new',
            'priority' => 'normal']);
        DB::table('tasks')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)->toDateTimeString()]);
        $this->actingAs($salesB)->post(route('tasks.quick'), [
            'title' => 'Future job V143', 'assigned_to' => $assignee->id,
        ])->assertSessionHas('task_status');
        $this->assertSame(2,
            Task::where('title', 'Future job V143')->count());
    }

    public function test_v143_legacy_task_status_counted_and_progress(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Legacy V143');
        $worker = $this->staff(StaffRole::ContentLead, 'Worker Legacy V143');
        $blocked = Task::create([
            'title' => 'Blocked job V143', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'accepted',
            'priority' => 'normal', 'due_at' => now()->subDay()]);
        DB::table('tasks')->where('id', $blocked->id)->update([
            'status' => ' Blocked ',
            'updated_at' => now()->subHours(5)->toDateTimeString()]);
        $moving = Task::create([
            'title' => 'Moving job V143', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'accepted',
            'priority' => 'normal', 'progress_percent' => 10]);
        DB::table('tasks')->where('id', $moving->id)
            ->update(['status' => 'In_Progress']);
        $approved = Task::create([
            'title' => 'Done job V143', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'accepted',
            'priority' => 'normal']);
        DB::table('tasks')->where('id', $approved->id)
            ->update(['status' => ' Approved ']);

        $service = app(TaskService::class);
        $monitor = $service->todayMonitor($worker);
        $this->assertTrue($monitor['overdue']->contains('id', $blocked->id));
        $this->assertTrue($monitor['blocked_long']->contains('id', $blocked->id));
        $this->assertSame(1, $service->counts()['blocked']);
        // Legacy Approved open na — My Tasks/count e nai.
        $this->assertSame(2, $service->myTasksCount($worker));
        $this->assertNotContains('Done job V143',
            $service->myTasks($worker)->pluck('title')->all());

        // Legacy In_Progress e progress save cholbe.
        $this->actingAs($worker)->post(route('tasks.transition', $moving->id), [
            'status' => 'in_progress', 'progress' => 55,
        ])->assertSessionHas('task_status');
        $this->assertSame(55, (int) $moving->fresh()->progress_percent);

        // Legacy Approved dedupe e theke notun assign atkabe na.
        $repeat = Task::create([
            'title' => 'Repeat job V143', 'brief' => 'Repeat brief',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'accepted', 'priority' => 'normal']);
        $repeat->assets()->create([
            'type' => 'brief', 'title' => 'Repeat job V143',
            'note' => 'Repeat brief', 'is_required' => true, 'sort' => 0]);
        DB::table('tasks')->where('id', $repeat->id)
            ->update(['status' => ' Approved ']);
        $created = $service->assign($om, [
            'title' => 'Repeat job V143', 'brief' => 'Repeat brief',
            'assigned_to' => $worker->id, 'priority' => 'normal',
        ], [['type' => 'brief', 'title' => 'Repeat job V143',
            'note' => 'Repeat brief', 'is_required' => true]]);
        $this->assertNotSame($repeat->id, $created->id);
    }

    public function test_v143_shipment_eta_edit_delivered_twin_not_block(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Ship V143');
        $twinEta = now('Asia/Dhaka')->addDays(5)->toDateString();
        Shipment::create([
            'product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'delivered', 'eta' => $twinEta,
            'note' => 'Road freight', 'created_by' => $om->id]);
        $edited = Shipment::create([
            'product' => 'Mango', 'country' => 'United Kingdom',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'note' => 'Road freight', 'created_by' => $om->id]);

        // Delivered twin er ETA te edit duplicate na.
        $this->actingAs($om)->post(route('shipments.update', $edited->id), [
            'status' => 'planned', 'eta' => $twinEta,
        ])->assertSessionHas('sales_status');
        $this->assertSame($twinEta, $edited->fresh()->eta?->toDateString());
        $this->assertSame('planned', $edited->fresh()->status);

        // Delivered banate gele delivered twin ekhono duplicate.
        $pastEta = now('Asia/Dhaka')->subDay()->toDateString();
        Shipment::create([
            'product' => 'Papaya', 'country' => 'United Kingdom',
            'status' => 'delivered', 'eta' => $pastEta,
            'note' => 'Air freight', 'created_by' => $om->id]);
        $second = Shipment::create([
            'product' => 'Papaya', 'country' => 'United Kingdom',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
            'note' => 'Air freight', 'created_by' => $om->id]);
        $this->post(route('shipments.update', $second->id), [
            'status' => 'delivered', 'eta' => $pastEta,
        ])->assertSessionHas('sales_error');
        $this->assertSame('planned', $second->fresh()->status);
    }
}
