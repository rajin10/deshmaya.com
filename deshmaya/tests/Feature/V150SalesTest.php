<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Support\ContactGuard;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** V150 Sales: array old input, triple split, email separator, word phone, fullwidth key, future proof, shipment ETA. */
class V150SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports V150',
            'email' => 'buyer150s@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v150_array_old_input_home_does_not_500(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Array V150');
        $this->actingAs($sales)
            ->from('/sales')
            ->followingRedirects()
            ->post(route('tasks.quick'), [
                'title' => ['x'], 'assigned_to' => $sales->id,
            ])->assertOk();
        $this->from('/sales')
            ->followingRedirects()
            ->post(route('tasks.quick'), [
                'title' => 'Pack mango V150',
                'assigned_to' => [$sales->id],
            ])->assertOk();
    }

    public function test_v150_triple_split_with_filler_still_caught(): void
    {
        $filler = ['Pack the mango boxes', 'Check the seal quality',
            'Keep the cartons dry', 'Label every box clearly',
            'Move pallets near door'];
        $parts = ['678'];
        for ($i = 0; $i < 15; $i++) {
            if ($i === 5) {
                $parts[] = '01712';
            }
            if ($i === 10) {
                $parts[] = '345';
            }
            $parts[] = $filler[$i % 5];
        }
        // Filler beshi holeo 3-way split phone dhora porbe.
        $this->assertTrue(ContactGuard::splitContains($parts));

        $raw = [];
        foreach ($parts as $i => $part) {
            $raw['f'.$i] = $part;
        }
        $masked = ContactGuard::maskSplitRow($raw, $raw);
        $this->assertSame('Hidden', $masked['f0']);
        $this->assertSame('Hidden', $masked['f6']);
        $this->assertSame('Hidden', $masked['f12']);
        // Filler line dekha jabe, sudhu fragment lukabe.
        $this->assertSame('Pack the mango boxes', $masked['f1']);

        // Email triple o filler shoho dhora porbe.
        $emailParts = array_merge(['john'], $filler,
            ['com'], $filler, ['@gmail.'], $filler);
        $this->assertTrue(ContactGuard::splitContains($emailParts));
    }

    public function test_v150_email_separator_forms_caught(): void
    {
        foreach (['john@gmail/com', 'john@gmail|com',
            'john@gmail~com', 'john@gmail#com',
            'john@gmail com'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
            $this->assertSame('Hidden', ContactGuard::mask($bad), $bad);
        }
        $this->assertStringContainsString('Hidden',
            ContactGuard::maskText('Mail john@gmail/com please'));
        // Dam ar normal bakko ekhono pass.
        foreach (['mango@1200', 'mango@1200/1300',
            'meet@Dhaka city', 'Price 500 taka, mango 1200'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v150_search_separator_oracle_blocked(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Sep V150');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Sep V150');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'john@gmail/com john@gmail|com '
                .'john@gmail~com john@gmail#com gmail com',
            'product_name' => 'UniqueFruitV150',
            'email' => 'locked150@example.com',
        ]);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'Pointed Gourd Traders',
            'product_name' => 'pointed-gourd',
            'email' => 'gourd150@example.com',
        ]);

        $this->actingAs($viewer);
        foreach (['gmail/com', 'gmail|com', 'gmail~com',
            'gmail#com', 'gmail com'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()->assertDontSee('UniqueFruitV150');
        }
        // Normal product search ekhono cholbe.
        $this->get('/sales/quotes?q='.urlencode('pointed-gourd'))
            ->assertOk()->assertSee('pointed-gourd');
    }

    public function test_v150_non_ascii_local_and_word_phone_caught(): void
    {
        foreach (["jos\u{00E9}@gmail.com",
            "\u{0458}ohn@gmail.com",
            "john\u{FE0F}@gmail.com",
            '01712 please call me right now today 345678',
            '01712 call 345 call 678'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
        }
        $this->assertStringContainsString('Hidden',
            ContactGuard::maskText(
                'Note 01712 please call me right now today 345678 end'));
        // Dimension, dam ar normal note ekhono pass.
        foreach (['500 kg, 2026 season', '1200x800x600',
            'Pack 500 kg mango, ship in 2026 season',
            'mango@1200'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v150_fullwidth_norm_key_matches(): void
    {
        // Fullwidth "Price 500" ek-i key, duplicate save hobe na.
        $fullwidth = "\u{FF30}\u{FF52}\u{FF49}\u{FF43}\u{FF45} "
            ."\u{FF15}\u{FF10}\u{FF10}";
        $this->assertSame(TextGuard::normKey('Price 500'),
            TextGuard::normKey($fullwidth));
        $this->assertSame(TextGuard::normKey('United Kingdom'),
            TextGuard::normKey('United  Kingdom'));
        // Alada label alada-i thakbe.
        $this->assertNotSame(TextGuard::normKey('Price 500'),
            TextGuard::normKey('Price-500'));
        $this->assertNotSame(TextGuard::normKey('Mango'),
            TextGuard::normKey('Mangoes'));
    }

    public function test_v150_future_task_proof_photo_404(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Proof V150');
        $task = Task::create([
            'title' => 'Proof photo V150',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal',
        ]);
        Storage::fake('local');
        Storage::disk('local')->put(
            'task-proofs/'.$task->id.'/proof.jpg', 'img');
        $task->forceFill(['proof_path' =>
            'task-proofs/'.$task->id.'/proof.jpg'])->save();

        // Normal task er photo ekhono pawa jabe.
        $this->actingAs($sales)
            ->get(route('tasks.proof-photo', $task->id))
            ->assertOk();

        DB::table('tasks')->where('id', $task->id)
            ->update(['created_at' => now()->addDays(2)]);
        $this->get(route('tasks.proof-photo', $task->id))
            ->assertNotFound();
    }

    public function test_v150_future_task_checklist_toggle_blocked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Toggle V150');
        $normal = Task::create([
            'title' => 'Toggle normal V150',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal',
        ]);
        $normalItem = $normal->checklist()->create(
            ['label' => 'Pack box', 'sort' => 0]);
        $this->actingAs($sales)
            ->post(route('checklist.toggle', $normalItem->id),
                ['is_done' => 1]);
        $this->assertTrue($normalItem->fresh()->is_done);

        $future = Task::create([
            'title' => 'Toggle future V150',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'in_progress', 'priority' => 'normal',
        ]);
        $futureItem = $future->checklist()->create(
            ['label' => 'Pack box', 'sort' => 0]);
        DB::table('tasks')->where('id', $future->id)
            ->update(['created_at' => now()->addDays(2)]);

        $this->post(route('checklist.toggle', $futureItem->id),
            ['is_done' => 1]);
        $this->assertFalse($futureItem->fresh()->is_done);
    }

    public function test_v150_delivered_future_eta_without_eta_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Ship V150');
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        $today = now('Asia/Dhaka')->toDateString();
        $make = fn (string $product, string $status, string $eta) =>
            Shipment::create([
                'product' => $product, 'product_name' => $product,
                'country' => 'United Kingdom',
                'destination' => 'United Kingdom',
                'status' => $status, 'eta' => $eta,
                'note' => 'Fresh '.$product, 'created_by' => $om->id,
            ]);

        // Eta na pathiye delivered korleo future ETA badha.
        $planned = $make('Mango V150', 'planned', $tomorrow);
        $this->actingAs($om)
            ->post(route('shipments.update', $planned->id), [
                'status' => 'delivered',
            ])->assertSessionHas('sales_error');
        $this->assertSame('planned', $planned->fresh()->status);

        // Status-only packing future ETA shoho ekhono cholbe.
        $this->post(route('shipments.update', $planned->id), [
            'status' => 'packing',
        ])->assertSessionHas('sales_status');
        $this->assertSame('packing', $planned->fresh()->status);

        // Ajke ETA hole delivered cholbe.
        $ready = $make('Litchi V150', 'planned', $today);
        $this->post(route('shipments.update', $ready->id), [
            'status' => 'delivered',
        ])->assertSessionHas('sales_status');
        $this->assertSame('delivered', $ready->fresh()->status);

        // Legacy delivered unchanged ETA re-save atke jabe na.
        $legacy = $make('Jackfruit V150', 'delivered', $tomorrow);
        DB::table('shipments')->where('id', $legacy->id)
            ->update(['status' => 'Delivered']);
        $this->post(route('shipments.update', $legacy->id), [
            'status' => 'delivered',
        ])->assertSessionHas('sales_status');
    }
}
