<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\Category;
use App\Models\PageView;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V186 BD/Quality: picker/assignee/product pool, legacy labels, path cap. */
class V186BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v186_bd_write_blocked_by_picker_name(): void
    {
        // Sales staffer er naam 01712 assign picker e dekhay,
        // kintu QA/QC/tick na korle BD pool e chilo na — note
        // e 345678 save hoye jora lege jeto.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Picker');
        $sales = $this->staff(StaffRole::SalesManager, '01712');

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());

        // Naam thik hole ek-i note save hobe (control).
        $sales->forceFill(['name' => 'Sales Picker'])->save();
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v186_bd_write_blocked_by_inactive_assignee_name(): void
    {
        // Inactive owner picker e nai, kintu follow-up/latest
        // row te naam dekhay — pool e chilo na.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Owner');
        $owner = $this->staff(StaffRole::SalesManager, '01812');
        $owner->forceFill(['is_active' => false])->save();
        QuoteRequest::create([
            'name' => 'Buyer V186', 'company' => 'Imports V186',
            'email' => 'buyer186@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $owner->id,
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
    }

    public function test_v186_bd_write_blocked_by_product_name(): void
    {
        // Active product er naam season calendar e dekhay —
        // pool e chilo na. Inactive product dekhay na, tai
        // control e save hobe.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Product');
        $category = Category::create(['name' => 'Fruit']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => '01712',
            'slug' => 'product-v186', 'is_active' => true,
        ]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());

        $product->forceFill(['is_active' => false])->save();
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v186_shipment_write_blocked_by_picker_name(): void
    {
        // Export pool BD field dhore, kintu picker naam na —
        // shipment product e 345678 save hoye BD page e picker
        // naam er sathe jora lege jeto.
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Picker');
        $sales = $this->staff(StaffRole::SalesManager, '01712');

        $this->actingAs($quality)
            ->post(route('export.shipments.store'), [
                'product' => '345678', 'destination' => 'Malaysia',
                'origin' => 'Dhaka', 'status' => 'planned',
            ])
            ->assertSessionHas('quality_error',
                'Do not add phone or email in shipment details.');
        $this->assertSame(0, Shipment::count());

        $sales->forceFill(['name' => 'Sales Picker'])->save();
        $this->post(route('export.shipments.store'), [
            'product' => '345678', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v186_legacy_known_labels_canonical_unknown_kept(): void
    {
        // Legacy 'TALKING'/'IMPORTER'/'OPEN'/'NEW' raw dekhaito
        // (blade ucfirst sudhu), partner type edit e preselect
        // o hoto na. Unknown legacy jemon ache temon-i thakbe.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Label V186');
        BdPartner::create([
            'name' => 'Partner V186', 'country' => 'Malaysia',
            'type' => 'IMPORTER', 'status' => 'TALKING',
            'contact_note' => 'Good buyer V186', 'created_by' => $bd->id,
        ]);
        BdPartner::create([
            'name' => 'Partner Two V186', 'country' => 'Malaysia',
            'type' => 'Custom_Type', 'status' => 'Waiting_On_Buyer',
            'contact_note' => 'Other buyer V186', 'created_by' => $bd->id,
        ]);
        BdNote::create([
            'type' => 'market', 'title' => 'Note V186',
            'country' => 'Malaysia', 'status' => 'OPEN',
            'created_by' => $bd->id,
        ]);
        $quote = QuoteRequest::create([
            'name' => 'Buyer Label V186', 'company' => 'Imports V186',
            'email' => 'label186@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'buyer_type' => 'WHOLESALER',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        // Legacy row: save hook chara status casing bosao.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => 'NEW']);
        Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'IN_TRANSIT',
            'created_by' => $bd->id,
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $partners = collect($page->partners)->keyBy('name');
        $this->assertSame('importer', $partners['Partner V186']['type']);
        $this->assertSame('talking', $partners['Partner V186']['status']);
        $this->assertSame('importer',
            $partners['Partner V186']['type_value']);
        $this->assertSame('Custom_Type',
            $partners['Partner Two V186']['type']);
        $this->assertSame('Waiting_On_Buyer',
            $partners['Partner Two V186']['status']);
        $this->assertSame('', $partners['Partner Two V186']['type_value']);
        $this->assertSame('open', $page->notesByType['market'][0]['status']);
        $latest = collect($page->latest)
            ->firstWhere('source', 'Quote');
        $this->assertSame('new', $latest['status']);
        $this->assertSame('wholesaler', $latest['buyer_type']);
        $this->assertSame('new', $page->followUps[0]['status']);
        $this->assertSame('In Transit',
            $page->shipments[0]['status_label']);
    }

    public function test_v186_top_paths_cap_shows_total(): void
    {
        // Top-5 path cap silent chilo — aro page ache kina
        // bojha jeto na.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Path V186');
        for ($i = 1; $i <= 7; $i++) {
            PageView::create([
                'path' => '/page-v186-'.$i,
                'viewed_on' => now('Asia/Dhaka')->toDateString(),
                'views' => 10 - $i,
            ]);
        }

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertCount(5, $page->topPaths);
        $this->assertSame(7, $page->topPathsTotal);

        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            'Showing {{ count($topPaths) }} of {{ $topPathsTotal }} pages.',
            $blade);
    }
}
