<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V188 BD/Quality: twin pool, show-more ceiling, blank labels, params, status, payslip. */
class V188BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v188_export_write_blocked_by_hidden_twin(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Twin V188');
        Shipment::create([
            'product' => '01712', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'in_transit',
            'created_by' => $quality->id,
        ]);

        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => '345678', 'destination' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
        ])->assertSessionHas('quality_error');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v188_show_more_beyond_500_partners(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Cap V188');
        $rows = [];
        for ($i = 1; $i <= 501; $i++) {
            $rows[] = [
                'name' => 'Partner V188 '.$i, 'country' => 'Malaysia',
                'type' => 'importer', 'status' => 'talking',
                'contact_note' => 'Buyer', 'created_by' => $bd->id,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('bd_partners')->insert($rows);

        $this->actingAs($bd);
        request()->query->replace(['partners' => 'all']);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(501, $page->partnersTotal);
        $this->assertCount(501, $page->partners);
    }

    public function test_v188_whitespace_labels_placeholder(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Blank V188');
        DB::table('quote_requests')->insert([
            'name' => 'Buyer V188', 'company' => 'Imports V188',
            'email' => 'blank188@example.com', 'country' => '   ',
            'product_name' => '   ', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'follow_up_at' => now('Asia/Dhaka')->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $partner = BdPartner::create([
            'name' => 'Partner V188', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Buyer', 'created_by' => $bd->id,
        ]);
        DB::table('bd_partners')->where('id', $partner->id)
            ->update(['name' => '   ', 'country' => '   ']);
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Note V188',
            'country' => 'Malaysia', 'status' => 'open',
            'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['title' => '   ', 'country' => '   ']);
        $target = BdTarget::create([
            'country' => 'Malaysia',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['country' => '   ']);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame('Product?', $page->latest[0]['product']);
        $this->assertSame('—', $page->latest[0]['country']);
        $this->assertSame('Partner?', $page->partners[0]['name']);
        $this->assertSame('—', $page->partners[0]['country']);
        $notes = collect($page->notesByType)->flatten(1);
        $this->assertSame('Note?', $notes[0]['title']);
        $this->assertSame('—', $page->targets[0]['country']);
        if (! empty($page->followUps)) {
            $this->assertSame('Product?', $page->followUps[0]['product']);
            $this->assertSame('—', $page->followUps[0]['country']);
        }

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Blank V188');
        $qc = QualityCheck::create([
            'product' => 'Mango', 'decision' => 'pass',
            'checked_by' => $quality->id,
        ]);
        DB::table('quality_checks')->where('id', $qc->id)
            ->update(['product' => '   ']);
        $this->actingAs($quality);
        $qPage = new QualityExportOps;
        $qPage->mount();
        $this->assertSame('Product?', $qPage->qualityChecks[0]['product']);
    }

    public function test_v188_followups_param_casing(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Param V188');
        $this->actingAs($bd);
        request()->query->replace(['followups' => ' ALL ']);
        $page = new BdMarket;
        $page->mount();
        $this->assertTrue($page->showAllFollowUps);
    }

    public function test_v188_blank_status_friendly_error(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Status V188');
        $partner = BdPartner::create([
            'name' => 'Partner Status V188', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Buyer', 'created_by' => $bd->id,
        ]);
        DB::table('bd_partners')->where('id', $partner->id)
            ->update(['status' => '   ']);
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Note Status V188',
            'country' => 'Malaysia', 'status' => 'open',
            'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['status' => '   ']);

        $this->actingAs($bd)->post(route('bd.partners.status', $partner->id), [
            'status' => '', 'expected_status' => '',
        ])->assertSessionHas('bd_error')
            ->assertSessionDoesntHaveErrors('status');
        $this->post(route('bd.notes.status', $note->id), [
            'status' => '', 'expected_status' => '',
        ])->assertSessionHas('bd_error')
            ->assertSessionDoesntHaveErrors('status');
    }

    public function test_v188_payslip_cap_total_and_notice(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Pay V188');
        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $month) {
            $run = PayrollRun::create([
                'month' => $month, 'status' => 'released',
                'total_net' => 1000,
            ]);
            Payslip::create([
                'payroll_run_id' => $run->id, 'user_id' => $bd->id,
                'basic' => 1000, 'net' => 1000, 'status' => 'released',
            ]);
        }

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertCount(3, $page->payslips);
        $this->assertSame(4, $page->payslipsTotal);

        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            'of {{ $payslipsTotal }} payslips', $blade);
    }
}
