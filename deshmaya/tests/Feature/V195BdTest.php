<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdTarget;
use App\Models\ContactMessage;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V195 BD/Quality: U.K. country, NBSP contact products, delivered. QC list, NBSP buyer_type, people label collision. */
class V195BdTest extends TestCase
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
            'name' => 'Buyer V195', 'company' => 'Buyer Co V195',
            'email' => 'buyer195-'.uniqid().'@example.com',
            'country' => 'Malaysia', 'product_name' => 'Mango',
            'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
        ], $extra));
    }

    public function test_v195_uk_dotted_country_target_and_filter(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD UK V195');
        $this->quote(['country' => 'United Kingdom',
            'company' => 'UK Co V195']);

        // 'U.K.' asol desh — target save hobe, filter eo
        // United Kingdom enquiry dekhabe.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'U.K.',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());

        request()->query->replace(['country' => 'U.K.']);
        $page = new BdMarket;
        $page->mount();
        $this->assertGreaterThanOrEqual(1, $page->latestTotal);
        $this->assertContains('United Kingdom',
            array_column($page->latest, 'country'));
    }

    public function test_v195_nbsp_contact_products_subject_fallback(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD NBSP V195');
        ContactMessage::create([
            'name' => 'Contact V195', 'email' => 'contact195@example.com',
            'country' => 'Malaysia', 'products' => "\u{00A0}",
            'subject' => 'Mango NBSP V195', 'message' => 'Hello V195',
            'status' => 'new',
        ]);

        // NBSP-only products subject lukabe na — latest,
        // graph, monthly top sob jaygay subject asbe.
        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertContains('Mango NBSP V195',
            array_column($page->latest, 'product'));
        $this->assertContains('Mango NBSP V195',
            array_column($page->byProduct, 'label'));
        $this->assertSame('Mango NBSP V195',
            $page->monthly['top_product'] ?? null);
    }

    public function test_v195_delivered_dot_not_in_qc_options(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Dot V195');
        $shipment = Shipment::create([
            'product' => 'Mango Dot V195',
            'product_name' => 'Mango Dot V195',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->subDay()->toDateString(),
            'created_by' => $quality->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => 'delivered.']);

        // 'delivered.' QC select/active progress e thakbe na.
        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertSame(0, $page->qcShipmentTotal);
        $this->assertSame([], $page->qcShipmentOptions);
        $this->assertSame(0, $page->exportProgress['active'] ?? -1);
    }

    public function test_v195_nbsp_buyer_type_assign_save_works(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Type V195');
        $quote = $this->quote();
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['buyer_type' => "\u{00A0}"]);

        // NBSP buyer_type blank-i — follow-up save atke
        // jabe na "set by Sales" bole.
        $followUp = now('Asia/Dhaka')->addDay()->toDateString();
        $this->actingAs($bd)->post(
            route('bd.quotes.assign', $quote->id), [
                'follow_up_at' => $followUp, 'buyer_type' => '',
            ])->assertSessionHas('bd_status');
        $this->assertSame($followUp,
            $quote->fresh()->follow_up_at?->toDateString());
    }

    public function test_v195_people_label_no_collision(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD People V195');
        $first = $this->staff(StaffRole::BusinessDevelopment, 'Rahim V195');
        $this->staff(StaffRole::BusinessDevelopment, 'Rahim V195');
        $this->staff(StaffRole::BusinessDevelopment,
            'Rahim V195 #'.$first->id);

        // Suffix deya label asol naam er sathe mile jabe na.
        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $labels = array_column($page->people, 'name');
        $this->assertCount(count($labels), array_unique($labels));
    }
}
