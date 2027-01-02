<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdTarget;
use App\Models\DailyUpdate;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\User;
use App\Services\ExportImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V145 BD/Quality: import split, QC seam, group mask, whitespace legacy, export, duplicate. */
class V145BdTest extends TestCase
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
            'email' => 'buyer145@example.com', 'country' => 'United Kingdom',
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

    public function test_v145_import_split_contact_employee_and_task(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Import V145');
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Import V145');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Import V145');
        $exports = app(ExportImportService::class);

        $dry = $exports->importDryRun($om, 'employees', [[
            'name' => '01712', 'designation' => '345678',
            'email' => 'split145@example.com',
            'role' => StaffRole::BusinessDevelopment->value,
        ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('name/designation',
            implode(' ', $dry['errors']));

        $dry = $exports->importDryRun($om, 'tasks', [[
            'title' => '01712', 'brief' => '345678',
            'assignee_email' => $bd->email,
        ]]);
        $this->assertSame(0, $dry['ok']);
        $this->assertStringContainsString('title/brief',
            implode(' ', $dry['errors']));

        // Sales assignee contact dekhte pare — ager motoi ok.
        $dry = $exports->importDryRun($om, 'tasks', [[
            'title' => '01712', 'brief' => '345678',
            'assignee_email' => $sales->email,
        ]]);
        $this->assertSame(1, $dry['ok']);
    }

    public function test_v145_qc_note_split_with_shipment_and_tick_rejected(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Seam V145');
        $shipment = $this->shipment($quality, ['note' => '345678']);

        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => 'Papaya',
            'note' => '01712', 'decision' => 'pass',
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, QualityCheck::count());

        // Ulta: QC note age, shipment note pore bodlano.
        $second = $this->shipment($quality, [
            'product' => 'Banana', 'product_name' => 'Banana',
        ]);
        QualityCheck::create([
            'shipment_id' => $second->id, 'product' => 'Banana',
            'note' => '01712', 'decision' => 'pass',
            'checked_by' => $quality->id,
        ]);
        $this->post(route('export.shipments.update', $second->id), [
            'product' => 'Banana', 'destination' => 'Malaysia',
            'note' => '345678', 'status' => 'packing',
        ])->assertSessionHasErrors('note');
        $this->assertNull($second->fresh()->note);

        // Tick note QC note er satheo bhag kora jabe na.
        $this->post(route('export.shipments.check', $second->id), [
            'kind' => 'step', 'item_key' => 'grading', 'note' => '345678',
        ])->assertSessionHas('quality_error');

        // Legacy split row te ETA-only edit ekhono cholbe.
        $legacy = $this->shipment($quality, [
            'product' => 'Okra', 'product_name' => 'Okra',
            'note' => '345678',
        ]);
        QualityCheck::create([
            'shipment_id' => $legacy->id, 'product' => 'Okra',
            'note' => '01712', 'decision' => 'pass',
            'checked_by' => $quality->id,
        ]);
        $this->post(route('export.shipments.update', $legacy->id), [
            'product' => 'Okra', 'destination' => 'Malaysia',
            'status' => 'packing',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
        ])->assertSessionHas('quality_status');
    }

    public function test_v145_group_mask_covers_shipment_fields(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Group V145');
        $shipment = $this->shipment($quality, [
            'product' => 'Mango 01712', 'product_name' => 'Mango 01712',
        ]);
        ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
            'note' => '345678',
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $row = collect($page->shipments)->firstWhere('id', $shipment->id);
        $this->assertNotNull($row);
        $this->assertSame('Hidden', $row['product']);
        $this->assertSame('', $row['product_input']);
        $this->assertStringNotContainsString('01712',
            json_encode($page->shipments));
        $this->assertStringNotContainsString('345678',
            json_encode($page->shipments));
    }

    public function test_v145_whitespace_status_not_dead_end(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Space V145');
        $shipment = $this->shipment($quality);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => '   ']);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $row = collect($page->shipments)->firstWhere('id', $shipment->id);
        $this->assertSame('', $row['status']);
        $page->toggleHold($shipment->id, '', $row['updated_at']);
        $this->assertSame('held', $shipment->fresh()->status);

        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Space V145');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Space note V145',
            'body' => 'Meet buyers', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['status' => '   ']);
        $this->actingAs($bd);
        $market = new BdMarket;
        $market->mount();
        $noteRow = collect($market->notesByType['market'])
            ->firstWhere('id', $note->id);
        $this->assertSame('', $noteRow['status_raw']);
        $this->post(route('bd.notes.status', $note->id), [
            'status' => 'done',
        ])->assertSessionHas('bd_status');
        $this->assertSame('done', $note->fresh()->status);
    }

    public function test_v145_whitespace_twins_buyer_type_and_target_month(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Twin V145');
        $shipment = $this->shipment($bd);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['product_name' => '   ', 'destination' => '   ']);
        $quote = $this->quote(['buyer_type' => '   ']);
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = BdTarget::create([
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => ' '.$month]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->shipments)->firstWhere('product', 'Papaya');
        $this->assertNotNull($row);
        $this->assertSame('Malaysia', $row['destination']);
        $quoteRow = collect($page->latest)->firstWhere('id', $quote->id);
        $this->assertTrue($quoteRow['buyer_type_known']);
        $targetRow = collect($page->targets)->firstWhere('id', $target->id);
        $this->assertNotNull($targetRow);
        $this->assertSame($month, $targetRow['month']);

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V145');
        $this->actingAs($quality);
        $qualityPage = new QualityExportOps;
        $qualityPage->mount();
        $qualityRow = collect($qualityPage->shipments)
            ->firstWhere('id', $shipment->id);
        $this->assertSame('Papaya', $qualityRow['product']);
        $this->assertSame('Papaya', $qualityRow['product_input']);
        $this->assertSame('Malaysia', $qualityRow['destination_input']);

        // BD whitespace buyer_type set korte parbe.
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'buyer_type' => 'importer',
        ])->assertSessionHas('bd_status');
        $this->assertSame('importer', $quote->fresh()->buyer_type);

        // Padded target month ek-i row update + heal.
        $this->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame($month, $target->fresh()->month);
        $this->assertSame(25, $target->fresh()->target_enquiries);
    }

    public function test_v145_export_legacy_payslip_and_null_daily_update(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Export V145');
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Export V145');
        // Ek run e ek user er ek-i payslip ar ek month e
        // ek-i run (unique constraint) — draft payslip
        // ager month er draft run e. Export e legacy
        // ' Approved ' asbe, ' Draft ' asbe na.
        $run = PayrollRun::create([
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'approved',
        ]);
        $draftRun = PayrollRun::create([
            'month' => now('Asia/Dhaka')->subMonth()->format('Y-m'),
            'status' => 'draft',
        ]);
        $approved = Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $bd->id,
            'basic' => 30000, 'net' => 111, 'status' => 'approved',
        ]);
        $draft = Payslip::create([
            'payroll_run_id' => $draftRun->id, 'user_id' => $bd->id,
            'basic' => 30000, 'net' => 222, 'status' => 'draft',
        ]);
        DB::table('payslips')->where('id', $approved->id)
            ->update(['status' => ' Approved ']);
        DB::table('payslips')->where('id', $draft->id)
            ->update(['status' => ' Draft ']);

        [, $rows] = app(ExportImportService::class)->dataset($bd, 'payslips');
        $nets = array_column($rows, 11);
        $this->assertContains('111.00', $nets);
        $this->assertNotContains('222.00', $nets);

        $today = now('Asia/Dhaka')->toDateString();
        $legacy = DailyUpdate::create([
            'user_id' => $bd->id, 'work_date' => $today,
            'status' => 'submitted', 'plan' => 'Legacy plan V145',
        ]);
        // status column NOT NULL — null legacy ar hote
        // pare na, padded legacy status diyei check.
        DB::table('daily_updates')->where('id', $legacy->id)
            ->update(['status' => ' Submitted ']);
        $other = $this->staff(StaffRole::Social, 'Worker Export V145');
        $draftUpdate = DailyUpdate::create([
            'user_id' => $other->id, 'work_date' => $today,
            'status' => 'submitted', 'plan' => 'Draft plan V145',
        ]);
        DB::table('daily_updates')->where('id', $draftUpdate->id)
            ->update(['status' => ' Draft ']);

        [, $rows] = app(ExportImportService::class)
            ->dataset($om, 'daily_updates');
        $plans = array_column($rows, 4);
        $this->assertContains('Legacy plan V145', $plans);
        $this->assertNotContains('Draft plan V145', $plans);
    }

    public function test_v145_import_duplicate_task_caught_in_dry_run(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Dup V145');
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Dup V145');
        $exports = app(ExportImportService::class);
        $row = [
            'title' => 'Pack boxes V145', 'brief' => 'Grade A',
            'assignee_email' => $bd->email,
        ];

        $dry = $exports->importDryRun($om, 'tasks', [$row, $row]);
        $this->assertSame(1, $dry['ok']);
        $this->assertStringContainsString('Row 3',
            implode(' ', $dry['errors']));

        $result = $exports->importConfirm($om, 'tasks', [$row, $row]);
        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['skipped']);

        // Due date alada hole duitai ok.
        $dry = $exports->importDryRun($om, 'tasks', [
            [...$row, 'title' => 'Other task V145',
                'due_at' => now('Asia/Dhaka')->addDay()->toDateString()],
            [...$row, 'title' => 'Other task V145',
                'due_at' => now('Asia/Dhaka')->addDays(2)->toDateString()],
        ]);
        $this->assertSame(2, $dry['ok']);
    }
}
