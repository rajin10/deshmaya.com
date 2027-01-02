<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\PageView;
use App\Models\QaReview;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V150 BD/Quality: aggregate/triple/cross split, legacy destination, double-submit, symbol reason. */
class V150BdTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Buyer Co V150',
            'email' => 'buyer150@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'status' => 'new',
        ], $extra));
    }

    protected function shipment(User $by, array $extra = []): Shipment
    {
        return Shipment::create(array_merge([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $by->id,
        ], $extra));
    }

    public function test_v150_new_markets_and_top_paths_hide_split_halves(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Aggregate V150');
        $this->quote(['country' => '01712', 'product_name' => '345678']);
        $this->quote();
        $today = now('Asia/Dhaka')->toDateString();
        PageView::create(['path' => '/a/01712', 'viewed_on' => $today, 'views' => 10]);
        PageView::create(['path' => '/b/345678', 'viewed_on' => $today, 'views' => 9]);
        PageView::create(['path' => '/products/mango', 'viewed_on' => $today, 'views' => 8]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $markets = array_column($page->newMarkets, 'label');
        $this->assertNotContains('01712', $markets);
        $this->assertContains('United Kingdom', $markets);

        $paths = array_column($page->topPaths, 'label');
        $this->assertNotContains('/a/01712', $paths);
        $this->assertNotContains('/b/345678', $paths);
        $this->assertContains('Hidden', $paths);
        $this->assertContains('/products/mango', $paths);
    }

    public function test_v150_destinations_chart_hides_split_half(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Chart V150');
        $this->shipment($quality, [
            'product' => '345678', 'product_name' => '345678',
            'destination' => '01712', 'country' => '01712',
        ]);
        $this->shipment($quality, [
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'United Kingdom', 'country' => 'United Kingdom',
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $rows = collect($page->charts['destinations']['rows']);
        $this->assertNotContains('01712', $rows->pluck('label')->all());
        $this->assertContains('United Kingdom', $rows->pluck('label')->all());
        $this->assertSame(1, $rows->firstWhere('label', 'Hidden')['total']);
        $this->assertSame(2, $rows->sum('total'));
    }

    public function test_v150_graph_triple_split_email_hidden(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Triple V150');
        $this->quote(['country' => 'john', 'product_name' => 'Mango']);
        $this->quote(['country' => 'Malaysia', 'product_name' => '@gmail.']);
        $this->quote(['country' => 'Singapore', 'product_name' => 'com']);
        $this->quote();

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $countries = array_column($page->byCountry, 'label');
        $products = array_column($page->byProduct, 'label');
        $this->assertNotContains('john', $countries);
        $this->assertNotContains('@gmail.', $products);
        $this->assertNotContains('com', $products);
        $this->assertContains('Hidden', $countries);
        $this->assertContains('Hidden', $products);
        // Sadharon label thik thakbe.
        $this->assertContains('United Kingdom', $countries);
        $this->assertContains('Malaysia', $countries);
        $this->assertContains('Mango', $products);
    }

    public function test_v150_cross_record_note_and_shipment_write_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Cross V150');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '01712',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Cross V150');
        // V161: export cross pool e BD note o ache — note
        // 01712 er sathe pair na banate choto fragment 017;
        // porer 345678 diye triple/pair ei atke jabe.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango 017', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_status');
        $this->post(route('export.shipments.store'), [
            'product' => 'Papaya', 'destination' => '345678',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_error');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v150_cross_record_legacy_display_masked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Legacy V150');
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        BdNote::create(['type' => 'market', 'title' => '01712',
            'status' => 'open', 'event_date' => $tomorrow,
            'created_by' => $bd->id]);
        BdNote::create(['type' => 'fair', 'title' => '345678',
            'status' => 'open', 'event_date' => $tomorrow,
            'created_by' => $bd->id]);
        BdPartner::create(['name' => '01712', 'status' => 'lead',
            'created_by' => $bd->id]);
        BdPartner::create(['name' => '345678', 'status' => 'lead',
            'created_by' => $bd->id]);
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Legacy V150');
        $this->shipment($quality, [
            'product' => 'Mango 01712', 'product_name' => 'Mango 01712',
        ]);
        $this->shipment($quality, [
            'destination' => '345678', 'country' => '345678',
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame('Hidden', $page->notesByType['market'][0]['title']);
        $this->assertSame('Hidden', $page->notesByType['fair'][0]['title']);
        $this->assertSame(['Hidden', 'Hidden'],
            array_column($page->calendar, 'label'));
        $this->assertSame(['Hidden', 'Hidden'],
            array_column($page->partners, 'name'));
        $bdShipments = collect($page->shipments);
        $this->assertNotContains('Mango 01712',
            $bdShipments->pluck('product')->all());
        $this->assertNotContains('345678',
            $bdShipments->pluck('destination')->all());

        $this->actingAs($quality);
        $qualityPage = new QualityExportOps;
        $qualityPage->mount();
        $shipments = collect($qualityPage->shipments);
        $this->assertNotContains('Mango 01712',
            $shipments->pluck('product')->all());
        $this->assertNotContains('345678',
            $shipments->pluck('destination')->all());
        $this->assertNotContains('345678',
            $shipments->pluck('destination_input')->all());
    }

    public function test_v150_ordinary_notes_and_shipments_still_save_and_show(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Ordinary V150');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Fair 2026',
            'body' => '500 kg, 2026 season',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Booth 45',
            'body' => '1200x800x600 carton',
        ])->assertSessionHas('bd_status');
        $this->assertSame(2, BdNote::count());

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Ordinary V150');
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango 500', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_status');
        $this->post(route('export.shipments.store'), [
            'product' => 'Papaya 2026', 'destination' => 'United Kingdom',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_status');
        $this->assertSame(2, Shipment::count());

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $titles = array_column($page->notesByType['market'], 'title');
        $this->assertContains('Fair 2026', $titles);
        $this->assertContains('Booth 45', $titles);
        $this->assertContains('Mango 500',
            array_column($page->shipments, 'product'));
        $this->assertContains('Papaya 2026',
            array_column($page->shipments, 'product'));
    }

    public function test_v150_legacy_long_destination_unchanged_edit_saves(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Long V150');
        $longDestination = 'United Kingdom '.str_repeat('a', 95);
        $this->assertSame(110, mb_strlen($longDestination));
        $shipment = $this->shipment($quality, [
            'destination' => $longDestination,
            'country' => 'United Kingdom',
        ]);
        $eta = now('Asia/Dhaka')->addDays(10)->toDateString();

        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment), [
                'destination' => $longDestination, 'eta' => $eta,
            ])->assertSessionHas('quality_status');
        $fresh = $shipment->fresh();
        $this->assertSame($eta, $fresh->eta?->toDateString());
        $this->assertSame($longDestination, $fresh->destination);
        $this->assertSame('United Kingdom', $fresh->country);

        // Bodlano destination e 100 cap ek-i thakbe.
        $this->post(route('export.shipments.update', $shipment), [
            'destination' => str_repeat('b', 101),
            'eta' => now('Asia/Dhaka')->addDays(12)->toDateString(),
        ])->assertSessionHasErrors('destination');
        $this->assertSame($longDestination, $shipment->fresh()->destination);
    }

    public function test_v150_toggle_hold_double_submit_already_done(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Hold V150');
        $shipment = $this->shipment($quality, ['status' => 'packing']);
        $stamp = $shipment->updated_at?->toDateTimeString();

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->toggleHold($shipment->id, 'packing', $stamp);
        $this->assertSame('held', $shipment->fresh()->status);
        $this->assertSame('Shipment on quality hold.',
            session('quality_status'));

        // Double-click: ek-i expected + purono stamp.
        $page->toggleHold($shipment->id, 'packing', $stamp);
        $this->assertSame('held', $shipment->fresh()->status);
        $this->assertSame('Shipment already on quality hold.',
            session('quality_status'));

        $heldStamp = $shipment->fresh()->updated_at?->toDateTimeString();
        $page->toggleHold($shipment->id, 'held', $heldStamp);
        $this->assertSame('packing', $shipment->fresh()->status);
        $page->toggleHold($shipment->id, 'held', $heldStamp);
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertStringContainsString('already released',
            (string) session('quality_status'));

        // ABA: status ghure held, stale stamp e error-i thakbe.
        $page->toggleHold($shipment->id, 'packing',
            $shipment->fresh()->updated_at?->toDateTimeString());
        $this->assertSame('held', $shipment->fresh()->status);
        $page->toggleHold($shipment->id, 'held', '2020-01-01 00:00:00');
        $this->assertSame('held', $shipment->fresh()->status);
        $this->assertSame('Changed in another tab. Refresh the page.',
            session('quality_error'));
    }

    public function test_v150_qa_double_submit_and_symbol_reasons(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V150');
        $worker = $this->staff(StaffRole::Social, 'Worker QA V150');
        $task = Task::create(['title' => 'V150 approve task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $payload = ['decision' => 'approved', 'score' => 5,
            'note' => 'Clean pack'];

        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), $payload)
            ->assertSessionHas('quality_status', 'Quality approved.');
        $this->post(route('tasks.qa-review', $task->id), $payload)
            ->assertSessionHas('quality_status', 'Quality approved.');
        $this->assertSame(1, QaReview::count());

        // Alada score hole already-reviewed error-i thakbe.
        $this->post(route('tasks.qa-review', $task->id),
            [...$payload, 'score' => 4])
            ->assertSessionHas('quality_error');
        $this->assertSame(1, QaReview::count());

        $reworkTask = Task::create(['title' => 'V150 rework task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $this->post(route('tasks.qa-review', $reworkTask->id), [
            'decision' => 'rework', 'score' => 2,
            'defect_reason' => 'Moisture high',
        ])->assertSessionHas('quality_status');
        $this->post(route('tasks.qa-review', $reworkTask->id), [
            'decision' => 'rework', 'score' => 2,
            'defect_reason' => 'Moisture high',
        ])->assertSessionHas('quality_status');
        $this->assertSame(2, QaReview::count());

        // Symbol-only karon cholbe na, asol karon cholbe.
        $symbolTask = Task::create(['title' => 'V150 symbol task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $this->post(route('tasks.qa-review', $symbolTask->id), [
            'decision' => 'rework', 'defect_reason' => '.',
        ])->assertSessionHasErrors('defect_reason');
        $this->post(route('tasks.qa-review', $symbolTask->id), [
            'decision' => 'approved', 'note' => '---',
        ])->assertSessionHasErrors('note');
        $this->assertSame(2, QaReview::count());
        $this->post(route('tasks.qa-review', $symbolTask->id), [
            'decision' => 'rework', 'defect_reason' => '50% moisture',
        ])->assertSessionHas('quality_status');
        $this->assertSame(3, QaReview::count());

        // Service diye symbol note ele faka dhora hobe.
        $serviceTask = Task::create(['title' => 'V150 service task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $review = app(QualityService::class)->review(
            $om, $serviceTask, 'approved', 5, [], null, '.');
        $this->assertNull($review->note);
    }

    public function test_v150_qc_symbol_note_rejected(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality QC V150');
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'product' => 'Mango', 'decision' => 'hold', 'note' => '.',
        ])->assertSessionHasErrors('note');
        $this->post(route('export.quality-checks.store'), [
            'product' => 'Mango', 'decision' => 'hold', 'note' => '---',
        ])->assertSessionHasErrors('note');
        $this->post(route('export.quality-checks.store'), [
            'product' => 'Mango', 'decision' => 'hold',
            'note' => 'Moisture high',
        ])->assertSessionHas('quality_status');
        $this->post(route('export.quality-checks.store'), [
            'product' => 'Mango', 'decision' => 'pass',
            'note' => '50% moisture',
        ])->assertSessionHas('quality_status');
    }

    public function test_v150_note_draft_script_checks_seam_split_email(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Draft V150');
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee("dmContactLike(parts.join(''))", false)
            ->assertSee("replace(/\\s*([@.])\\s*/g,'\$1')", false);
    }

    public function test_v150_contact_guard_word_and_unicode_forms(): void
    {
        $this->assertTrue(ContactGuard::contains('josé@gmail.com'));
        $this->assertTrue(ContactGuard::contains(
            '01712 please call me right now today 345678'));
        $this->assertTrue(ContactGuard::contains('01712 call 345 call 678'));
        $this->assertFalse(ContactGuard::contains('500 kg, 2026 season'));
        $this->assertFalse(ContactGuard::contains('1200x800x600'));

        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Guard V150');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'josé@gmail.com',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
    }
}
