<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V151 BD/Quality: cross-record triple/pool, price exemption, graph pool, country oracle, QC re-hold, QA checklist, toggle args, draft. */
class V151BdTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Buyer Co V151',
            'email' => 'buyer151@example.com',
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

    public function test_v151_price_exemption_bd_mobile_caught(): void
    {
        foreach (['8,801,712,345,678', '880,171,234,5678',
            '1712, 345, 678', '88017×1234×5678',
            'john@gmail·com', 'john<at>gmail<dot>com',
            '01712 three four five six seven eight'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
        }
        foreach (['Mango 120, 130, 140, 150', '1200×800×600',
            '1,250,000', '500 kg, 2026 season'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v151_cross_record_triple_and_shipment_pool(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Triple V151');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '01712',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345',
        ])->assertSessionHas('bd_status');
        // Tin number tukro pair e mile na, tobuo save hobe na.
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(2, BdNote::count());

        // Shipment destination er half er sathe note half o na.
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Pool V151');
        $this->shipment($quality, ['destination' => '01712',
            'country' => 'Malaysia']);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => '345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(2, BdNote::count());

        // Sadharon note ekhono save hobe.
        $this->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Fair booth',
            'body' => 'Mango pack',
        ])->assertSessionHas('bd_status');
    }

    public function test_v151_cross_record_triple_display_masked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Display V151');
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        foreach (['01712', '345', '678'] as $title) {
            BdNote::create(['type' => 'market', 'title' => $title,
                'status' => 'open', 'event_date' => $tomorrow,
                'created_by' => $bd->id]);
        }
        BdPartner::create(['name' => 'Mango01712', 'status' => 'lead',
            'created_by' => $bd->id]);
        BdPartner::create(['name' => '345678Papaya', 'status' => 'lead',
            'created_by' => $bd->id]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $titles = array_column($page->notesByType['market'], 'title');
        $this->assertSame(['Hidden', 'Hidden', 'Hidden'], $titles);
        $this->assertSame(['Hidden', 'Hidden'],
            array_column($page->partners, 'name'));
    }

    public function test_v151_graph_triple_pool_filler_eviction(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Graph V151');
        for ($i = 0; $i < 5; $i++) {
            $this->quote(['country' => 'john',
                'product_name' => 'Mango']);
            $this->quote(['country' => 'Malaysia',
                'product_name' => '@gmail.']);
            $this->quote(['country' => 'Singapore',
                'product_name' => 'com']);
        }
        for ($i = 1; $i <= 42; $i++) {
            $this->quote(['country' => 'United Kingdom',
                'product_name' => 'P'.$i]);
        }

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $countries = array_column($page->byCountry, 'label');
        $products = array_column($page->byProduct, 'label');
        $this->assertNotContains('john', $countries);
        $this->assertNotContains('@gmail.', $products);
        $this->assertNotContains('com', $products);
        $this->assertContains('Hidden', $countries);
    }

    public function test_v151_country_filter_and_target_oracle_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Country V151');
        $this->quote(['country' => 'London 01712',
            'product_name' => 'UniqueFruitV151']);
        $this->quote(['country' => 'United Kingdom',
            'product_name' => 'Mango']);

        $this->actingAs($bd)->get(
            '/business-development/market?country='
            .urlencode('London 01712'))
            ->assertOk()->assertDontSee('UniqueFruitV151');

        $month = now('Asia/Dhaka')->format('Y-m');
        $this->post(route('bd.targets.store'), [
            'country' => 'London 01712', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_error');
        $this->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
    }

    public function test_v151_qc_rehold_after_release(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Rehold V151');
        $shipment = $this->shipment($quality, ['status' => 'packing']);
        $payload = ['product' => 'Papaya', 'decision' => 'hold',
            'note' => 'Moisture high V151',
            'shipment_id' => $shipment->id];

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), $payload)
            ->assertSessionHas('quality_status');
        $this->assertSame('held', $shipment->fresh()->status);
        $this->assertSame(1, QualityCheck::count());

        // Hubohu double-submit dedupe ek-i thakbe.
        $this->post(route('export.quality-checks.store'), $payload)
            ->assertSessionHas('quality_error');
        $this->assertSame(1, QualityCheck::count());

        // OM release er pore ek-i hold abar bosbe. Fresh
        // model e release — purono instance e status age
        // thekei packing chilo bole save no-op hoto.
        $shipment->fresh()->forceFill(['status' => 'packing'])->save();
        $this->post(route('export.quality-checks.store'), $payload)
            ->assertSessionHas('quality_status');
        $this->assertSame('held', $shipment->fresh()->status);
        $this->assertSame(2, QualityCheck::count());
    }

    public function test_v151_qa_replay_checklist_mismatch(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V151');
        $worker = $this->staff(StaffRole::Social, 'Worker QA V151');
        $task = Task::create(['title' => 'V151 checklist task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $quality = app(QualityService::class);

        $review = $quality->review($om, $task, 'approved', 5,
            ['Pack' => true, 'Label' => true], null, 'Clean V151');
        $this->assertSame(1, QaReview::count());

        // Hubohu replay success, notun row na.
        $again = $quality->review($om, $task->fresh(), 'approved', 5,
            ['Label' => true, 'Pack' => true], null, 'Clean V151');
        $this->assertSame($review->id, $again->id);
        $this->assertSame(1, QaReview::count());

        // Checklist ulta hole already-reviewed error.
        try {
            $quality->review($om, $task->fresh(), 'approved', 5,
                ['Pack' => false, 'Label' => false], null, 'Clean V151');
            $this->fail('Checklist mismatch replay success holo.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('submitted work',
                $e->getMessage());
        }
        $this->assertSame(1, QaReview::count());
    }

    public function test_v151_toggle_hold_bad_args_and_missing(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Toggle V151');
        $shipment = $this->shipment($quality, ['status' => 'packing']);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->toggleHold([], [], []);
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertSame('Shipment not found. Refresh the page.',
            session('quality_error'));

        $page->toggleHold(999999, 'packing',
            $shipment->updated_at?->toDateTimeString());
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertSame('Shipment not found. Refresh the page.',
            session('quality_error'));

        // Normal toggle ekhono cholbe.
        $page->toggleHold($shipment->id, 'packing',
            $shipment->fresh()->updated_at?->toDateTimeString());
        $this->assertSame('held', $shipment->fresh()->status);
    }

    public function test_v151_note_draft_script_checks_separator_email(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Draft V151');
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee('gmail', false)
            ->assertSee('[,\\-_;:', false)
            ->assertSee('<at>', false);
    }
}
