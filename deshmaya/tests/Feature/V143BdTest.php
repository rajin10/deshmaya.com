<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\DailyUpdate;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use App\Support\ContactGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V143 BD: contact seam, split-mask keep, legacy type casing. */
class V143BdTest extends TestCase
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
        return QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Hidden Imports Ltd',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new', ...$extra,
        ]);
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

    public function test_v143_contact_guard_seam_and_long_run(): void
    {
        foreach (['01712call 345678', '01712 call345678',
            '01712verylongwordddd345678',
            '01712 verylongwordddd 345678',
            'john/at/gmail/dot/com'] as $bad) {
            $this->assertTrue(ContactGuard::contains($bad), $bad);
        }
        foreach (['1200x800x600', '500 kg, 2026 season'] as $ok) {
            $this->assertFalse(ContactGuard::contains($ok), $ok);
        }
        $this->assertStringContainsString('Hidden',
            ContactGuard::maskText('Call 01712call 345678 now'));
    }

    public function test_v143_split_masked_shipment_eta_edit_keeps_fields(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V143');
        $shipment = $this->shipment($quality, [
            'product' => 'Mango 01712', 'product_name' => 'Mango 01712',
            'destination' => '345678 road', 'country' => '345678 road',
            'origin' => 'Dhaka', 'note' => 'Keep this note',
        ]);
        $check = ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
            'note' => '345678 please',
        ]);
        $eta = now('Asia/Dhaka')->addDays(7)->toDateString();

        // Split-masked input faka ashe; ETA-only save e
        // destination/origin/note muche jabe na.
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), [
                'product' => '', 'destination' => '', 'origin' => '',
                'note' => '', 'status' => 'packing', 'eta' => $eta,
                'expected_updated_at' => $shipment->updated_at
                    ?->toDateTimeString(),
            ])->assertSessionHas('quality_status');
        $fresh = $shipment->fresh();
        $this->assertSame('345678 road', $fresh->destination);
        $this->assertSame('345678 road', $fresh->country);
        $this->assertSame('Dhaka', $fresh->origin);
        $this->assertSame('Keep this note', $fresh->note);
        $this->assertSame($eta, $fresh->eta?->format('Y-m-d'));

        // Split-masked tick note o faka save e keep hobe.
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => '', 'is_done' => 1,
            'expected_updated_at' => $check->updated_at
                ?->toDateTimeString(),
        ])->assertSessionHas('quality_status');
        $freshCheck = $check->fresh();
        $this->assertSame('345678 please', $freshCheck->note);
        $this->assertTrue((bool) $freshCheck->is_done);
    }

    public function test_v143_split_masked_buyer_type_not_cleared(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V143');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V143');
        $quote = $this->quote([
            'country' => 'Mango 01712', 'product_name' => '345678',
            'buyer_type' => 'importer',
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->latest)->firstWhere('id', $quote->id);
        $this->assertNotNull($row);
        $this->assertSame('Hidden', $row['buyer_type']);
        $this->assertNull($row['buyer_type_value']);
        $this->assertTrue($row['buyer_type_split']);
        $this->assertFalse($row['buyer_type_known']);

        // Blade field omit kore; assign save e buyer_type thakbe.
        $this->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'expected_updated_at' => $quote->updated_at
                ?->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame('importer', $quote->fresh()->buyer_type);
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
    }

    public function test_v143_assignee_and_qa_reviewer_split_masked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Mask V143');
        $sales = $this->staff(StaffRole::SalesManager, '345678 Person');
        $quote = $this->quote([
            'product_name' => 'Mango 01712', 'buyer_type' => 'importer',
            'assigned_to' => $sales->id,
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->latest)->firstWhere('id', $quote->id);
        $this->assertNotNull($row);
        $this->assertSame('Hidden', $row['assignee_name']);
        $this->assertSame('Hidden', $row['product']);
        $this->assertStringNotContainsString('345678',
            json_encode($page->latest));

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Mask V143');
        $reviewer = $this->staff(StaffRole::OperationManager, '345678 Person');
        $task = Task::create([
            'title' => 'Call 01712', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $reviewer->id,
            'decision' => 'approved', 'score' => 5,
        ]);

        $this->actingAs($quality);
        $qualityPage = new QualityExportOps;
        $qualityPage->mount();
        $this->assertSame('Hidden', $qualityPage->qa[0]['reviewer']);
        $this->assertSame('Hidden', $qualityPage->qa[0]['task']);
        $this->assertStringNotContainsString('345678',
            json_encode($qualityPage->qa));
    }

    public function test_v143_invisible_only_daily_update_rejected(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Daily V143');
        $update = DailyUpdate::create([
            'user_id' => $bd->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Real plan', 'status' => 'draft',
        ]);

        $this->actingAs($bd)->post(route('daily-updates.store'), [
            'plan' => "\u{00A0}\u{200B}", 'status' => 'draft',
        ])->assertSessionHasErrors('plan');
        $this->assertSame('Real plan', $update->fresh()->plan);
    }

    public function test_v143_legacy_type_casing_duplicate_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Type V143');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Fair plan',
            'body' => 'Meet buyers', 'country' => 'United Kingdom',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['type' => ' Market ']);
        $partner = BdPartner::create([
            'name' => 'Acme Imports', 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => 'lead',
            'created_by' => $bd->id,
        ]);
        DB::table('bd_partners')->where('id', $partner->id)
            ->update(['type' => ' Importer ']);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Fair plan',
            'body' => 'Meet buyers', 'country' => 'United Kingdom',
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());

        $this->post(route('bd.partners.store'), [
            'name' => 'Acme Imports', 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => 'lead',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdPartner::count());

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Type V143');
        $check = QualityCheck::create([
            'product' => 'Papaya', 'grade' => 'A', 'note' => 'Checked',
            'decision' => 'pass', 'score' => 5,
            'checked_by' => $quality->id,
        ]);
        DB::table('quality_checks')->where('id', $check->id)
            ->update(['decision' => ' Pass ']);

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Papaya', 'grade' => 'A',
                'note' => 'Checked', 'decision' => 'pass', 'score' => 5,
            ])->assertSessionHas('quality_error');
        $this->assertSame(1, QualityCheck::count());
    }
}
