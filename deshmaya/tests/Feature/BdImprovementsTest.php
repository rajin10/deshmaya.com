<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\PageView;
use App\Models\Payslip;
use App\Models\PayrollRun;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BdImprovementsTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(StaffRole $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    private function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create([
            'name' => 'Buyer One', 'company' => 'Hidden Imports Ltd',
            'email' => 'buyer@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Green chilli', 'quantity' => 500, 'unit' => 'kg',
            'status' => 'new', ...$extra,
        ]);
    }

    public function test_bd_can_create_note_partner_target_and_task_sales_cannot(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'London food fair', 'country' => 'United Kingdom',
            'event_date' => now()->addDays(10)->toDateString(), 'status' => 'planned',
        ])->assertSessionHas('bd_status');
        $this->assertDatabaseHas('bd_notes', ['type' => 'fair', 'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Partner One', 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => 'lead', 'contact_note' => 'Met at fair',
        ])->assertSessionHas('bd_status');
        $partner = BdPartner::firstOrFail();
        $this->actingAs($bd)->post(route('bd.partners.status', $partner->id), ['status' => 'talking'])
            ->assertSessionHas('bd_status');
        $this->assertSame('talking', $partner->fresh()->status);

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => now()->format('Y-m'),
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->assertDatabaseHas('bd_targets', ['country' => 'United Kingdom', 'target_enquiries' => 10]);

        $this->actingAs($bd)->post(route('bd.tasks.store'), ['title' => 'Call fair organiser'])
            ->assertSessionHas('bd_status');
        $this->assertDatabaseHas('tasks', ['title' => 'Call fair organiser', 'assigned_to' => $bd->id]);

        // Sales cannot write in the BD workspace.
        $this->actingAs($sales)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Nope',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());
    }

    public function test_contact_details_are_rejected_in_bd_notes_and_partners(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Partner Two', 'contact_note' => 'mail me at buyer@example.com',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdPartner::count());

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'embassy', 'title' => 'Trade office', 'body' => 'Call +880 1712 345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
    }

    public function test_v90_contact_guard_all_fields_and_inactive_assignee(): void
    {
        // V90: title/name/country te phone/email rakha jeto; date
        // wala title vul kore reject hoto; inactive ke task jeto.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Call +880 1712 345678',
        ])->assertSessionHas('bd_error');
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'buyer@example.com',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
        $this->assertSame(0, BdPartner::count());

        // Date title e thakle phone na — save hobe.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'London expo 2026-12-29',
            'body' => 'Season 2026-2027 plan',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());

        $inactive = $this->userWithRole(StaffRole::SalesManager);
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'Follow up', 'assigned_to' => $inactive->id,
        ])->assertSessionHas('bd_error', 'Choose an active staff member.');
        $this->assertDatabaseMissing('tasks', ['title' => 'Follow up']);

        // Enquiry inactive Sales ke assign o na.
        $quote = $this->quote();
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $inactive->id,
        ])->assertSessionHas('bd_error');
        $this->assertNull($quote->fresh()->assigned_to);
    }

    public function test_delete_own_only_unless_om(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $other = $this->userWithRole(StaffRole::BusinessDevelopment);
        $om = $this->userWithRole(StaffRole::OperationManager);
        $note = BdNote::create(['type' => 'market', 'title' => 'Mine', 'created_by' => $bd->id]);

        $this->actingAs($other)->post(route('bd.notes.delete', $note->id))
            ->assertSessionHas('bd_error');
        $this->assertDatabaseHas('bd_notes', ['id' => $note->id]);

        $this->actingAs($om)->post(route('bd.notes.delete', $note->id))
            ->assertSessionHas('bd_status');
        $this->assertDatabaseMissing('bd_notes', ['id' => $note->id]);
    }

    public function test_assign_quote_to_sales_with_follow_up_and_buyer_type(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $quote = $this->quote();

        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
            'follow_up_at' => now()->addDays(2)->toDateString(),
            'buyer_type' => 'importer',
        ])->assertSessionHas('bd_status');
        $fresh = $quote->fresh();
        $this->assertSame($sales->id, $fresh->assigned_to);
        $this->assertSame('importer', $fresh->buyer_type);
        $this->assertNotNull($fresh->follow_up_at);

        // Assigning to a non-Sales person is refused.
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $bd->id,
        ])->assertSessionHas('bd_error');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
    }

    public function test_market_page_hides_company_and_shows_new_sections(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->quote(['buyer_type' => 'importer']);
        Product::factory()->create(['name' => 'Gap Product', 'season_months' => null]);

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertDontSee('Hidden Imports Ltd')
            ->assertDontSee('buyer@example.com')
            ->assertSee('Green chilli')
            ->assertSee('Demand trend')
            ->assertSee('New market suggestion')
            ->assertSee('United Kingdom')
            ->assertSee('google.com/maps', false)
            ->assertSee('Follow-up due')
            ->assertSee('Partners / leads')
            ->assertSee('Weekly BD report')
            ->assertSee('Monthly summary')
            ->assertSee('Print summary')
            ->assertSee('Website visits')
            ->assertSee('Social enquiry not connected')
            ->assertSee('Season not set')
            ->assertSee('Verify with OM')
            ->assertSee('Shipment routes')
            ->assertSee('My scorecard')
            ->assertSee('My payslip')
            ->assertSee('Create task');
    }

    public function test_market_filters_source_buyer_type_and_custom_range(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->quote(['buyer_type' => 'importer']);
        $old = $this->quote(['product_name' => 'Old potato', 'country' => 'Saudi Arabia']);
        $old->forceFill(['created_at' => now()->subDays(60)])->save();

        $this->actingAs($bd)->get('/business-development/market?buyer_type=importer')
            ->assertOk()->assertSee('Green chilli')->assertDontSee('Old potato');
        $this->get('/business-development/market?source=contact')
            ->assertOk()->assertDontSee('Green chilli');
        $from = now()->subDays(70)->toDateString();
        $to = now()->subDays(50)->toDateString();
        $this->get("/business-development/market?from={$from}&to={$to}")
            ->assertOk()->assertSee('Old potato')->assertDontSee('Green chilli');
    }

    public function test_page_view_counter_counts_public_pages_only(): void
    {
        $this->get('/')->assertOk();
        $this->get('/')->assertOk();
        $this->assertSame(2, (int) PageView::where('path', '/')->sum('views'));

        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->actingAs($bd)->get('/business-development/market')->assertOk();
        $this->assertSame(0, PageView::where('path', 'like', '%business-development%')->count());
    }

    public function test_own_payslip_only_on_market_page(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $other = $this->userWithRole(StaffRole::BusinessDevelopment);
        $run = PayrollRun::create(['month' => now()->format('Y-m'), 'status' => 'released']);
        Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $bd->id,
            'net' => 12345, 'status' => 'released',
        ]);
        Payslip::create([
            'payroll_run_id' => $run->id, 'user_id' => $other->id,
            'net' => 99999, 'status' => 'released',
        ]);

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertSee('12,345.00')->assertDontSee('99,999.00');
    }

    public function test_task_created_from_market_shows_in_scorecard_counts(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        Task::create([
            'title' => 'Open one', 'assigned_to' => $bd->id,
            'assigned_by' => $bd->id, 'status' => 'new', 'priority' => 'normal',
        ]);

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertSee('My open tasks');
    }

    public function test_market_csv_neutralizes_spreadsheet_formula_cells(): void
    {
        // V78: BD market CSV browser e bane. Quote escape chilo, kintu
        // public enquiry theke asha product/country =,+,-,@ diye shuru
        // hole Excel/Sheets e formula hisebe cholte parto. Server CSV te
        // csvSafe/CsvValue guard ache, ei client CSV te chilo na.
        $blade = file_get_contents(
            resource_path('views/filament/staff/pages/bd-market.blade.php')
        );

        $this->assertStringContainsString(
            "if(/^[\\x00-\\x20]*[=+\\-@]/.test(s))s=\"'\"+s;",
            $blade
        );
        $this->assertStringContainsString('dm-market-csv', $blade);
    }

    public function test_market_csv_has_utf8_bom_for_excel(): void
    {
        // V79: BOM chara Windows Excel Bangla product/country garbled
        // dekhay. Client CSV te BOM + charset thakbe.
        $blade = file_get_contents(
            resource_path('views/filament/staff/pages/bd-market.blade.php')
        );

        $this->assertStringContainsString(
            "new Blob(['\\uFEFF'+csv],{type:'text/csv;charset=utf-8'})",
            $blade
        );
    }

    public function test_market_rejects_array_params_and_impossible_dates(): void
    {
        // V85: array query param (?from[]=x) page crash korto, ar
        // 2020-02-31 createFromFormat e 2 March hoye silently filter
        // bodle dito. Dui tai ekhon default range e fire jay.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->quote();

        $this->actingAs($bd)
            ->get('/business-development/market?from[]=x&to[]=y&source[]=x&buyer_type[]=x&country[]=x&days[]=7')
            ->assertOk()->assertSee('Green chilli');
        $this->get('/business-development/market?from=2020-02-31&to=2020-02-31')
            ->assertOk()->assertSee('Green chilli');
    }

    public function test_v92_target_country_case_space_duplicate_updates_same_row(): void
    {
        // V92: "United Kingdom" ar " united  kingdom " alada target
        // row hoto. Ekhon ek-i row update, count 1.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $month = now()->format('Y-m');

        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => '  united   KINGDOM ', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');

        $this->assertDatabaseCount('bd_targets', 1);
        $this->assertDatabaseHas('bd_targets', [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 25,
        ]);
        // Onno country alada row.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_status');
        $this->assertDatabaseCount('bd_targets', 2);
    }

    public function test_v93_partner_and_note_duplicate_guard(): void
    {
        // V93: double submit e partner + note duibar save hoto.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Fresh Imports Ltd', 'country' => 'United Kingdom',
        ])->assertSessionHas('bd_status');
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => '  fresh   IMPORTS ltd ', 'country' => 'united kingdom',
        ])->assertSessionHas('bd_error', 'This partner is already saved.');
        $this->assertDatabaseCount('bd_partners', 1);
        // Onno country hole alada partner chole.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Fresh Imports Ltd', 'country' => 'Malaysia',
        ])->assertSessionHas('bd_status');
        $this->assertDatabaseCount('bd_partners', 2);

        $date = now('Asia/Dhaka')->addDays(7)->toDateString();
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'London food fair',
            'event_date' => $date,
        ])->assertSessionHas('bd_status');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => '  london   FOOD fair ',
            'event_date' => $date,
        ])->assertSessionHas('bd_error', 'This note is already saved.');
        $this->assertDatabaseCount('bd_notes', 1);
    }

    public function test_v94_deactivated_bd_target_owner_closed_quote_absent_field(): void
    {
        // V94: deactivated BD direct POST e write parto; onno jon
        // er target overwrite hoto; closed enquiry BD bodlate
        // parto; absent field e assigned_to/follow_up null hoto.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $other = $this->userWithRole(StaffRole::BusinessDevelopment);
        $om = $this->userWithRole(StaffRole::OperationManager);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $month = now()->format('Y-m');

        // Deactivated BD write badha, active BD chole.
        $inactive = $this->userWithRole(StaffRole::BusinessDevelopment);
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($inactive)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Ghost note',
        // V95: shared middleware agei 403 dey (BD guard o ache).
        ])->assertForbidden();
        $this->assertSame(0, BdNote::count());
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Real note',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());

        // Target: owner save kore, onno BD overwrite parbe na.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->actingAs($other)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 99,
        ])->assertSessionHas('bd_error',
            'Only the owner or OM can change this target.');
        $this->assertDatabaseHas('bd_targets', [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10,
        ]);

        // Owner nije bodlate pare, audit e before/after thake.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $audit = \App\Models\AuditLog::where('action', 'bd.target_saved')
            ->latest('id')->firstOrFail();
        $this->assertSame(10, $audit->before['target_enquiries']);
        $this->assertSame(25, $audit->after['target_enquiries']);

        // OM onno jon er target o bodlate pare (legit path).
        $this->actingAs($om)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 30,
        ])->assertSessionHas('bd_status');
        $this->assertDatabaseHas('bd_targets', [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 30,
        ]);

        // Closed enquiry: BD badha, OM chole.
        $followUp = now()->addDays(3)->toDateString();
        $closed = $this->quote([
            'status' => 'closed', 'assigned_to' => $sales->id,
            'follow_up_at' => $followUp, 'buyer_type' => 'importer',
        ]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $closed->id), [
            'follow_up_at' => now()->addDays(9)->toDateString(),
        ])->assertSessionHas('bd_error', 'Closed quote is locked; ask OM.');
        $this->assertSame($followUp,
            $closed->fresh()->follow_up_at->toDateString());

        $omDate = now()->addDays(5)->toDateString();
        $this->actingAs($om)->post(route('bd.quotes.assign', $closed->id), [
            'follow_up_at' => $omDate,
        ])->assertSessionHas('bd_status');
        $this->assertSame($omDate,
            $closed->fresh()->follow_up_at->toDateString());
        // Absent assigned_to null hoy nai.
        $this->assertSame($sales->id, $closed->fresh()->assigned_to);

        // Open enquiry: sudhu buyer_type pathale baki thake.
        $open = $this->quote([
            'assigned_to' => $sales->id, 'follow_up_at' => $followUp,
            'buyer_type' => 'importer',
        ]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $open->id), [
            'buyer_type' => 'wholesaler',
        ])->assertSessionHas('bd_status');
        $fresh = $open->fresh();
        $this->assertSame('wholesaler', $fresh->buyer_type);
        $this->assertSame($sales->id, $fresh->assigned_to);
        $this->assertSame($followUp, $fresh->follow_up_at->toDateString());

        // V102 owner lock: BD owned enquiry clear korte parbe
        // na, OM parbe. Empty string pathale clear hoy,
        // absent buyer_type thake.
        $this->actingAs($bd)->post(route('bd.quotes.assign', $open->id), [
            'assigned_to' => '', 'follow_up_at' => '',
        ])->assertSessionHas('bd_error', 'Already assigned. Ask OM to change owner.');
        $this->assertSame($sales->id, $open->fresh()->assigned_to);
        $this->actingAs($om)->post(route('bd.quotes.assign', $open->id), [
            'assigned_to' => '', 'follow_up_at' => '',
        ])->assertSessionHas('bd_status');
        $fresh = $open->fresh();
        $this->assertNull($fresh->assigned_to);
        $this->assertNull($fresh->follow_up_at);
        $this->assertSame('wholesaler', $fresh->buyer_type);
    }

    public function test_v96_dotted_phone_contact_guard(): void
    {
        // V96: dot/parenthesis diye phone likhle contact guard
        // bypass hoto. Price/date note ager motoi pass.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Buyer call note',
            'body' => 'Call 01712.345.678 for price',
        ])->assertSessionHas('bd_error',
            'No phone or email here. Sales keeps buyer contact details.');
        $this->assertSame(0, BdNote::count());

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'London Foods', 'country' => 'United Kingdom',
            'contact_note' => 'Ring (017) 1234-5678',
        ])->assertSessionHas('bd_error',
            'No phone or email here. Sales keeps buyer contact details.');
        $this->assertSame(0, BdPartner::count());

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Fair 2026-12-29 price note',
            'body' => 'Price 1,250.50 USD, 500.000 kg chilli',
            'event_date' => '2026-12-29',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v97_contact_guard_note_country_task_mask_guards(): void
    {
        // V97 BD: Bangla digit/slash/underscore/spaced email,
        // note country duplicate, task duplicate, contact mask,
        // due today overdue na, role-less people select e na.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        foreach (['০১৭১২৩৪৫৬৭৮', '01712/345/678', '01712_345_678',
            'buyer @ example.com'] as $body) {
            $this->actingAs($bd)->post(route('bd.notes.store'), [
                'type' => 'market', 'title' => 'Buyer note', 'body' => $body,
            ])->assertSessionHas('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        $this->assertSame(0, BdNote::count());
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Fair 29/12/2026 London',
            'event_date' => '2026-12-29',
        ])->assertSessionHas('bd_status');

        $sample = [
            'type' => 'sample', 'title' => 'Sample sent',
            'event_date' => '2026-12-29', 'status' => 'sent',
        ];
        $this->actingAs($bd)->post(route('bd.notes.store'),
            $sample + ['country' => 'United Kingdom'])
            ->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'),
            $sample + ['country' => 'Malaysia'])
            ->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'),
            $sample + ['country' => ' united   kingdom '])
            ->assertSessionHas('bd_error', 'This note is already saved.');
        $this->assertSame(2, BdNote::where('type', 'sample')->count());

        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'Call fair organiser',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.tasks.store'), [
            'title' => '  call   FAIR organiser ',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, Task::count());

        $this->quote([
            'country' => 'buyer@example.com',
            'product_name' => 'Call 01712345678',
            'follow_up_at' => now('Asia/Dhaka')->toDateString(),
        ]);
        $roleless = User::factory()->create(['name' => 'Roleless Person']);
        $roleless->forceFill(['role' => null, 'is_active' => true])->save();
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertDontSee('buyer@example.com')
            ->assertDontSee('01712345678')
            ->assertSee('Hidden')
            ->assertDontSee('· overdue')
            ->assertDontSee('Roleless Person');
    }


    public function test_v98_new_market_mask_comma_arabic_phone_vs_before(): void
    {
        // V98 BD: new market suggestion mask, comma/Eastern
        // Arabic phone badha, custom range vs-before soman window.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        foreach (['01712,345,678', '۰۱۷۱۲۳۴۵۶۷۸'] as $body) {
            $this->actingAs($bd)->post(route('bd.notes.store'), [
                'type' => 'market', 'title' => 'Buyer note', 'body' => $body,
            ])->assertSessionHas('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        $this->assertSame(0, BdNote::count());
        // Comma price phone na, pass korbe.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Price note',
            'body' => 'Price 1,250,000 taka this week',
        ])->assertSessionHas('bd_status');

        $this->quote(['country' => '01712,345,678']);
        $this->quote(['country' => '٠١٧١٢٣٤٥٦٧٨']);
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertDontSee('01712,345,678')
            ->assertDontSee('٠١٧١٢٣٤٥٦٧٨')
            ->assertSee('Hidden');

        // Custom 1-7 Dec (7 din) vs ager 24-30 Nov (7 din):
        // duita tei 1 quote, delta 0 (age prev 6 din e +1 dekhato).
        $prev = $this->quote(['country' => 'Malaysia']);
        $prev->forceFill(['created_at' => '2026-11-24 12:00:00'])->save();
        $current = $this->quote(['country' => 'Malaysia']);
        $current->forceFill(['created_at' => '2026-12-03 12:00:00'])->save();
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market?from=2026-12-01&to=2026-12-07'));
        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $vsBefore = collect($page->cards)
            ->firstWhere('label', 'vs before');
        $this->assertSame(0, (int) $vsBefore['value']);
    }

    public function test_v99_contact_bypass_note_status_stale_assign_lists_dhaka_month(): void
    {
        // V99 BD: fullwidth/dot/colon phone badha, note status
        // egobe, stale assign Sales er kaj muchbe na, list e
        // active/fair/current target hariye jabe na, Dhaka month.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $bdTwo = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);

        foreach (['017.12345678', '01712:345678',
            '０１７１２３４５６７８', 'buyer＠example.com'] as $body) {
            $this->actingAs($bd)->post(route('bd.notes.store'), [
                'type' => 'market', 'title' => 'Buyer note', 'body' => $body,
            ])->assertSessionHas('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        $this->assertSame(0, BdNote::count());
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'sample', 'title' => 'Sample to London',
            'body' => 'Meeting 10:30, price 1,250,000 taka',
            'status' => 'planned',
        ])->assertSessionHas('bd_status');
        $note = BdNote::firstOrFail();
        $this->actingAs($bdTwo)->post(route('bd.notes.status', $note->id), [
            'status' => 'sent',
        ])->assertSessionHas('bd_error');
        $this->assertSame('planned', $note->fresh()->status);
        $this->actingAs($bd)->post(route('bd.notes.status', $note->id), [
            'status' => 'sent',
        ])->assertSessionHas('bd_status');
        $this->assertSame('sent', $note->fresh()->status);
        $this->assertSame(1, BdNote::count());

        $quote = $this->quote([
            'assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->addDays(2)->toDateString(),
        ]);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => '', 'follow_up_at' => '',
            'buyer_type' => 'importer',
            'expected_updated_at' => '2026-01-01 00:00:00',
        ])->assertSessionHas('bd_error');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
        $this->assertNotNull($quote->fresh()->follow_up_at);
        $this->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
            'follow_up_at' => $quote->fresh()->follow_up_at->toDateString(),
            'buyer_type' => 'importer',
            'expected_updated_at' => $quote->fresh()->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame('importer', $quote->fresh()->buyer_type);

        $fair = BdNote::create([
            'type' => 'fair', 'title' => 'Old fair plan',
            'status' => 'planned', 'created_by' => $bd->id,
        ]);
        $fair->forceFill(['created_at' => now()->subDays(60)])->save();
        for ($i = 1; $i <= 200; $i++) {
            BdNote::create([
                'type' => 'market', 'title' => 'Market note '.$i,
                'status' => 'open', 'created_by' => $bd->id,
            ]);
        }
        $active = BdPartner::create([
            'name' => 'Active Partner', 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => 'active',
            'created_by' => $bd->id,
        ]);
        $active->forceFill(['created_at' => now()->subDays(60)])->save();
        for ($i = 1; $i <= 50; $i++) {
            BdPartner::create([
                'name' => 'Closed Partner '.$i, 'country' => 'Malaysia',
                'type' => 'importer', 'status' => 'closed',
                'created_by' => $bd->id,
            ]);
        }
        $thisMonth = now('Asia/Dhaka')->format('Y-m');
        $lastMonth = now('Asia/Dhaka')->subMonth()->format('Y-m');
        for ($i = 1; $i <= 30; $i++) {
            \App\Models\BdTarget::create([
                'country' => 'Country '.$i, 'month' => $lastMonth,
                'target_enquiries' => 5, 'created_by' => $bd->id,
            ]);
        }
        \App\Models\BdTarget::create([
            'country' => 'United Kingdom', 'month' => $thisMonth,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);

        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market'));
        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertContains('Old fair plan',
            array_column($page->notesByType['fair'], 'title'));
        $this->assertContains('Active Partner',
            array_column($page->partners, 'name'));
        $this->assertContains('United Kingdom',
            array_column($page->targets, 'country'));

        // Dhaka 1 Jan 02:00 = UTC 31 Dec 20:00: monthly January.
        $this->travelTo(\Illuminate\Support\Carbon::parse(
            '2026-12-31 20:00:00', 'UTC'));
        $janQuote = $this->quote(['country' => 'Malaysia']);
        $janQuote->forceFill(['created_at' => '2026-12-31 19:30:00'])->save();
        $pageTwo = new \App\Filament\Staff\Pages\BdMarket;
        $pageTwo->mount();
        $this->assertSame('January 2027', $pageTwo->monthly['month']);
        $this->assertGreaterThanOrEqual(1, $pageTwo->monthly['quotes']);
        $this->travelBack();
    }


    public function test_v100_contact_guard_partner_owner_cards_target(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $bdTwo = $this->userWithRole(StaffRole::BusinessDevelopment);

        // New bypass formats rejected; normal text passes.
        foreach ([
            'Ring 01712•345•678',
            'Ring 01712–345–678',
            'Ring 01712*345*678',
            'Mail john at gmail dot com',
            'Mail john[at]gmail.com',
            "Ring ०१७१२३४५६७८",
        ] as $i => $title) {
            $this->actingAs($bd)->post(route('bd.notes.store'), [
                'type' => 'market', 'title' => $title.' '.$i,
            ])->assertSessionHas('bd_error',
                'No phone or email here. Sales keeps buyer contact details.');
        }
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Meet at Dhaka fair 2026-12-29',
            'body' => 'Price 1,250,000 taka, stall 12, time 10:30',
        ])->assertSessionHas('bd_status');

        // Old row with contact in note body is masked on display.
        BdNote::create([
            'type' => 'market', 'title' => 'Old note',
            'body' => 'Call 01712•345•678 soon',
            'created_by' => $bd->id, 'status' => 'open',
        ]);
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertDontSee('01712')
            ->assertSee('Call Hidden soon');

        // Partner status: owner only.
        $partner = BdPartner::create([
            'name' => 'Partner V100', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'active',
            'created_by' => $bd->id,
        ]);
        $this->actingAs($bdTwo)->post(
            route('bd.partners.status', $partner->id), ['status' => 'closed'])
            ->assertSessionHas('bd_error');
        $this->assertSame('active', $partner->fresh()->status);
        $this->actingAs($bd)->post(
            route('bd.partners.status', $partner->id), ['status' => 'talking'])
            ->assertSessionHas('bd_status');

        // Cards follow country filter; target actual case/space
        // insensitive and counts contact messages too.
        $this->quote(['country' => 'United Kingdom']);
        $this->quote(['country' => 'Malaysia']);
        \App\Models\ContactMessage::create([
            'name' => 'Msg Buyer', 'email' => 'msg@example.com',
            'country' => 'united kingdom ', 'status' => 'new',
            'message' => 'Need mango',
        ]);
        \App\Models\BdTarget::create([
            'country' => 'United Kingdom',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market?country=Malaysia'));
        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $quotesCard = collect($page->cards)
            ->first(fn ($c) => str_starts_with($c['label'], 'Quotes'));
        $this->assertSame(1, $quotesCard['value']);
        $target = collect($page->targets)
            ->firstWhere('country', 'United Kingdom');
        $this->assertSame(2, $target['actual']);
    }


    public function test_v101_contact_guard_task_thread_target_filter(): void
    {
        // Contact bypass forms now caught; normal text passes.
        foreach (['john at gmail.com', 'john @ gmail dot com',
            '01712#345678', '01712~345678', '01712;345678'] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        foreach (['1,250,000', 'meet at 10 dot 30', 'meet at 10.30',
            'price at Dhaka'] as $ok) {
            $this->assertFalse(\App\Support\ContactGuard::contains($ok), $ok);
        }

        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $worker = $this->userWithRole(StaffRole::Creative);
        $today = now('Asia/Dhaka')->toDateString();

        // BD task gets thread + brief, due at end of day (not Late).
        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'V101 market task', 'assigned_to' => $worker->id,
            'due_at' => $today,
        ])->assertSessionHas('bd_status');
        $task = Task::where('title', 'V101 market task')->firstOrFail();
        // Stored UTC; Dhaka end-of-day hote hobe.
        $this->assertSame($today.' 23:59:59',
            $task->due_at->copy()->setTimezone('Asia/Dhaka')
                ->format('Y-m-d H:i:s'));
        $this->assertTrue($task->assets()->where('type', 'brief')->exists());
        $this->assertDatabaseHas('conversations',
            ['type' => 'task', 'task_id' => $task->id]);

        // Duplicate while submitted refused too.
        $task->forceFill(['status' => 'submitted'])->save();
        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'V101 market task', 'assigned_to' => $worker->id,
            'due_at' => $today,
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, Task::where('title', 'V101 market task')->count());

        // Too-old target month refused (would be invisible).
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Malaysia',
            'month' => now('Asia/Dhaka')->subMonths(3)->format('Y-m'),
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_error');
        $this->assertDatabaseMissing('bd_targets', ['country' => 'Malaysia']);

        // Filter state preserved in blade links/form.
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString('fullUrlWithQuery', $blade);
        $this->assertStringContainsString(
            '<input type="hidden" name="days"', $blade);
    }

    public function test_v102_contact_guard_unicode_separators_price_list(): void
    {
        // Fullwidth letters, circled/mathematical digits, Cf
        // split, middle-dot/backslash/apostrophe phone badha.
        foreach ([
            'ｊｏｈｎ＠ｇｍａｉｌ．ｃｏｍ',
            '⓪①⑦①②③④⑤⑥⑦⑧',
            '𝟎𝟏𝟕𝟏𝟐𝟑𝟒𝟓𝟔𝟕𝟖',
            "01712\u{2060}345678",
            "john\u{2060}@gmail.com",
            '01712·345·678',
            '01712\\345\\678',
            "01712'345'678",
            '01712 345 678',
            '+880 1712 345678',
            '017 123 456 78',
            '+880 171 234 567',
            'Ring (017) 1234-5678',
        ] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        // Price list phone na; ager pass case gulo o thake.
        foreach ([
            'Mango 120, 130, 140, 150',
            'Price 120, 130, 140 taka',
            '1,250,000',
            'meet at 10 dot 30',
            'price at Dhaka',
            'Season 2026-2027 plan',
        ] as $ok) {
            $this->assertFalse(\App\Support\ContactGuard::contains($ok), $ok);
        }
        $this->assertSame('Mango 120, 130, 140, 150',
            \App\Support\ContactGuard::maskText('Mango 120, 130, 140, 150'));
        $this->assertSame('Call Hidden soon',
            \App\Support\ContactGuard::maskText('Call 01712·345·678 soon'));
    }

    public function test_v102_assign_owner_lock_and_past_dates(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $om = $this->userWithRole(StaffRole::OperationManager);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $salesTwo = $this->userWithRole(StaffRole::SalesManager);
        $today = now('Asia/Dhaka')->toDateString();
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();

        // Unassigned BD assign korte pare.
        $quote = $this->quote();
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'expected_updated_at' => $quote->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);

        // Owned: BD reassign/unassign parbe na, owner thake.
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('bd_error', 'Already assigned. Ask OM to change owner.');
        $this->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => '',
        ])->assertSessionHas('bd_error', 'Already assigned. Ask OM to change owner.');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);

        // Same owner pathano ar assigned_to na pathiye
        // follow-up clear — duitai chole, owner bodlay na.
        $this->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id, 'follow_up_at' => $today,
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.quotes.assign', $quote->id), [
            'follow_up_at' => '',
        ])->assertSessionHas('bd_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
        $this->assertNull($quote->fresh()->follow_up_at);

        // OM owner bodlate pare.
        $this->actingAs($om)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $salesTwo->id,
        ])->assertSessionHas('bd_status');
        $this->assertSame($salesTwo->id, $quote->fresh()->assigned_to);

        // Past follow-up badha, ajker ta chole.
        $fresh = $this->quote(['product_name' => 'Potato']);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $fresh->id), [
            'follow_up_at' => $yesterday,
        ])->assertSessionHas('bd_error', 'Follow-up date must be today or later.');
        $this->assertNull($fresh->fresh()->follow_up_at);
        $this->post(route('bd.quotes.assign', $fresh->id), [
            'follow_up_at' => $today,
        ])->assertSessionHas('bd_status');

        // Past task due badha, ajker ta chole.
        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'V102 past task', 'due_at' => $yesterday,
        ])->assertSessionHas('bd_error', 'Task due date must be today or later.');
        $this->assertDatabaseMissing('tasks', ['title' => 'V102 past task']);
        $this->post(route('bd.tasks.store'), [
            'title' => 'V102 today task', 'due_at' => $today,
        ])->assertSessionHas('bd_status');
    }

    public function test_v102_closed_partner_readd_and_target_month_cap(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        BdPartner::create([
            'name' => 'Old Lead', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'closed',
            'created_by' => $bd->id,
        ]);

        // Closed lead abar add hoy; active duplicate badha.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Old Lead', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'lead',
        ])->assertSessionHas('bd_status');
        $this->assertSame(2, BdPartner::count());
        $this->post(route('bd.partners.store'), [
            'name' => ' old  lead ', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'lead',
        ])->assertSessionHas('bd_error', 'This partner is already saved.');
        $this->assertSame(2, BdPartner::count());

        // 13 month pore badha, 12 month pore chole.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Malaysia',
            'month' => now('Asia/Dhaka')->startOfMonth()
                ->addMonths(13)->format('Y-m'),
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_error',
            'Target month is too far. Choose within 12 months.');
        $this->assertDatabaseMissing('bd_targets', ['country' => 'Malaysia']);
        $this->post(route('bd.targets.store'), [
            'country' => 'Malaysia',
            'month' => now('Asia/Dhaka')->startOfMonth()
                ->addMonths(12)->format('Y-m'),
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_status');
        $this->assertDatabaseHas('bd_targets', ['country' => 'Malaysia']);
    }

    public function test_v102_market_masking_messages_follow_up_and_dhaka_views(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $quote = $this->quote([
            'buyer_type' => 'buyer@example.com',
            'assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        \App\Models\Shipment::create([
            'product_name' => 'Call 01712345678',
            'origin' => 'buyer@example.com',
            'destination' => '01712 345 678',
            'status' => 'shipped', 'created_by' => $bd->id,
        ]);
        \App\Models\BdTarget::create([
            'country' => 'buyer@example.com',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5, 'created_by' => $bd->id,
        ]);
        \App\Models\ContactMessage::create([
            'name' => 'Msg Buyer', 'email' => 'msg@example.com',
            'country' => 'United Kingdom', 'status' => 'new',
            'message' => 'Need mango',
        ]);
        $old = \App\Models\ContactMessage::create([
            'name' => 'Old Buyer', 'email' => 'old@example.com',
            'country' => 'United Kingdom', 'status' => 'new',
            'message' => 'Old need',
        ]);
        $old->forceFill(['created_at' => now()->subDays(40)])->save();

        // Filter jai hok, website messages fixed 30d count.
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market?source=quote&country=Malaysia&buyer_type=importer'));
        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertSame(1, $page->socialCount);
        // V103: buyer type options sudhu valid TYPES; contact
        // value/Hidden dead option hishebe ashe na.
        $this->assertNotContains('Hidden', $page->buyerTypes);
        $this->assertNotContains('buyer@example.com', $page->buyerTypes);
        $this->assertSame('Hidden', $page->shipments[0]['product']);
        $this->assertSame('Hidden', $page->shipments[0]['origin']);
        $this->assertSame('Hidden', $page->shipments[0]['destination']);
        $this->assertSame('Hidden', $page->targets[0]['country']);
        $this->assertSame($quote->id, $page->followUps[0]['id']);
        $this->assertNotNull($page->followUps[0]['updated_at']);
        $this->assertSame($sales->id, $page->followUps[0]['assigned_to']);

        $this->actingAs($bd)->get(
            '/business-development/market?country=United%20Kingdom&days=30&source=quote')
            ->assertOk()
            ->assertDontSee('01712345678')
            ->assertDontSee('buyer@example.com')
            ->assertSee('Clear follow-up')
            ->assertSee('website messages 30d')
            ->assertSee('Download CSV (latest 15)')
            ->assertSee('Show all countries');
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            "fullUrlWithQuery(['country' => null])", $blade);
        $this->assertStringContainsString('latest15-', $blade);

        // Dhaka 31 Dec 02:00 = UTC 30 Dec 20:00: viewed_on 31.
        $this->travelTo(\Illuminate\Support\Carbon::parse(
            '2026-12-30 20:00:00', 'UTC'));
        $this->get('/')->assertOk();
        $this->assertDatabaseHas('page_views', [
            'path' => '/', 'viewed_on' => '2026-12-31',
        ]);
        $this->travelBack();
    }
}
