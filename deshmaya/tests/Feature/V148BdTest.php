<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\PageView;
use App\Models\QaReview;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V148 BD/Quality: graph split, country oracle, QA reverse, pins, tie-break, paths. */
class V148BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function shipment(User $by, array $extra = []): Shipment
    {
        return Shipment::create([
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $by->id, ...$extra,
        ]);
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Buyer Co V148',
            'email' => 'buyer148@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'status' => 'new', ...$extra,
        ]);
    }

    public function test_v148_split_halves_hidden_in_graphs_and_monthly(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Graph V148');
        $this->quote(['country' => '01712', 'product_name' => '345678']);
        $this->quote();

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $countries = array_column($page->byCountry, 'label');
        $products = array_column($page->byProduct, 'label');
        $this->assertNotContains('01712', $countries);
        $this->assertNotContains('345678', $products);
        $this->assertContains('Hidden', $countries);
        $this->assertContains('Hidden', $products);
        $this->assertSame('United Kingdom', $page->monthly['top_country']);
        $this->assertSame('Mango', $page->monthly['top_product']);
    }

    public function test_v148_contact_country_filter_is_not_an_oracle(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Oracle V148');
        $this->quote(['country' => '01712345678']);
        $this->quote();

        $this->actingAs($bd)
            ->get('/business-development/market?country=01712345678')
            ->assertOk();
        $page = new BdMarket;
        $page->mount();
        $this->assertSame('Hidden', $page->countryLabel);
        $this->assertSame(0, $page->latestTotal);
        $this->assertSame([], $page->latest);

        // Asol country filter ekhono kaj korbe.
        $this->get('/business-development/market?country=United%20Kingdom')
            ->assertOk();
        $pageTwo = new BdMarket;
        $pageTwo->mount();
        $this->assertSame(1, $pageTwo->latestTotal);
    }

    public function test_v148_qa_review_reverse_split_rejected(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V148');
        // V146: self-review bondho — worker er task OM review.
        $worker = $this->staff(StaffRole::QualityExport, 'Worker QA V148');
        $task = Task::create(['title' => 'V148 reverse task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);

        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'rework', 'defect_reason' => 'gmail.com',
            'note' => 'john@',
        ])->assertSessionHas('quality_error');
        $this->assertSame(0, QaReview::count());
        $this->assertSame('submitted', $task->fresh()->status);

        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved', 'defect_reason' => 'Packing',
            'note' => 'Clean and labelled',
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, QaReview::count());
    }

    public function test_v148_other_note_newest_pinned(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Other V148');
        for ($i = 0; $i < 10; $i++) {
            BdNote::create([
                'type' => 'legacy_type', 'title' => 'Old other '.$i,
                'status' => 'open', 'created_by' => $bd->id,
            ]);
        }
        $newest = BdNote::create([
            'type' => 'legacy_type', 'title' => 'Newest other V148',
            'status' => 'open', 'created_by' => $bd->id,
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(11, $page->noteTotals['_other']);
        $this->assertCount(10, $page->notesByType['_other']);
        $this->assertContains($newest->id,
            array_column($page->notesByType['_other'], 'id'));
    }

    public function test_v148_quality_pin_when_all_listed_held(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Held V148');
        for ($i = 0; $i < 100; $i++) {
            $this->shipment($quality, [
                'product' => 'HeldFruit '.$i,
                'product_name' => 'HeldFruit '.$i, 'status' => 'held',
                'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            ]);
        }
        $newest = $this->shipment($quality, [
            'product' => 'NewestHeldPinV148',
            'product_name' => 'NewestHeldPinV148', 'status' => 'planned',
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertCount(100, $page->shipments);
        $this->assertContains($newest->id,
            array_column($page->shipments, 'id'));
    }

    public function test_v148_shipment_edit_tick_note_split_and_eta_exemption(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick V148');
        $shipment = $this->shipment($quality);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'note' => '345678',
        ]);

        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment), [
                'product' => 'Mango 01712', 'destination' => 'Malaysia',
                'status' => 'packing',
            ])->assertSessionHasErrors('note');
        $this->assertSame('Papaya', $shipment->fresh()->product_name);

        // Legacy split row te ETA-only edit atke jabe na.
        $legacy = $this->shipment($quality, [
            'product' => 'Mango 01712', 'product_name' => 'Mango 01712',
        ]);
        ShipmentCheck::create([
            'shipment_id' => $legacy->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'note' => '345678',
        ]);
        $eta = now('Asia/Dhaka')->addDays(10)->toDateString();
        $this->post(route('export.shipments.update', $legacy), [
            'eta' => $eta,
        ])->assertSessionHas('quality_status');
        $this->assertSame($eta, $legacy->fresh()->eta?->toDateString());
    }

    public function test_v148_latest_same_second_newest_not_dropped(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Latest V148');
        for ($i = 0; $i < 16; $i++) {
            $this->quote(['product_name' => 'FruitV148 '.$i,
                'email' => 'buyer148_'.$i.'@example.com']);
        }
        DB::table('quote_requests')->update([
            'created_at' => now()->subHour()->toDateTimeString(),
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $products = array_column($page->latest, 'product');
        $this->assertCount(15, $page->latest);
        $this->assertContains('FruitV148 15', $products);
        $this->assertNotContains('FruitV148 0', $products);
    }

    public function test_v148_bd_shipment_route_newest_pinned(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Route V148');
        for ($i = 0; $i < 10; $i++) {
            $this->shipment($bd, [
                'product' => 'RouteFruit '.$i,
                'product_name' => 'RouteFruit '.$i,
                'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            ]);
        }
        $this->shipment($bd, [
            'product' => 'NewestRouteV148',
            'product_name' => 'NewestRouteV148', 'status' => 'planned',
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(11, $page->shipmentsTotal);
        $this->assertCount(10, $page->shipments);
        $this->assertContains('NewestRouteV148',
            array_column($page->shipments, 'product'));
    }

    public function test_v148_top_paths_masked_labels_merged(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Paths V148');
        $today = now('Asia/Dhaka')->toDateString();
        foreach ([10, 9, 8, 7, 6] as $views) {
            PageView::create(['path' => '/p'.$views,
                'viewed_on' => $today, 'views' => $views]);
        }
        PageView::create(['path' => '/products?email=a148@example.com',
            'viewed_on' => $today, 'views' => 3]);
        PageView::create(['path' => '/products?email=b148@example.com',
            'viewed_on' => $today, 'views' => 4]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertCount(5, $page->topPaths);
        $masked = collect($page->topPaths)
            ->firstWhere('label', '/products?email=Hidden');
        $this->assertNotNull($masked);
        $this->assertSame(7, $masked['value']);
        $this->assertNotContains('/p6',
            array_column($page->topPaths, 'label'));
    }
}
