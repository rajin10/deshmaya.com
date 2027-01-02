<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V194 BD/Quality: product graph hyphen, punctuation status lock, NBSP twin, NBSP target month, origin punctuation. */
class V194BdTest extends TestCase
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
            'name' => 'Buyer V194', 'company' => 'Buyer Co V194',
            'email' => 'buyer194-'.uniqid().'@example.com',
            'country' => 'Malaysia', 'product_name' => 'Mango',
            'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
        ], $extra));
    }

    public function test_v194_product_graph_hyphen_merged_and_gap(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Graph V194');
        $category = Category::create(['name' => 'Veg V194']);
        Product::create(['category_id' => $category->id,
            'name' => 'Green Chilli', 'is_active' => true]);
        $this->quote(['product_name' => 'Green-Chilli']);
        $this->quote(['product_name' => 'Green-Chilli']);
        $this->quote(['product_name' => 'Green Chilli']);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();

        $this->assertSame(1, $page->byProductTotal);
        $this->assertSame(3, $page->byProduct[0]['value']);
        $this->assertNotContains('Green Chilli', $page->productGap);
    }

    public function test_v194_punctuation_status_locks_hold(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Lock V194');
        $quote = $this->quote(['status' => 'closed']);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => 'closed.']);

        $this->actingAs($bd)->post(
            route('bd.quotes.assign', $quote->id), [
                'follow_up_at' => now('Asia/Dhaka')
                    ->addDay()->toDateString(),
            ])->assertSessionHas('bd_error',
                'Closed quote is locked; ask OM.');
        $this->assertNull($quote->fresh()->follow_up_at);

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Lock V194');
        $shipment = Shipment::create([
            'product' => 'Mango Lock V194',
            'product_name' => 'Mango Lock V194',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->subDay()->toDateString(),
            'created_by' => $quality->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => 'delivered.']);

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'shipment_id' => $shipment->id,
                'product' => 'Mango Lock V194', 'decision' => 'pass',
                'grade' => 'A', 'score' => 5, 'note' => 'Good V194',
            ])->assertSessionHasErrors('shipment_id');
        $this->assertSame(0, QualityCheck::count());
    }

    public function test_v194_nbsp_twin_falls_back_to_real_value(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V194');
        $shipment = Shipment::create([
            'product' => 'Mango Twin V194',
            'product_name' => 'Mango Twin V194',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'created_by' => $quality->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)->update([
            'product_name' => "\u{00A0}", 'destination' => "\u{00A0}",
        ]);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $row = collect($page->shipments)
            ->firstWhere('id', $shipment->id);
        $this->assertNotNull($row);
        $this->assertSame('Mango Twin V194', $row['product']);
        $this->assertSame('Malaysia', $row['destination']);
        $this->assertSame('Mango Twin V194', $row['product_input']);
        $this->assertSame('Malaysia', $row['destination_input']);
    }

    public function test_v194_nbsp_target_month_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Target V194');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => "\u{00A0}".$month]);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->targets)->firstWhere('id', $target->id);
        $this->assertNotNull($row);
        $this->assertSame($month, $row['month']);

        $this->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(25, $target->fresh()->target_enquiries);
        $this->assertSame($month, $target->fresh()->month);
    }

    public function test_v194_shipment_origin_punctuation_duplicate(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Origin V194');
        $payload = [
            'product' => 'Mango Origin V194', 'destination' => 'Malaysia',
            'origin' => 'Dhaka, Bangladesh', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'note' => 'Lot Origin V194',
        ];
        $this->actingAs($quality)
            ->post(route('export.shipments.store'), $payload)
            ->assertSessionHas('quality_status');
        $this->assertSame(1, Shipment::count());

        $payload['origin'] = 'Dhaka Bangladesh';
        $this->post(route('export.shipments.store'), $payload)
            ->assertSessionHas('quality_error');
        $this->assertSame(1, Shipment::count());
    }
}
