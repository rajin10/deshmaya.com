<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V191 BD/Quality: NBSP delivered/note/buyer/partner/qa/done. */
class V191BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v191_nbsp_delivered_not_in_qc_options(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V191');
        $delivered = Shipment::create([
            'product' => 'Delivered QC V191',
            'product_name' => 'Delivered QC V191',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
            'created_by' => $quality->id,
        ]);
        DB::table('shipments')->where('id', $delivered->id)
            ->update(['status' => "\u{00A0}delivered\u{200B}"]);
        $planned = Shipment::create([
            'product' => 'Planned QC V191',
            'product_name' => 'Planned QC V191',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(4)->toDateString(),
            'created_by' => $quality->id,
        ]);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $ids = array_column($page->qcShipmentOptions, 'id');
        $this->assertNotContains($delivered->id, $ids);
        $this->assertContains($planned->id, $ids);
    }

    public function test_v191_nbsp_import_rule_note_section_and_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V191');
        $note = BdNote::create([
            'type' => 'import_rule', 'title' => 'Import Rule NBSP V191',
            'body' => 'Rule body V191', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['type' => "import\u{00A0}rule"]);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertContains($note->id,
            array_column($page->notesByType['import_rule'] ?? [], 'id'));
        $this->assertArrayNotHasKey('_other', $page->notesByType);

        $this->post(route('bd.notes.store'), [
            'type' => 'import_rule', 'title' => 'Import Rule NBSP V191',
            'body' => 'Rule body V191', 'country' => 'Malaysia',
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v191_nbsp_ethnic_grocery_buyer_type_filter(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Buyer V191');
        DB::table('quote_requests')->insert([
            'name' => 'Buyer V191', 'company' => 'Imports V191',
            'email' => 'ethnic191@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'buyer_type' => "ethnic\u{00A0}grocery",
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($bd);
        request()->query->replace(['buyer_type' => 'ethnic_grocery']);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame('ethnic_grocery', $page->buyerType);
        $this->assertContains('ethnic_grocery', $page->buyerTypes);
        $row = collect($page->latest)->firstWhere('product', 'Mango');
        $this->assertNotNull($row);
        $this->assertSame('ethnic_grocery', $row['buyer_type_value']);
        $this->assertTrue($row['buyer_type_known']);
    }

    public function test_v191_nbsp_ethnic_grocery_partner_duplicate_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Partner V191');
        $partner = BdPartner::create([
            'name' => 'Ethnic Partner V191', 'country' => 'Malaysia',
            'type' => 'ethnic_grocery', 'status' => 'talking',
            'contact_note' => 'Buyer', 'created_by' => $bd->id,
        ]);
        DB::table('bd_partners')->where('id', $partner->id)
            ->update(['type' => "ethnic\u{00A0}grocery"]);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Ethnic Partner V191', 'country' => 'Malaysia',
            'type' => 'ethnic_grocery', 'status' => 'talking',
            'contact_note' => 'Buyer',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdPartner::count());
    }

    public function test_v191_nbsp_qa_pulse_chart_and_done_note_calendar(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality QA V191');
        $task = Task::create([
            'title' => 'QA NBSP V191', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => "qa\u{00A0}review"]);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertSame(1, $page->pulse['qa_waiting']);
        $this->assertSame(0, $page->pulse['my_open']);
        $qaRow = collect($page->charts['tasks']['rows'] ?? [])
            ->firstWhere('label', 'QA review');
        $this->assertSame(1, $qaRow['total'] ?? null);

        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Done V191');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Done Note V191',
            'country' => 'Malaysia', 'status' => 'done',
            'event_date' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['status' => "\u{00A0}done\u{200B}"]);
        $this->actingAs($bd);
        $bdPage = new BdMarket;
        $bdPage->mount();
        $labels = collect($bdPage->calendar)->pluck('label')->all();
        $this->assertNotContains('Market note: Done Note V191', $labels);
    }
}
