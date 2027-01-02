<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\TeamDashboard;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V149 Sales: array old input, proof split, future task, search separator, contact pool, shipment arrival, counts. */
class V149SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V149',
            'email' => 'buyer149s@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v149_array_old_input_does_not_500(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Array V149');
        $this->actingAs($sales)
            ->from('/sales/sales-tools')
            ->followingRedirects()
            ->post(route('sales-target.store'), [
                'target_quotes' => [5], '_form' => 'target',
            ])->assertOk();
        $this->from('/sales/sales-tools')
            ->followingRedirects()
            ->post(route('shipments.store'), [
                'product' => ['Mango'], 'country' => 'United Kingdom',
                'status' => 'planned', '_form' => 'shipment',
            ])->assertOk();
    }

    public function test_v149_proof_link_guard_on_transition_and_split(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Proof V149');
        $task = Task::create([
            'title' => 'Proof transition V149',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal',
        ]);
        // Transition path e wa.me link raw save hobe na.
        $this->actingAs($sales)->post(route('tasks.transition', $task), [
            'status' => 'submitted',
            'proof_url' => 'https://wa.me/8801712345678',
        ])->assertSessionHas('task_error');
        $this->assertSame('in_progress', $task->fresh()->status);

        // Note + link e bhag kora phone o na (dui path ei).
        $this->post(route('tasks.transition', $task), [
            'status' => 'submitted', 'proof_note' => 'call 01712',
            'proof_url' => 'https://example.com/345678',
        ])->assertSessionHas('task_error');
        $this->assertSame('in_progress', $task->fresh()->status);

        $accepted = Task::create([
            'title' => 'Proof split V149',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);
        $this->post(route('tasks.submit-proof', $accepted->id), [
            'proof_note' => 'call 01712',
            'proof_url' => 'https://example.com/345678',
        ])->assertSessionHas('task_error');
        $this->assertSame('accepted', $accepted->fresh()->status);

        // Porishkar proof ekhono cholbe.
        $this->post(route('tasks.transition', $task), [
            'status' => 'submitted',
            'proof_url' => 'https://example.com/proof-v149',
        ])->assertSessionHas('task_status');
        $this->assertSame('submitted', $task->fresh()->status);
    }

    public function test_v149_future_task_hidden_and_transition_blocked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Future V149');
        $future = Task::create([
            'title' => 'Future task V149',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => 'normal',
            'due_at' => now(),
        ]);
        DB::table('tasks')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)]);

        $this->actingAs($sales);
        $page = new TeamDashboard;
        $page->mount();
        $this->assertNotContains($future->id,
            array_column($page->tasks, 'id'));
        $this->assertSame(0, $page->weekTotal);

        $this->post(route('tasks.transition', $future), [
            'status' => 'in_progress',
        ])->assertSessionHas('task_error');
        $this->assertSame('accepted', $future->fresh()->status);
    }

    public function test_v149_search_separator_domain_oracle_blocked(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Sep V149');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Sep V149');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'john@gmail_com john@gmail_dot_com '
                .'john@example-com john@example;com',
            'product_name' => 'UniqueFruitV149',
            'email' => 'locked149@example.com',
        ]);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'Pointed Gourd Traders',
            'product_name' => 'pointed-gourd',
            'email' => 'gourd149@example.com',
        ]);

        $this->actingAs($viewer);
        foreach (['gmail_com', 'gmail_dot_com', 'example-com',
            'example;com'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()->assertDontSee('UniqueFruitV149');
        }
        // Hyphen product search ekhono cholbe.
        $this->get('/sales/quotes?q='.urlencode('pointed-gourd'))
            ->assertOk()->assertSee('pointed-gourd');
    }

    public function test_v149_contact_new_same_status_clears_handler(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Contact V149');
        $handler = $this->staff(StaffRole::SalesManager, 'Handler Contact V149');
        $contact = ContactMessage::create([
            'name' => 'Buyer V149', 'email' => 'contact149@example.com',
            'message' => 'Hello V149', 'status' => 'new',
            'handled_by' => $handler->id, 'read_at' => now(),
        ]);

        $this->actingAs($om)->post(route('contacts.status', $contact), [
            'status' => 'new',
        ])->assertSessionHas('quote_status');
        $this->assertNull($contact->fresh()->handled_by);
        $this->assertNull($contact->fresh()->read_at);
    }

    public function test_v149_shipment_store_arrival_distinguishes_consignment(): void
    {
        // Sales shipment store OM-only (Sales page e create
        // form nai) — actor OM.
        $sales = $this->staff(StaffRole::OperationManager, 'Sales Ship V149');
        Shipment::create([
            'product' => 'Mango V149', 'product_name' => 'Mango V149',
            'country' => 'United Kingdom', 'destination' => 'United Kingdom',
            'status' => 'planned', 'eta' => '2027-01-10',
            'arrival_date' => '2027-01-20', 'note' => 'Fresh',
            'created_by' => $sales->id,
        ]);

        // Arrival alada BD consignment thakleo plain Sales
        // create atke jabe na.
        $this->actingAs($sales)->post(route('shipments.store'), [
            'product' => 'Mango V149', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => '2027-01-10',
            'note' => 'Fresh',
        ])->assertSessionHas('sales_status');
        $this->assertSame(2, Shipment::count());

        // Hubhu twin ekhono duplicate.
        $this->post(route('shipments.store'), [
            'product' => 'Mango V149', 'country' => 'United Kingdom',
            'status' => 'planned', 'eta' => '2027-01-10',
            'note' => 'Fresh',
        ])->assertSessionHas('sales_error');
        $this->assertSame(2, Shipment::count());
    }

    public function test_v149_team_dashboard_counts_consistent(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Counts V149');
        foreach (['cancelled', 'submitted', 'new'] as $status) {
            Task::create([
                'title' => 'Count '.$status.' V149',
                'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
                'status' => $status, 'priority' => 'normal',
                'due_at' => now(),
            ]);
        }

        $this->actingAs($sales);
        $page = new TeamDashboard;
        $page->mount();
        $stats = collect($page->stats)->mapWithKeys(
            fn ($s) => [$s[0] => $s[1]])->all();
        $this->assertSame(2, $stats['Total']);
        $this->assertSame(0, $stats['Done']);
        $this->assertSame($stats['Total'],
            $stats['In progress'] + $stats['Done'] + $stats['Pending']);
        // Week: cancelled assigned e na, submitted done e na.
        $this->assertSame(2, $page->weekTotal);
        $this->assertSame(0, $page->weekDone);
    }
}
