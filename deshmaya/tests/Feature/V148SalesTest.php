<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesTools;
use App\Filament\Staff\Pages\TeamDashboard;
use App\Models\Message;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V148 Sales: search oracle, email guard, split triple, dead-owner pool, future/proof, dashboard mask, counts, delete oracle. */
class V148SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V148',
            'email' => 'buyer148s@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v148_email_guard_double_at_atext_and_whitespace(): void
    {
        $this->assertTrue(ContactGuard::contains('john@@gmail.com'));
        $this->assertTrue(ContactGuard::contains('john!@gmail.com'));
        $this->assertTrue(ContactGuard::contains('john#tag@gmail.com'));
        $this->assertSame('Hidden', ContactGuard::mask('john@@gmail.com'));

        // Dam/quantity ekhono pass — domain letter guard ek-i.
        $this->assertFalse(ContactGuard::contains('mango@1200'));
        $this->assertFalse(ContactGuard::contains('mango@1200-1300'));
        $this->assertFalse(ContactGuard::contains('Mango 500 kg'));

        // Whitespace-only mask faka — ?: placeholder kaj korbe.
        $this->assertSame('', ContactGuard::mask('   '));
        $this->assertSame('', ContactGuard::maskText(" \t "));
        $this->assertSame('', ContactGuard::mask(''));
        $this->assertNull(ContactGuard::mask(null));
        $this->assertSame('—', ContactGuard::mask('  ') ?: '—');
    }

    public function test_v148_split_triple_email_and_shipment_guard(): void
    {
        // Tin field e bhag: john / com / @gmail. — jekono
        // order ei sajale email, pair/full e mile na.
        $this->assertTrue(ContactGuard::splitContains(
            ['john', 'com', '@gmail.']));
        $this->assertFalse(ContactGuard::splitContains(
            ['Mango', '500', 'kg']));

        $masked = ContactGuard::maskSplitRow(
            ['a' => 'john', 'b' => 'com', 'c' => '@gmail.'],
            ['a' => 'john', 'b' => 'com', 'c' => '@gmail.']);
        $this->assertSame(['a' => 'Hidden', 'b' => 'Hidden',
            'c' => 'Hidden'], $masked);

        // Sales shipment write-side eo ek-i triple guard.
        $om = $this->staff(StaffRole::OperationManager, 'Manager Ship V148');
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'john', 'country' => 'com',
            'status' => 'planned', 'note' => '@gmail.',
        ])->assertSessionHas('sales_error');
        $this->assertSame(0, Shipment::count());

        $this->post(route('shipments.store'), [
            'product' => 'Mango V148', 'country' => 'United Kingdom',
            'status' => 'planned', 'note' => 'Fresh',
        ])->assertSessionHas('sales_status');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v148_search_fragment_oracle_and_mango_500(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Search V148');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Search V148');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'john-at-gmail john/at/gmail john[at]gmail '
                .'gmail/dot/com a01712 01712a345',
            'product_name' => 'UniqueFruitV148',
            'email' => 'locked148@example.com',
        ]);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'Mango 500 Traders',
            'product_name' => 'MangoFruitV148',
            'email' => 'mango148@example.com',
        ]);

        $this->actingAs($viewer);
        foreach (['john-at-gmail', 'john/at/gmail', 'john[at]gmail',
            'gmail/dot/com', 'gmail', 'a01712', '01712a345'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()->assertDontSee('UniqueFruitV148');
        }

        // Spaced product search ekhono sobar jonno khola.
        $this->get('/sales/quotes?q='.urlencode('Mango 500'))
            ->assertOk()->assertSee('MangoFruitV148');
    }

    public function test_v148_dead_owner_quote_to_new_returns_to_pool(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Pool V148');
        $om = $this->staff(StaffRole::OperationManager, 'Manager Pool V148');
        $dead = $this->staff(StaffRole::SalesManager, 'Dead Pool V148');

        // Reviewing dead-owner quote new hole pool e ferot,
        // actor claim na.
        $quote = $this->quote(['assigned_to' => $dead->id,
            'status' => 'reviewing']);
        $dead->delete();
        $this->actingAs($sales)->post(route('quotes.status', $quote), [
            'status' => 'new',
        ])->assertSessionHas('quote_status');
        $this->assertNull($quote->fresh()->assigned_to);
        $this->assertSame('new', $quote->fresh()->status);

        // Same-status new touch eo pool ei jabe.
        $same = $this->quote(['assigned_to' => $dead->id,
            'status' => 'new', 'email' => 'same148@example.com']);
        $this->post(route('quotes.status', $same), ['status' => 'new'])
            ->assertSessionHas('quote_status');
        $this->assertNull($same->fresh()->assigned_to);

        // Reviewing/quoted move e claim actor er-i thakbe.
        $claim = $this->quote(['assigned_to' => $dead->id,
            'status' => 'reviewing', 'email' => 'claim148@example.com']);
        $this->post(route('quotes.status', $claim), ['status' => 'quoted'])
            ->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $claim->fresh()->assigned_to);

        // Alive owner er quote new hole owner bodlabe na.
        $alive = $this->quote(['assigned_to' => $sales->id,
            'status' => 'reviewing', 'email' => 'alive148@example.com']);
        $this->actingAs($om)->post(route('quotes.status', $alive), [
            'status' => 'new',
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $alive->fresh()->assigned_to);
    }

    public function test_v148_future_task_proof_and_proof_url_guard(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Proof V148');

        // Future task direct POST eo submit hobe na.
        $future = Task::create([
            'title' => 'Future proof V148',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);
        DB::table('tasks')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)]);
        $this->actingAs($sales)->post(
            route('tasks.submit-proof', $future->id), [
                'proof_note' => 'Done V148',
            ])->assertSessionHas('task_error',
                'Task not found. Refresh the page.');
        $this->assertSame('accepted', $future->fresh()->status);

        // Proof link e email/phone save hobe na.
        $task = Task::create([
            'title' => 'Proof link V148',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => 'normal',
        ]);
        $this->post(route('tasks.submit-proof', $task->id), [
            'proof_url' => 'https://example.com/proof?contact=john@gmail.com',
        ])->assertSessionHas('task_error');
        $this->assertSame('accepted', $task->fresh()->status);
        $this->post(route('tasks.submit-proof', $task->id), [
            'proof_url' => 'https://example.com/proof?call=01712345678',
        ])->assertSessionHas('task_error');
        $this->assertSame('accepted', $task->fresh()->status);

        // Porishkar link ekhono cholbe.
        $this->post(route('tasks.submit-proof', $task->id), [
            'proof_url' => 'https://example.com/proof-v148',
        ])->assertSessionHas('task_status');
        $this->assertSame('submitted', $task->fresh()->status);
    }

    public function test_v148_team_dashboard_title_priority_masked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Team V148');
        $split = Task::create([
            'title' => 'Call 0171234', 'brief' => 'Normal brief',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => '5678',
            'due_at' => now(),
        ]);
        $direct = Task::create([
            'title' => 'Call 01712345678', 'brief' => 'Normal brief',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'accepted', 'priority' => 'normal',
            'due_at' => now(),
        ]);

        $this->actingAs($sales);
        $page = new TeamDashboard;
        $page->mount();
        $row = collect($page->tasks)->firstWhere('id', $split->id);
        $this->assertNotNull($row);
        $json = json_encode($row);
        $this->assertFalse(
            str_contains($json, '0171234') && str_contains($json, '5678'),
            'Split phone fragments both visible on Team dashboard');

        $directRow = collect($page->tasks)->firstWhere('id', $direct->id);
        $this->assertNotNull($directRow);
        $this->assertStringNotContainsString(
            '01712345678', json_encode($directRow));
    }

    public function test_v148_weekly_scorecard_future_task_excluded(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Count V148');
        Task::create([
            'title' => 'Done now V148',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'approved', 'priority' => 'normal',
            'submitted_at' => now(), 'completed_at' => now(),
        ]);
        $future = Task::create([
            'title' => 'Done future V148',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'approved', 'priority' => 'normal',
            'submitted_at' => now(), 'completed_at' => now(),
        ]);
        DB::table('tasks')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)]);

        $this->actingAs($sales);
        $tools = new SalesTools;
        $tools->mount();
        $this->assertSame(1, $tools->weekly['tasks_done']);
        $this->assertSame(1, $tools->weekly['tasks_submitted']);
        $this->assertSame(1, $tools->scorecard['done_total']);
        $this->assertSame(1, $tools->scorecard['done_month']);
    }

    public function test_v148_delete_message_existence_oracle(): void
    {
        $salesA = $this->staff(StaffRole::SalesManager, 'Sales A V148');
        $salesB = $this->staff(StaffRole::SalesManager, 'Sales B V148');
        $om = $this->staff(StaffRole::OperationManager, 'Manager Msg V148');
        $service = app(ConversationService::class);
        $direct = $service->directBetween($salesA, $om);
        $mine = $service->send($salesA, $direct, 'Hello V148');

        // Onner message ar na-thaka id — ek-i uttor.
        $this->actingAs($salesB)->post(route('messages.delete', $mine->id))
            ->assertSessionHas('conversation_status', 'Already deleted.');
        $this->assertNotNull(Message::find($mine->id));
        $this->post(route('messages.delete', 999999))
            ->assertSessionHas('conversation_status', 'Already deleted.');

        // Nijer message delete ekhono hobe.
        $this->actingAs($salesA)->post(route('messages.delete', $mine->id))
            ->assertSessionHas('conversation_status', 'Message deleted.');
        $this->assertNull(Message::find($mine->id));
    }
}
