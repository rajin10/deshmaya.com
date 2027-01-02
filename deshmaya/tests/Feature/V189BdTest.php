<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\Product;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V189 BD/Quality: legacy role/status/tick separators, blank labels, follow-up share. */
class V189BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function legacyRole(User $user, string $role): User
    {
        DB::table('users')->where('id', $user->id)->update(['role' => $role]);

        return $user->fresh();
    }

    protected function quote(array $overrides = []): int
    {
        return DB::table('quote_requests')->insertGetId(array_merge([
            'name' => 'Buyer V189', 'company' => 'Imports V189',
            'email' => 'buyer189@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'created_at' => now(), 'updated_at' => now(),
        ], $overrides));
    }

    public function test_v189_quality_legacy_role_allowed_unknown_denied(): void
    {
        $quality = $this->legacyRole(
            $this->staff(StaffRole::QualityExport, 'Quality Legacy V189'),
            'quality export');

        $this->actingAs($quality);
        $this->assertTrue(QualityExportOps::canAccess());
        $this->post(route('export.shipments.store'), [
            'product' => 'Mango V189', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, Shipment::count());

        $unknown = $this->legacyRole(
            $this->staff(StaffRole::QualityExport, 'Unknown Role V189'),
            'quality boss');
        $this->actingAs($unknown);
        $this->assertFalse(QualityExportOps::canAccess());
        $this->post(route('export.shipments.store'), [
            'product' => 'Okra V189', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertForbidden();
        $this->assertSame(1, Shipment::count());
    }

    public function test_v189_legacy_om_assign_quote_no_enum_crash(): void
    {
        $om = $this->legacyRole(
            $this->staff(StaffRole::OperationManager, 'OM Legacy V189'),
            'operation manager');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales One V189');
        $salesTwo = $this->staff(StaffRole::SalesManager, 'Sales Two V189');

        // Closed quote + legacy buyer_type: duita OM check-i.
        $closedId = $this->quote([
            'status' => 'closed', 'assigned_to' => $sales->id,
            'buyer_type' => 'legacy type',
        ]);
        $this->actingAs($om)->post(route('bd.quotes.assign', $closedId), [
            'assigned_to' => $sales->id, 'buyer_type' => 'importer',
        ])->assertSessionHas('bd_status');
        $this->assertSame('importer',
            DB::table('quote_requests')->where('id', $closedId)
                ->value('buyer_type'));

        // Owner lock: legacy OM reassign korte parbe.
        $openId = $this->quote([
            'email' => 'open189@example.com',
            'assigned_to' => $sales->id, 'buyer_type' => 'importer',
        ]);
        $this->post(route('bd.quotes.assign', $openId), [
            'assigned_to' => $salesTwo->id, 'buyer_type' => 'importer',
        ])->assertSessionHas('bd_status');
        $this->assertSame($salesTwo->id,
            DB::table('quote_requests')->where('id', $openId)
                ->value('assigned_to'));
    }

    public function test_v189_in_transit_separator_pipeline_pulse_and_date_guard(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Transit V189');
        $shipments = [];
        foreach (['in transit', 'in-transit'] as $i => $status) {
            $shipments[] = Shipment::create([
                'product' => 'Mango Transit V189 '.$i,
                'product_name' => 'Mango Transit V189 '.$i,
                'destination' => 'Malaysia', 'country' => 'Malaysia',
                'origin' => 'Dhaka', 'status' => $status,
                'departure_date' => now('Asia/Dhaka')->subDay()->toDateString(),
                'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
                'created_by' => $quality->id,
            ]);
        }

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $pipeline = collect($page->pipeline)->keyBy('status');
        $this->assertSame(2, $pipeline['in_transit']['total']);
        $this->assertArrayNotHasKey('other', $pipeline);
        $this->assertSame(2, $page->pulse['in_transit']);
        $this->assertSame(['in_transit', 'in_transit'],
            collect($page->shipments)->pluck('status')->sort()->values()->all());

        // Departure muche fela jabe na — canonical guard.
        $shipment = $shipments[0]->fresh();
        $this->post(route('export.shipments.update', $shipment->id), [
            'product' => $shipment->product_name,
            'destination' => 'Malaysia', 'origin' => 'Dhaka',
            'status' => 'in_transit', 'departure_date' => '',
            'eta' => $shipment->eta->format('Y-m-d'),
            'expected_updated_at' => $shipment->updated_at->toDateTimeString(),
        ])->assertSessionHas('quality_error');
        $this->assertNotNull($shipment->fresh()->departure_date);

        // Future departure-o in-transit e badha (date guard).
        $shipment = $shipment->fresh();
        $this->post(route('export.shipments.update', $shipment->id), [
            'product' => $shipment->product_name,
            'destination' => 'Malaysia', 'origin' => 'Dhaka',
            'status' => 'in_transit',
            'departure_date' => now('Asia/Dhaka')->addDay()->toDateString(),
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            'expected_updated_at' => $shipment->updated_at->toDateTimeString(),
        ])->assertSessionHasErrors('departure_date');
    }

    public function test_v189_tick_separator_variant_done_percent_and_reopen_same_row(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick V189');
        $shipment = Shipment::create([
            'product' => 'Mango Tick V189', 'product_name' => 'Mango Tick V189',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'created_by' => $quality->id,
        ]);
        $check = ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'Step',
            'item_key' => 'cold chain', 'is_done' => true,
            'done_by' => $quality->id, 'done_at' => now(),
        ]);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $row = collect($page->shipments)->firstWhere('id', $shipment->id);
        $this->assertTrue($row['steps']['cold_chain']['done']);
        $this->assertSame(17, $row['steps_percent']);
        $this->assertSame(17, $page->exportProgress['steps_percent']);

        // Casing/separator variant incoming-o ek-i row reopen.
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'STEP', 'item_key' => 'Cold-Chain', 'is_done' => 0,
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, ShipmentCheck::count());
        $fresh = $check->fresh();
        $this->assertFalse((bool) $fresh->is_done);
        $this->assertSame('cold_chain', $fresh->item_key);
        $this->assertSame('step', $fresh->kind);
    }

    public function test_v189_blank_by_reviewer_and_product_labels(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Blank V189');
        $blank = $this->staff(StaffRole::QualityExport, 'Blank Name V189');
        DB::table('users')->where('id', $blank->id)->update(['name' => '   ']);

        $shipment = Shipment::create([
            'product' => 'Mango Blank V189',
            'product_name' => 'Mango Blank V189',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'created_by' => $quality->id,
        ]);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'done_by' => $blank->id, 'done_at' => now(),
        ]);
        QualityCheck::create([
            'product' => 'Mango Blank V189', 'decision' => 'pass',
            'checked_by' => $blank->id, 'shipment_id' => $shipment->id,
        ]);
        $task = Task::create([
            'title' => 'QA Blank V189', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $blank->id,
            'decision' => 'approved', 'score' => 5,
        ]);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $row = collect($page->shipments)->firstWhere('id', $shipment->id);
        $this->assertSame('—', $row['steps']['grading']['by']);
        $this->assertSame('—', $page->qualityChecks[0]['by']);
        $this->assertSame('—', $page->qa[0]['reviewer']);

        $product = Product::factory()->create([
            'name' => 'Gap Blank V189', 'is_active' => true,
            'season_months' => [1],
        ]);
        DB::table('products')->where('id', $product->id)
            ->update(['name' => '   ']);
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Blank V189');
        $this->actingAs($bd);
        request()->query->replace([]);
        $bdPage = new BdMarket;
        $bdPage->mount();
        $this->assertContains('Product?', $bdPage->productGap);
        $this->assertSame('Product?', $bdPage->season[0]['name']);
    }

    public function test_v189_followup_show_more_due_soon_not_starved(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Follow V189');
        $rows = [];
        for ($i = 1; $i <= 2000; $i++) {
            $rows[] = [
                'name' => 'Buyer V189', 'company' => 'Imports V189',
                'email' => 'overdue'.$i.'@example.com',
                'country' => 'Malaysia', 'product_name' => 'Mango',
                'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
                'follow_up_at' => now('Asia/Dhaka')->subDay()->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ];
            if (count($rows) === 500) {
                DB::table('quote_requests')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('quote_requests')->insert($rows);
        }
        $dueId = $this->quote([
            'email' => 'due189@example.com',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);

        $this->actingAs($bd);
        request()->query->replace(['followups' => 'all']);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(2001, $page->followUpsTotal);
        $this->assertCount(2000, $page->followUps);
        $this->assertContains($dueId,
            collect($page->followUps)->pluck('id')->all());
    }
}
