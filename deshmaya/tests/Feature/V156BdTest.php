<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\BdTarget;
use App\Models\ContactMessage;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V156 BD/Quality: QA tick strict, draft separator, target twin, already-deleted, contact pool, fragment market, QC twin. */
class V156BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v156_qa_checklist_tick_type_strict(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Qa V156');
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Qa V156');
        $task = Task::create([
            'title' => 'QA tick V156', 'assigned_to' => $quality->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        $item = $task->checklist()->create([
            'label' => 'Photo clear V156', 'is_done' => true]);

        foreach ([[1], '01'] as $bad) {
            $this->actingAs($om)->postJson(
                route('tasks.qa-review', $task->id), [
                    'decision' => 'approved',
                    'checklist' => [$item->id => $bad],
                ])->assertStatus(422);
            $this->assertSame(0, QaReview::count());
            $this->assertSame('submitted', $task->fresh()->status);
        }
        // 1.0 json_encode e "1" — raw JSON e float tick.
        $this->actingAs($om)->call('POST',
            route('tasks.qa-review', $task->id), [], [], [],
            ['CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json'],
            '{"decision":"approved","checklist":{"'
            .$item->id.'":1.0}}')->assertStatus(422);
        $this->assertSame(0, QaReview::count());
        $this->assertSame('submitted', $task->fresh()->status);

        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved',
            'checklist' => [$item->id => '1'],
        ])->assertSessionHas('quality_status');
        $review = QaReview::firstOrFail();
        $this->assertTrue($review->checklist['Photo clear V156']);
    }

    public function test_v156_draft_separator_phone_not_saved(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        // Phone-run separator class e pipe/bullet/en-dash thakbe.
        $this->assertStringContainsString(
            '[\s\-().\/|•·—–_:;*]', $blade);
    }

    public function test_v156_target_norm_twin_owner_and_om_merge(): void
    {
        $bdA = $this->staff(StaffRole::BusinessDevelopment, 'BD A V156');
        $bdB = $this->staff(StaffRole::BusinessDevelopment, 'BD B V156');
        $om = $this->staff(StaffRole::OperationManager, 'OM Target V156');
        $month = now('Asia/Dhaka')->format('Y-m');
        BdTarget::create([
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bdA->id]);
        $twinB = BdTarget::create([
            'country' => 'United  Kingdom', 'month' => $month,
            'target_enquiries' => 20, 'created_by' => $bdB->id]);

        // B nijer twin update parbe, owner error na.
        $this->actingAs($bdB)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status', 'Target saved.');
        $this->assertSame(25, (int) $twinB->fresh()->target_enquiries);

        // OM save e extra twin merge-delete, ek row thakbe.
        $this->actingAs($om)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 30,
        ])->assertSessionHas('bd_status', 'Target saved.');
        $rows = BdTarget::where('month', $month)->get()
            ->filter(fn ($t) => \App\Support\TextGuard::normKey($t->country)
                === 'united kingdom');
        $this->assertCount(1, $rows);
        $this->assertSame(30, (int) $rows->first()->target_enquiries);
    }

    public function test_v156_concurrent_delete_already_deleted_not_404(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Del V156');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Gone note V156',
            'status' => 'open', 'created_by' => $bd->id]);
        $stale = BdNote::findOrFail($note->id);
        DB::table('bd_notes')->where('id', $note->id)->delete();

        // Route binding stale model diye direct controller call:
        // locked re-fetch null hole 404 na, flash error.
        $request = \Illuminate\Http\Request::create(
            '/bd/notes/'.$stale->id.'/delete', 'POST');
        $request->setUserResolver(fn () => $bd);
        $response = app(\App\Http\Controllers\BdMarketController::class)
            ->deleteNote($request, $stale);
        $this->assertSame(
            'Already deleted. Refresh the page.',
            session('bd_error'));
        $this->assertTrue($response->isRedirect());
    }

    public function test_v156_contact_message_fragment_blocks_note_half(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Pool V156');
        ContactMessage::create([
            'name' => 'Buyer', 'email' => 'pool156@example.com',
            'country' => '01712', 'subject' => 'Enquiry',
            'message' => 'Hello', 'status' => 'new',
        ]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
    }

    public function test_v156_fragment_country_not_new_market(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Frag V156');
        QuoteRequest::create([
            'name' => 'Buyer', 'email' => 'frag156@example.com',
            'country' => 'London 01712', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
        ]);
        QuoteRequest::create([
            'name' => 'Buyer Two', 'email' => 'frag2-156@example.com',
            'country' => 'Malaysia', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $labels = array_column($page->newMarkets, 'label');
        $this->assertNotContains('London 01712', $labels);
        $this->assertContains('Malaysia', $labels);
    }

    public function test_v156_qc_usable_twin_product(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V156');
        $shipment = Shipment::create([
            'product' => 'Mango', 'product_name' => '---',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);

        // Product faka: usable twin (Mango) bosbe, dead-end na.
        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'shipment_id' => $shipment->id, 'product' => '',
                'decision' => 'pass',
            ])->assertSessionHas('quality_status');
        $this->assertSame('Mango',
            QualityCheck::firstOrFail()->product);
    }
}
