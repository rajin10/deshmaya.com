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

/** V190 BD/Quality: separator types, NBSP transit/role/params, qa-review, blank labels. */
class V190BdTest extends TestCase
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

    public function test_v190_separator_note_partner_buyer_type(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Sep V190');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Import Rule Note V190',
            'country' => 'Malaysia', 'status' => 'open', 'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['type' => 'import rule']);
        $partner = BdPartner::create([
            'name' => 'Ethnic Partner V190', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Buyer', 'created_by' => $bd->id,
        ]);
        DB::table('bd_partners')->where('id', $partner->id)
            ->update(['type' => 'ethnic grocery']);
        DB::table('quote_requests')->insert([
            'name' => 'Buyer V190', 'company' => 'Imports V190',
            'email' => 'ethnic190@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'buyer_type' => 'ethnic grocery',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($bd);
        request()->query->replace(['buyer_type' => 'ethnic grocery']);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame('ethnic_grocery', $page->buyerType);
        $this->assertContains($note->id,
            array_column($page->notesByType['import_rule'] ?? [], 'id'));
        $this->assertArrayNotHasKey('_other', $page->notesByType);
        $partnerRow = collect($page->partners)->firstWhere('id', $partner->id);
        $this->assertSame('ethnic_grocery', $partnerRow['type_value']);
        $this->assertContains('ethnic_grocery', $page->buyerTypes);
    }

    public function test_v190_nbsp_transit_and_quality_role(): void
    {
        $quality = $this->legacyRole(
            $this->staff(StaffRole::QualityExport, 'Quality NBSP V190'),
            "quality\u{00A0}export");
        Shipment::create([
            'product' => 'Mango Transit V190',
            'product_name' => 'Mango Transit V190',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => "in\u{00A0}transit",
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'created_by' => $quality->id,
        ]);

        $this->actingAs($quality);
        $this->assertTrue(QualityExportOps::canAccess());
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $pipeline = collect($page->pipeline)->keyBy('status');
        $this->assertSame(1, $pipeline['in_transit']['total']);
        $this->assertArrayNotHasKey('other', $pipeline);
        $this->assertSame(1, $page->pulse['in_transit']);
    }

    public function test_v190_qa_review_separator_pulse_chart_scorecard(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality QA V190');
        $task = Task::create([
            'title' => 'QA Review V190', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => 'qa review']);

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertSame(1, $page->pulse['qa_waiting']);
        $this->assertSame(0, $page->pulse['my_open']);
        $qaRow = collect($page->charts['tasks']['rows'] ?? [])
            ->firstWhere('label', 'QA review');
        $this->assertSame(1, $qaRow['total'] ?? null);

        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD QA V190');
        $bdTask = Task::create([
            'title' => 'BD QA V190', 'assigned_to' => $bd->id,
            'assigned_by' => $bd->id, 'status' => 'submitted',
        ]);
        DB::table('tasks')->where('id', $bdTask->id)
            ->update(['status' => 'qa-review']);
        $this->actingAs($bd);
        $bdPage = new BdMarket;
        $bdPage->mount();
        $open = collect($bdPage->scorecard)->firstWhere('label', 'My open tasks');
        $this->assertSame(0, $open['value']);
    }

    public function test_v190_nbsp_params_calendar_and_people(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Param V190');
        $legacySales = $this->legacyRole(
            $this->staff(StaffRole::SalesManager, 'Sales Legacy V190'),
            'sales manager');
        $blankName = $this->staff(StaffRole::Social, 'Blank Name V190');
        DB::table('users')->where('id', $blankName->id)
            ->update(['name' => "\u{00A0}"]);
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Calendar V190',
            'country' => 'Malaysia', 'status' => 'open',
            'event_date' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['title' => '   ']);

        $this->actingAs($bd);
        request()->query->replace([
            'notes' => "\u{00A0}ALL\u{200B}",
            'partners' => "\u{00A0}all",
            'targets' => "all\u{00A0}",
            'followups' => "\u{200B}all",
            'source' => "\u{00A0}QUOTE",
        ]);
        $page = new BdMarket;
        $page->mount();
        $this->assertTrue($page->showAllNotes);
        $this->assertTrue($page->showAllPartners);
        $this->assertTrue($page->showAllTargets);
        $this->assertTrue($page->showAllFollowUps);
        $this->assertSame('quote', $page->source);
        $labels = collect($page->calendar)->pluck('label')->all();
        $this->assertContains('Market note: Note?', $labels);
        $people = collect($page->people)->keyBy('id');
        $this->assertTrue($people->has($legacySales->id));
        $this->assertStringStartsWith('—', $people[$blankName->id]['name']);
        $this->assertTrue(collect($page->salesUsers)
            ->contains('id', $legacySales->id));
    }

    public function test_v190_quality_nbsp_show_all_params(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Param V190');
        $this->actingAs($quality);
        request()->query->replace([
            'shipments' => "\u{00A0}ALL",
            'qc_shipments' => "all\u{200B}",
            'qc' => "\u{00A0}all\u{00A0}",
            'qa' => "\u{200B}all",
        ]);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertTrue($page->showAllShipments);
        $this->assertTrue($page->showAllQcShipments);
        $this->assertTrue($page->showAllQc);
        $this->assertTrue($page->showAllQa);
    }
}
