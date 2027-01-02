<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Services\ActionCentreService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V219: bracket/fullwidth closed count+oracle, blank-company
 *  contact-name oracle, BD future-row direct POST, QC select
 *  newest-held pin, demoted-actor employee edit, missing
 *  daily-update list cap er baire manush. */
class V219DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v219_bracket_closed_quote_counts_closed(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer V219');
        $quote = QuoteRequest::create([
            'name' => 'Bracket Buyer V219', 'company' => 'Acme V219',
            'email' => 'bracket219@example.com', 'country' => 'Canada',
            'status' => 'closed', 'assigned_to' => null,
        ]);
        // V218 PHP lock e '(closed)' closed, kintu SQL count e
        // new gonchilo — count/filter PHP er sathe milto na.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => '(closed)']);

        $this->actingAs($viewer);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame(1, $page->counts['closed'] ?? 0);
        $this->assertSame(0, $page->counts['new'] ?? 0);
    }

    public function test_v219_fullwidth_closed_quote_no_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer FW V219');
        $quote = QuoteRequest::create([
            'name' => 'Secret Buyer V219', 'company' => 'Acme FW V219',
            'email' => 'secret219@example.com', 'country' => 'Canada',
            'status' => 'closed', 'assigned_to' => null,
        ]);
        // Fullwidth 'ｃｌｏｓｅｄ' PHP statusKey te closed,
        // SQL e open — unowned closed quote search oracle
        // khulto, count eo new hoto.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => 'ｃｌｏｓｅｄ']);

        $this->actingAs($viewer);
        request()->query->replace(['q' => 'Secret Buyer']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(0, $page->quotes);
        $this->assertSame(1, $page->counts['closed'] ?? 0);
    }

    public function test_v219_blank_company_contact_name_no_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer BC V219');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner BC V219');
        // Legacy naam ei email — heading Hidden, kintu blank
        // company name search e 'Zebra' diye row beriye
        // hidden naam guess kora jeto.
        QuoteRequest::create([
            'name' => 'Zebra zebra219@example.com', 'company' => null,
            'email' => 'zebra219@example.com', 'country' => 'Canada',
            'status' => 'quoted', 'assigned_to' => $owner->id,
        ]);
        QuoteRequest::create([
            'name' => 'Plain Buyer V219', 'company' => null,
            'email' => 'plain219@example.com', 'country' => 'Canada',
            'status' => 'quoted', 'assigned_to' => $owner->id,
        ]);

        $this->actingAs($viewer);
        request()->query->replace(['q' => 'Zebra']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(0, $page->quotes);

        // Plain naam (heading e dekha jay) search ekhono cholbe.
        request()->query->replace(['q' => 'Plain Buyer']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertCount(1, $page->quotes);
    }

    public function test_v219_bd_future_rows_direct_post_locked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Future V219');
        $partner = BdPartner::create([
            'name' => 'Future Partner V219', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'lead',
            'created_by' => $bd->id,
        ]);
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Future Note V219',
            'body' => 'Body V219', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $target = BdTarget::create([
            'country' => 'Malaysia',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        // Future created_at row UI te nai, kintu direct POST e
        // delete hoye jeto — assignQuote e guard chilo, ekhane na.
        foreach (['bd_partners' => $partner->id,
            'bd_notes' => $note->id, 'bd_targets' => $target->id] as $table => $id) {
            DB::table($table)->where('id', $id)
                ->update(['created_at' => now()->addDay()]);
        }

        $this->actingAs($bd)->post(route('bd.partners.delete', $partner->id))
            ->assertSessionHas('bd_error');
        $this->post(route('bd.notes.delete', $note->id))
            ->assertSessionHas('bd_error');
        $this->post(route('bd.targets.delete', $target->id))
            ->assertSessionHas('bd_error');
        $this->assertNotNull($partner->fresh());
        $this->assertNotNull($note->fresh());
        $this->assertNotNull($target->fresh());
    }

    public function test_v219_qc_select_pins_newest_held(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality QC V219');
        $rows = [];
        for ($i = 1; $i <= 500; $i++) {
            $rows[] = [
                'product' => 'Mango', 'product_name' => 'Mango',
                'destination' => 'Malaysia', 'country' => 'Malaysia',
                'origin' => 'Dhaka', 'status' => 'in_transit',
                'eta' => now()->addDays(5)->toDateString(),
                'created_by' => $quality->id,
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        // Notun held shipment ETA chara — QC select cap-500 er
        // baire pore QC link/hold kora jeto na.
        $rows[] = [
            'product' => 'Papaya', 'product_name' => 'Papaya',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'held',
            'eta' => null, 'created_by' => $quality->id,
            'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('shipments')->insert($rows);
        $lastId = (int) DB::table('shipments')->max('id');

        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertCount(500, $page->qcShipmentOptions);
        $this->assertContains($lastId,
            array_column($page->qcShipmentOptions, 'id'));
    }

    public function test_v219_demoted_actor_cannot_edit_employee(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Demote V219');
        $worker = $this->staff(StaffRole::Creative, 'Worker Demote V219');
        $worker->forceFill(['designation' => 'Editor'])->save();

        $this->actingAs($om);
        // Request cholakalin onno OM demote kore dilo — auth
        // snapshot purono OM, locked row te recheck chilo na
        // bole in-flight edit save hoye jeto.
        DB::table('users')->where('id', $om->id)
            ->update(['role' => StaffRole::SalesManager->value]);

        $this->post(route('employees.update', $worker->id), [
            'designation' => 'Hacked V219',
        ])->assertSessionHas('control_error');
        $this->assertSame('Editor', $worker->fresh()->designation);
    }

    public function test_v219_missing_update_beyond_name_cap_listed(): void
    {
        // Monday 22:00 Dhaka — daily update cut-off par.
        Carbon::setTestNow(Carbon::parse('2026-12-28 22:00:00', 'Asia/Dhaka'));
        try {
            $om = $this->staff(StaffRole::OperationManager, 'OM Missing V219');
            $submitted = [$om->id];
            for ($i = 1; $i <= 100; $i++) {
                $submitted[] = $this->staff(
                    StaffRole::SalesManager,
                    sprintf('A%03d V219', $i))->id;
            }
            $zzz = $this->staff(StaffRole::SalesManager, 'Zzz Missing V219');
            DB::table('daily_updates')->insert(array_map(fn ($id) => [
                'user_id' => $id, 'work_date' => '2026-12-28',
                'plan' => 'Plan', 'done' => 'Done', 'blockers' => '',
                'tomorrow' => 'Next', 'status' => 'submitted',
                'submitted_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ], $submitted));

            // Count exact 1 (Zzz), kintu list staffUsers cap-100
            // (naam order) er karone Zzz card asto na — badge
            // ache, kaj korar card nai, mark-read o hoto na.
            $result = app(ActionCentreService::class)->forUser($om, 1000);
            $missing = collect($result['items'])
                ->where('type', 'missing_daily_update');
            $this->assertSame(1, $result['counts']['missing_daily_update'] ?? 0);
            $this->assertTrue($missing->contains(
                fn (array $i) => ($i['person'] ?? null) === 'Zzz Missing V219'));
            $this->assertNotNull($zzz->fresh());
        } finally {
            Carbon::setTestNow();
        }
    }
}
