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
        // Monthly top product is filter-independent (V110), so
        // check the filtered latest/top-product rows, not the
        // whole page, for the quote product.
        $this->get('/business-development/market?source=contact')
            ->assertOk()->assertDontSee('Green chilli · Quote')
            ->assertDontSee('<span>Green chilli</span>', false);
        $from = now()->subDays(70)->toDateString();
        $to = now()->subDays(50)->toDateString();
        $this->get("/business-development/market?from={$from}&to={$to}")
            ->assertOk()->assertSee('Old potato')
            ->assertDontSee('Green chilli · Quote')
            ->assertDontSee('<span>Green chilli</span>', false);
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
        // Event date = Dhaka today: a hard-coded past date made
        // the notes themselves overdue (V122), masking the
        // due-today follow-up assertion below.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Fair 29/12/2026 London',
            'event_date' => now('Asia/Dhaka')->toDateString(),
        ])->assertSessionHas('bd_status');

        $sample = [
            'type' => 'sample', 'title' => 'Sample sent',
            'event_date' => now('Asia/Dhaka')->toDateString(),
            'status' => 'sent',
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
        // startOfMonth first: on 31 Dec, subMonth() overflows
        // back into December (31 Nov -> 1 Dec).
        $lastMonth = now('Asia/Dhaka')->startOfMonth()
            ->subMonth()->format('Y-m');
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
        // Follow-ups follow the country/buyer-type filter
        // (V115/V116), so this UK quote is out of that list;
        // check it on the unfiltered page.
        $this->assertSame([], $page->followUps);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market'));
        $pageFollowUp = new \App\Filament\Staff\Pages\BdMarket;
        $pageFollowUp->mount();
        $this->assertSame($quote->id, $pageFollowUp->followUps[0]['id']);
        $this->assertNotNull($pageFollowUp->followUps[0]['updated_at']);
        $this->assertSame($sales->id, $pageFollowUp->followUps[0]['assigned_to']);

        $this->actingAs($bd)->get(
            '/business-development/market?country=United%20Kingdom&days=30&source=quote')
            ->assertOk()
            ->assertDontSee('01712345678')
            ->assertDontSee('buyer@example.com')
            ->assertSee('Clear follow-up')
            ->assertSee('website messages 30d')
            // V125: label carries the real row count (1 here).
            ->assertSee('Download CSV (latest 1)')
            ->assertSee('Show all countries');
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            "fullUrlWithQuery(['country' => null])", $blade);
        $this->assertStringContainsString(
            "'desh-maya-market-latest'.count(\$csvRows ?? [])", $blade); // V182

        // Dhaka 31 Dec 02:00 = UTC 30 Dec 20:00: viewed_on 31.
        $this->travelTo(\Illuminate\Support\Carbon::parse(
            '2026-12-30 20:00:00', 'UTC'));
        $this->get('/')->assertOk();
        $this->assertDatabaseHas('page_views', [
            'path' => '/', 'viewed_on' => '2026-12-31',
        ]);
        $this->travelBack();
    }

    public function test_v106_target_february_and_contact_guard_forms(): void
    {
        // V106 BD: 30 tarikh e Feb target page crash/bhul actual
        // na; ContactGuard notun bypass + boro price pass.
        $this->travelTo(\Illuminate\Support\Carbon::parse(
            '2026-12-30 10:00:00', 'Asia/Dhaka'));
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        \App\Models\BdTarget::create([
            'country' => 'United Kingdom', 'month' => '2027-02',
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        $quote = $this->quote();
        $quote->forceFill(['created_at' => '2027-02-10 10:00:00'])->save();

        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $target = collect($page->targets)
            ->firstWhere('month', '2027-02');
        $this->assertNotNull($target);
        // V112: future-dated enquiry does not count as actual
        // before its month arrives.
        $this->assertSame(0, $target['actual']);

        foreach ([
            '01712+345+678', '01712=345678', '01:71:23:45:67:8',
            'john%40gmail.com', 'john_at_gmail_dot_com',
        ] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        foreach ([
            '1,250,000,000 BDT', 'USD 12,500,000.50',
            '2026.12.30 10.30', 'Mango 120, 130, 140, 150',
            'meet at 10.30', '10:30 meeting 2026-12-30',
        ] as $good) {
            $this->assertFalse(\App\Support\ContactGuard::contains($good), $good);
        }

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Call 01712+345+678',
            'country' => 'United Kingdom', 'status' => 'planned',
            'event_date' => now('Asia/Dhaka')->addDays(10)->toDateString(),
        ])->assertSessionHas('bd_error');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Market size 1,250,000,000 BDT',
            'country' => 'United Kingdom', 'status' => 'planned',
            'event_date' => now('Asia/Dhaka')->addDays(10)->toDateString(),
        ])->assertSessionHas('bd_status');
    }

    public function test_quality_shipment_edit_cannot_bypass_hold_or_delivered(): void
    {
        // Edit diye held shipment shipped/delivered, delivered
        // abar packing, shipped/in-transit abar held hoto.
        // Same status rekhe note edit cholbe.
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $make = fn (string $product, string $status) => \App\Models\Shipment::create([
            'product_name' => $product, 'destination' => 'United Kingdom',
            'status' => $status, 'created_by' => $quality->id,
        ]);
        $held = $make('Held Mango', 'held');
        $delivered = $make('Delivered Potato', 'delivered');
        $shipped = $make('Shipped Chilli', 'shipped');
        $transit = $make('Transit Brinjal', 'in_transit');

        foreach (['shipped', 'delivered', 'in_transit', 'packing'] as $to) {
            $this->actingAs($quality)
                ->post("/export/shipments/{$held->id}/update", [
                    'product' => 'Held Mango', 'status' => $to,
                ])->assertSessionHas('quality_error');
            $this->assertSame('held', $held->fresh()->status);
        }
        // Same status: note edit chole.
        $this->actingAs($quality)
            ->post("/export/shipments/{$held->id}/update", [
                'product' => 'Held Mango', 'status' => 'held',
                'note' => 'Waiting recheck',
            ])->assertSessionHas('quality_status');
        $this->assertSame('Waiting recheck', $held->fresh()->note);

        $this->actingAs($quality)
            ->post("/export/shipments/{$delivered->id}/update", [
                'product' => 'Delivered Potato', 'status' => 'packing',
            ])->assertSessionHas('quality_error',
                'Delivered shipment status cannot change.');
        $this->assertSame('delivered', $delivered->fresh()->status);
        // V126: delivered record is fully locked, note included.
        $this->post("/export/shipments/{$delivered->id}/update", [
            'product' => 'Delivered Potato', 'status' => 'delivered',
            'note' => 'Buyer received',
        ])->assertSessionHas('quality_error');
        $this->assertNull($delivered->fresh()->note);

        foreach ([$shipped, $transit] as $left) {
            $this->actingAs($quality)
                ->post("/export/shipments/{$left->id}/update", [
                    'product' => $left->product_name, 'status' => 'held',
                ])->assertSessionHas('quality_error');
            $this->assertNotSame('held', $left->fresh()->status);
        }
    }

    public function test_quality_tick_blocked_on_held_delivered_and_is_done_idempotent(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $packing = \App\Models\Shipment::create([
            'product_name' => 'Tick Mango', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id,
        ]);
        $tick = fn ($shipment, array $extra = []) => $this->actingAs($quality)
            ->post("/export/shipments/{$shipment->id}/check", [
                'kind' => 'step', 'item_key' => 'grading', ...$extra,
            ]);

        // Desired state duibar pathale ulta hobe na (double submit).
        $tick($packing, ['is_done' => 1])->assertSessionHas('quality_status');
        $doneAt = \App\Models\ShipmentCheck::firstOrFail()->done_at;
        $tick($packing, ['is_done' => 1])->assertSessionHas('quality_status');
        $check = \App\Models\ShipmentCheck::firstOrFail();
        $this->assertTrue($check->is_done);
        $this->assertSame($quality->id, $check->done_by);
        $this->assertSame(
            $doneAt->toDateTimeString(), $check->done_at->toDateTimeString());

        $tick($packing, ['is_done' => 0])->assertSessionHas('quality_status');
        $tick($packing, ['is_done' => 0])->assertSessionHas('quality_status');
        $this->assertFalse(\App\Models\ShipmentCheck::firstOrFail()->is_done);

        // is_done na pathale ager moto toggle.
        $tick($packing)->assertSessionHas('quality_status');
        $this->assertTrue(\App\Models\ShipmentCheck::firstOrFail()->is_done);

        // Held/delivered tick badha, record bane na.
        foreach (['held', 'delivered'] as $status) {
            $locked = \App\Models\Shipment::create([
                'product_name' => 'Locked '.$status,
                'destination' => 'Malaysia', 'status' => $status,
                'created_by' => $quality->id,
            ]);
            $tick($locked, ['is_done' => 1])
                ->assertSessionHas('quality_error');
            $this->assertDatabaseMissing('shipment_checks',
                ['shipment_id' => $locked->id]);
        }
    }

    public function test_contact_guard_brace_dot_and_bracket_phone(): void
    {
        foreach ([
            'john{at}gmail{dot}com',
            'john[at]gmail{dot}com',
            '01712[345]678',
            '01712{345}678',
        ] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        $this->assertSame('Call Hidden soon',
            \App\Support\ContactGuard::maskText('Call 01712[345]678 soon'));
        // Normal text / price list ager motoi pass.
        foreach ([
            'Mango 120, 130, 140, 150',
            '1,250,000,000 BDT',
            'meet at 10 dot 30',
            'price at Dhaka',
            'Pack size [500g, 1kg] price 120, 130',
        ] as $ok) {
            $this->assertFalse(\App\Support\ContactGuard::contains($ok), $ok);
        }
    }

    public function test_bd_assign_form_keeps_inactive_assignee_and_overdue_date(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $inactive = User::factory()->create(['name' => 'Inactive Sales Person']);
        $inactive->forceFill([
            'role' => StaffRole::SalesManager, 'is_active' => false,
        ])->save();
        $roleChanged = User::factory()->create(['name' => 'Role Changed Person']);
        $roleChanged->forceFill([
            'role' => StaffRole::BusinessDevelopment, 'is_active' => true,
        ])->save();
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $quote = $this->quote([
            'assigned_to' => $inactive->id, 'follow_up_at' => $yesterday,
        ]);
        $this->quote([
            'product_name' => 'Potato', 'assigned_to' => $roleChanged->id,
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);

        // Inactive/role-bodlano assignee selected option hishebe
        // dekhabe, overdue date er min hobe date tai.
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee('Inactive Sales Person')
            ->assertSee('value="'.$inactive->id.'" selected', false)
            ->assertSee('value="'.$roleChanged->id.'" selected', false)
            ->assertSee('min="'.$yesterday.'"', false);

        // Unchanged submit: owner/date muche jabe na, error o na.
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $inactive->id,
            'follow_up_at' => $yesterday,
            'expected_updated_at' => $quote->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $fresh = $quote->fresh();
        $this->assertSame($inactive->id, $fresh->assigned_to);
        $this->assertSame($yesterday, $fresh->follow_up_at->toDateString());
    }

    public function test_duplicate_guard_on_partner_reopen_and_shipment_update(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $closed = BdPartner::create([
            'name' => 'Dup Partner', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'closed',
            'created_by' => $bd->id,
        ]);
        $active = BdPartner::create([
            'name' => ' dup   PARTNER ', 'country' => 'malaysia',
            'type' => 'importer', 'status' => 'active',
            'created_by' => $bd->id,
        ]);

        // Closed reopen kore active duplicate banano jabe na.
        $this->actingAs($bd)->post(route('bd.partners.status', $closed->id), [
            'status' => 'active',
        ])->assertSessionHas('bd_error', 'This partner is already saved.');
        $this->assertSame('closed', $closed->fresh()->status);

        // Active ta close hole reopen chole.
        $this->post(route('bd.partners.status', $active->id), [
            'status' => 'closed',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.partners.status', $closed->id), [
            'status' => 'lead',
        ])->assertSessionHas('bd_status');
        $this->assertSame('lead', $closed->fresh()->status);

        // Shipment edit diye onno shipment er copy banano jabe na.
        $quality = $this->userWithRole(StaffRole::QualityExport);
        \App\Models\Shipment::create([
            'product_name' => 'Mango', 'destination' => 'United Kingdom',
            'status' => 'planned', 'eta' => '2027-01-10',
            'created_by' => $quality->id,
        ]);
        $other = \App\Models\Shipment::create([
            'product_name' => 'Potato', 'destination' => 'Malaysia',
            'status' => 'planned', 'eta' => '2027-01-11',
            'created_by' => $quality->id,
        ]);
        $this->actingAs($quality)
            ->post("/export/shipments/{$other->id}/update", [
                'product' => ' mango ', 'destination' => 'united kingdom',
                'status' => 'planned', 'eta' => '2027-01-10',
            ])->assertSessionHas('quality_error',
                'This shipment is already saved. Change ETA or destination for a new one.');
        $this->assertSame('Potato', $other->fresh()->product_name);

        // Nijer row same rekhe note edit chole (self bad).
        $this->post("/export/shipments/{$other->id}/update", [
            'product' => 'Potato', 'destination' => 'Malaysia',
            'status' => 'planned', 'eta' => '2027-01-11',
            'note' => 'Ready soon',
        ])->assertSessionHas('quality_status');
        $this->assertSame('Ready soon', $other->fresh()->note);
    }

    public function test_quality_progress_counts_all_active_and_list_shows_total(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $first = \App\Models\Shipment::create([
            'product_name' => 'Ship 0', 'destination' => 'United Kingdom',
            'status' => 'packing', 'created_by' => $quality->id,
        ]);
        foreach (array_keys(\App\Models\Shipment::STEPS) as $key) {
            \App\Models\ShipmentCheck::create([
                'shipment_id' => $first->id, 'kind' => 'step',
                'item_key' => $key, 'is_done' => true,
            ]);
        }
        foreach (array_keys(\App\Models\Shipment::DOCUMENTS) as $key) {
            \App\Models\ShipmentCheck::create([
                'shipment_id' => $first->id, 'kind' => 'document',
                'item_key' => $key, 'is_done' => true,
            ]);
        }
        for ($i = 1; $i <= 100; $i++) {
            \App\Models\Shipment::create([
                'product_name' => 'Ship '.$i,
                'destination' => 'United Kingdom',
                'status' => 'packing', 'created_by' => $quality->id,
            ]);
        }

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        // List 100, total 101; progress sob 101 active diye:
        // ekta 100%, baki 0% -> average 1%.
        $this->assertCount(100, $page->shipments);
        $this->assertSame(101, $page->shipmentsTotal);
        $this->assertSame(101, $page->exportProgress['active']);
        $this->assertSame(1, $page->exportProgress['steps_percent']);
        $this->assertSame(1, $page->exportProgress['documents_percent']);
        $this->get('/quality-export/quality-export-ops')
            ->assertOk()->assertSee('Showing 100 of 101 shipments.');
    }

    public function test_qa_average_ignores_reviews_without_score(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $task = Task::create([
            'title' => 'QA task', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        foreach ([['approved', 5], ['approved', null], ['rework', 1]] as [$decision, $score]) {
            \App\Models\QaReview::create([
                'task_id' => $task->id, 'reviewer_id' => $quality->id,
                'decision' => $decision, 'score' => $score,
            ]);
        }

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        // (5 + 1) / 2 scored = 3.0, score chara review shoho na.
        $this->assertSame(3.0, $page->charts['qa']['avg_score']);
    }

    public function test_qa_average_null_when_no_scored_reviews(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $task = Task::create([
            'title' => 'QA task', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'approved',
            'priority' => 'normal',
        ]);
        \App\Models\QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => null,
        ]);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertNull($page->charts['qa']['avg_score']);
        $this->assertFalse($page->charts['qa']['demo']);
    }

    public function test_om_employee_phone_uses_profile_phone_rule(): void
    {
        $om = $this->userWithRole(StaffRole::OperationManager);
        $worker = $this->userWithRole(StaffRole::Creative);

        foreach (['+-----', 'call me maybe', '123456789012345678901'] as $bad) {
            $this->actingAs($om)->post(route('employees.update', $worker->id), [
                'phone' => $bad,
            ])->assertSessionHasErrors('phone');
            $this->assertNull($worker->fresh()->phone);
        }

        $this->actingAs($om)->post(route('employees.update', $worker->id), [
            'phone' => '+880 1711-111111',
        ])->assertSessionHas('control_status');
        $this->assertSame('+880 1711-111111', $worker->fresh()->phone);

        // OM er bosano phone diye employee nijer profile o save pare.
        $this->actingAs($worker)->post('/profile/update', [
            'name' => $worker->name, 'phone' => '+880 1711-111111',
        ])->assertSessionHas('profile_status');
    }

    public function test_quality_blade_no_corrupted_trailing_tags_and_sends_is_done(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/quality-export-ops.blade.php'));
        $this->assertStringNotContainsString('</x:parameter>', $blade);
        $this->assertStringNotContainsString('</atem:invoke>', $blade);
        $this->assertStringEndsWith(
            '</x-filament-panels::page>', trim($blade));
        $this->assertStringContainsString('name="is_done"', $blade);
        $this->assertStringContainsString('Showing', $blade);
    }

    public function test_v108_employee_clear_fields_and_absent_keeps(): void
    {
        $om = $this->userWithRole(StaffRole::OperationManager);
        $worker = $this->userWithRole(StaffRole::Creative);
        $worker->forceFill(['designation' => 'Editor', 'employee_code' => 'DM-9',
            'phone' => '+880 1711-111111'])->save();

        // Field na pathale ager tai thake.
        $this->actingAs($om)->post(route('employees.update', $worker->id), [])
            ->assertSessionHas('control_status');
        $this->assertSame('Editor', $worker->fresh()->designation);

        // Faka pathale clear hoy (age purono theke jeto).
        $this->actingAs($om)->post(route('employees.update', $worker->id), [
            'designation' => '', 'employee_code' => '', 'phone' => '',
        ])->assertSessionHas('control_status');
        $fresh = $worker->fresh();
        $this->assertNull($fresh->designation);
        $this->assertNull($fresh->employee_code);
        $this->assertNull($fresh->phone);
    }

    public function test_v108_contact_guard_separator_and_hyphen_email(): void
    {
        foreach (['01712`345`678', '01712^345^678', '01712&345&678',
            'john-at-gmail-dot-com'] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        foreach (['Mango 120, 130, 140, 150', 'Price 1,250,000 taka'] as $ok) {
            $this->assertFalse(\App\Support\ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v108_stale_hold_click_does_not_invert_and_qc_hold_honest(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $held = \App\Models\Shipment::create([
            'product_name' => 'Stale Mango', 'destination' => 'Malaysia',
            'status' => 'held', 'created_by' => $quality->id,
        ]);

        // Page packing dekhechilo, ekhon held — click e release hobe na.
        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->toggleHold($held->id, 'packing');
        $this->assertSame('held', $held->fresh()->status);
        // V150: double-click/stale hold already-on-hold
        // status-i bole, error na — status ultabe na.
        $this->assertSame('Shipment already on quality hold.',
            session('quality_status'));

        // Shipped shipment e QC hold boshe na, flash o tai bole.
        $shipped = \App\Models\Shipment::create([
            'product_name' => 'Shipped Mango', 'destination' => 'Malaysia',
            'status' => 'shipped', 'created_by' => $quality->id,
        ]);
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipped->id, 'product' => 'Shipped Mango',
            'decision' => 'hold', 'score' => 2, 'note' => 'Wet carton',
        ])->assertSessionHas('quality_status',
            'Quality check saved — shipment already left, hold not applied.');
        $this->assertSame('shipped', $shipped->fresh()->status);
    }

    public function test_v108_tick_note_guard_and_clear(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $packing = \App\Models\Shipment::create([
            'product_name' => 'Note Mango', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id,
        ]);
        $url = "/export/shipments/{$packing->id}/check";

        $this->actingAs($quality)->post($url, [
            'kind' => 'step', 'item_key' => 'grading',
            'is_done' => 1, 'note' => 'call 01712345678',
        ])->assertSessionHas('quality_error');
        $this->assertDatabaseMissing('shipment_checks',
            ['shipment_id' => $packing->id]);

        $this->actingAs($quality)->post($url, [
            'kind' => 'step', 'item_key' => 'grading',
            'is_done' => 1, 'note' => 'Grade A ok',
        ])->assertSessionHas('quality_status');
        $this->assertSame('Grade A ok',
            \App\Models\ShipmentCheck::firstOrFail()->note);

        $this->actingAs($quality)->post($url, [
            'kind' => 'step', 'item_key' => 'grading',
            'is_done' => 1, 'note' => '',
        ])->assertSessionHas('quality_status');
        $this->assertNull(\App\Models\ShipmentCheck::firstOrFail()->note);
    }

    public function test_v108_price_note_contact_guard(): void
    {
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $category = \App\Models\Category::create(['name' => 'Vegetables V108']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Chilli V108',
            'is_active' => true,
        ]);

        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id,
            'note' => 'Buyer phone 01712345678 e dam bolse',
        ])->assertSessionHas('sales_error');
        $this->assertDatabaseMissing('price_notes', ['product_id' => $product->id]);
    }
    public function test_v109_bd_old_input_gated_by_form(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);

        // Partner fail: country sudhu partner form ei fire asbe,
        // note/target form e na.
        $html = $this->actingAs($bd)->from('/business-development/market')
            ->followingRedirects()->post(route('bd.partners.store'), [
                '_form' => 'partner', 'name' => 'PartnerX109',
                'country' => 'Partnerland109', 'status' => 'talking',
                'contact_note' => 'call 01712345678',
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Partnerland109'));

        // Note fail: title/country task/target form e jabe na.
        $html = $this->actingAs($bd)->from('/business-development/market')
            ->followingRedirects()->post(route('bd.notes.store'), [
                '_form' => 'note', 'type' => 'market',
                'title' => 'NoteTitle109', 'country' => 'Noteland109',
                'body' => 'call 01712345678', 'status' => 'open',
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Noteland109'));
        $this->assertSame(1, substr_count($html, 'NoteTitle109'));

        // Target fail (month too old): country onno form e na.
        $html = $this->actingAs($bd)->from('/business-development/market')
            ->followingRedirects()->post(route('bd.targets.store'), [
                '_form' => 'target', 'country' => 'Targetland109',
                'month' => '2020-01', 'target_enquiries' => 5,
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'Targetland109'));

        // Task fail (past due): title note form e na, assignee
        // sudhu task form ei selected.
        $html = $this->actingAs($bd)->from('/business-development/market')
            ->followingRedirects()->post(route('bd.tasks.store'), [
                '_form' => 'task', 'title' => 'TaskTitle109',
                'assigned_to' => $sales->id,
                'due_at' => now('Asia/Dhaka')->subDay()->toDateString(),
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'TaskTitle109'));
        $this->assertSame(1, substr_count($html, 'value="'.$sales->id.'" selected'));
    }

    public function test_v109_bd_follow_up_assign_old_restored_per_row(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $a = $this->quote(['follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString()]);
        $this->quote(['follow_up_at' => now('Asia/Dhaka')->addDays(2)->toDateString()]);
        $past = now('Asia/Dhaka')->subDay()->toDateString();

        // V110: follow-up form alada discriminator — past date
        // fail hole old sudhu follow-up form ei, latest e na
        // (buyer_type muche jawar risk sesh).
        $html = $this->actingAs($bd)->from('/business-development/market')
            ->followingRedirects()->post(route('bd.quotes.assign', $a->id), [
                '_form' => 'assign-followup-'.$a->id, 'quote_id' => $a->id,
                'assigned_to' => $sales->id, 'follow_up_at' => $past,
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'value="'.$past.'"'));
        $this->assertSame(1, substr_count($html, 'value="'.$sales->id.'" selected'));
        $this->assertStringContainsString(
            'name="_form" value="assign-'.$a->id.'"', $html);
    }

    public function test_v109_quality_old_input_gated_by_form(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $from = '/quality-export/quality-export-ops';

        // New shipment fail: product/note QC form e jabe na.
        $html = $this->actingAs($quality)->from($from)
            ->followingRedirects()->post(route('export.shipments.store'), [
                '_form' => 'new_shipment',
                'product' => 'NewMango109 01712345678',
                'destination' => 'Newland109', 'note' => 'NewNote109',
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'NewMango109'));
        $this->assertSame(1, substr_count($html, 'Newland109'));
        $this->assertSame(1, substr_count($html, 'NewNote109'));

        // QC fail: product/grade/note new shipment form e na.
        $html = $this->actingAs($quality)->from($from)
            ->followingRedirects()->post(route('export.quality-checks.store'), [
                '_form' => 'quality_check',
                'product' => 'QcMango109 01712345678',
                'grade' => 'Grade109', 'note' => 'QcNote109',
                'decision' => 'hold',
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'QcMango109'));
        $this->assertSame(1, substr_count($html, 'Grade109'));
        $this->assertSame(1, substr_count($html, 'QcNote109'));

        // Edit fail: edited value sudhu oi shipment er edit
        // form ei, new shipment form e na. Stale stamp o ache.
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'EditMango109', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id,
        ]);
        $html = $this->actingAs($quality)->from($from)
            ->followingRedirects()
            ->post(route('export.shipments.update', $shipment->id), [
                '_form' => 'edit_shipment_'.$shipment->id,
                'expected_updated_at' => $shipment->updated_at->toDateTimeString(),
                'product' => 'EditedMango109',
                'destination' => 'Editland109 01712345678',
            ])->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'EditedMango109'));
        $this->assertSame(1, substr_count($html, 'Editland109'));
        $this->assertStringContainsString(
            'name="_form" value="edit_shipment_'.$shipment->id.'"', $html);
        $this->assertStringContainsString('name="expected_updated_at"', $html);
    }

    public function test_v109_bd_list_caps_show_totals(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        foreach (range(1, 51) as $i) {
            BdPartner::create(['name' => 'PartnerCap'.$i, 'status' => 'lead',
                'created_by' => $bd->id]);
        }
        foreach (range(1, 11) as $i) {
            BdNote::create(['type' => 'market', 'title' => 'NoteCap'.$i,
                'status' => 'open', 'created_by' => $bd->id]);
        }
        foreach (range(1, 31) as $i) {
            \App\Models\BdTarget::create(['country' => 'TargetCap'.$i,
                'month' => now('Asia/Dhaka')->format('Y-m'),
                'target_enquiries' => 5, 'created_by' => $bd->id]);
        }
        foreach (range(1, 16) as $i) {
            $this->quote(['follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString()]);
        }

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee('Showing 50 of 51 partners.')
            ->assertSee('Showing 10 of 11 notes.')
            ->assertSee('Showing 30 of 31 targets.')
            ->assertSee('Showing 15 of 16 follow-ups.');
    }

    public function test_v109_quality_check_list_shows_total(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        foreach (range(1, 11) as $i) {
            \App\Models\QualityCheck::create([
                'product' => 'QcCap'.$i, 'decision' => 'pass',
                'checked_by' => $quality->id,
            ]);
        }

        $this->actingAs($quality)->get('/quality-export/quality-export-ops')
            ->assertOk()
            ->assertSee('Latest 10 of 11 quality checks.');
    }

    public function test_v109_export_shipment_edit_stale_guard(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'StaleEdit109', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id,
        ]);

        // Purono stamp: write hobe na (Sales V107 pattern).
        $this->actingAs($quality)
            ->post(route('export.shipments.update', $shipment->id), [
                '_form' => 'edit_shipment_'.$shipment->id,
                'expected_updated_at' => '2000-01-01 00:00:00',
                'product' => 'Changed109',
            ])->assertSessionHas('quality_error',
                'This shipment changed. Refresh the page, then save again.');
        $this->assertSame('StaleEdit109', $shipment->fresh()->product_name);

        // Stamp na pathale purono form ager motoi cholbe.
        $this->actingAs($quality)
            ->post(route('export.shipments.update', $shipment->id), [
                'product' => 'AbsentOk109',
            ])->assertSessionHas('quality_status', 'Shipment updated.');
        $this->assertSame('AbsentOk109', $shipment->fresh()->product_name);

        // Thik stamp hole save hobe.
        $this->actingAs($quality)
            ->post(route('export.shipments.update', $shipment->id), [
                '_form' => 'edit_shipment_'.$shipment->id,
                'expected_updated_at' => $shipment->fresh()->updated_at->toDateTimeString(),
                'product' => 'StampOk109',
            ])->assertSessionHas('quality_status', 'Shipment updated.');
        $this->assertSame('StampOk109', $shipment->fresh()->product_name);
    }

    public function test_v109_quality_check_hold_flash_branches(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $held = \App\Models\Shipment::create([
            'product_name' => 'HeldQc109', 'destination' => 'Malaysia',
            'status' => 'held', 'created_by' => $quality->id,
        ]);

        // Age thekei held: "already left" na, already on hold.
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            '_form' => 'quality_check', 'shipment_id' => $held->id,
            'product' => 'HeldQc109', 'decision' => 'hold', 'score' => 2,
            'note' => 'Still wet',
        ])->assertSessionHas('quality_status',
            'Quality check saved — shipment already on hold.');
        $this->assertSame('held', $held->fresh()->status);

        // Shipment link nai: hold claim na.
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            '_form' => 'quality_check', 'product' => 'NoShipQc109',
            'decision' => 'hold', 'score' => 2, 'note' => 'Soft fruit',
        ])->assertSessionHas('quality_status',
            'Quality check saved — hold decision, no shipment linked.');
    }

    public function test_v109_date_input_rejects_year_below_1000(): void
    {
        $rule = \App\Support\DateInput::day();
        $fails = function (string $value) use ($rule): bool {
            $failed = false;
            $rule('date', $value, function () use (&$failed) {
                $failed = true;
            });

            return $failed;
        };

        $this->assertTrue($fails('0999-12-31'));
        $this->assertTrue($fails('0001-01-01'));
        $this->assertTrue($fails('2026-02-31'));
        $this->assertTrue($fails('1000-01-01')); // V110: 2000 er age typo
        $this->assertFalse($fails('2026-12-30'));
    }

    public function test_v110_follow_up_oldest_overdue_and_filter_state(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        // 10 overdue (sobcheye purono 40 din) + 10 due-soon.
        $this->quote(['product_name' => 'OldestOverdue110',
            'follow_up_at' => now('Asia/Dhaka')->subDays(40)->toDateString()]);
        for ($i = 1; $i <= 9; $i++) {
            $this->quote(['product_name' => 'Overdue110 '.$i,
                'follow_up_at' => now('Asia/Dhaka')->subDays($i)->toDateString()]);
        }
        for ($i = 0; $i <= 9; $i++) {
            $this->quote(['product_name' => 'DueSoon110 '.$i,
                'follow_up_at' => now('Asia/Dhaka')->addDays(min($i, 7))->toDateString()]);
        }

        $html = $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->getContent();
        $this->assertStringContainsString('OldestOverdue110', $html);
        $this->assertStringContainsString('DueSoon110 0', $html);

        // Valid buyer_type, quote nai: select e option selected.
        $this->actingAs($bd)
            ->get('/business-development/market?buyer_type=importer')
            ->assertOk()
            ->assertSee('value="importer" selected', false);
    }

    public function test_v110_qc_mismatch_checklist_desired_and_date_bounds(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Chilli110', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id,
        ]);

        // Product mismatch: hold bosbe na, error asbe.
        $this->actingAs($quality)->from('/quality-export/quality-export-ops')
            ->post(route('export.quality-checks.store'), [
                '_form' => 'quality_check', 'shipment_id' => $shipment->id,
                'product' => 'Mango110', 'decision' => 'hold', 'score' => 2,
                // V146: hold decision e karon note lagbe.
                'note' => 'Wet carton',
            ])->assertSessionHasErrors('product');
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertSame(0, \App\Models\QualityCheck::count());

        // Checklist desired state: eki POST duibar, tick thake.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $task = Task::create(['title' => 'Checklist V110',
            'assigned_to' => $bd->id, 'assigned_by' => $bd->id,
            'status' => 'in_progress', 'priority' => 'normal']);
        $item = $task->checklist()->create(['label' => 'Step V110',
            'is_done' => false]);
        $this->actingAs($bd)->post(route('checklist.toggle', $item->id),
            ['is_done' => 1])->assertSessionHas('task_status');
        $doneBy = $item->fresh()->done_by;
        $this->actingAs($bd)->post(route('checklist.toggle', $item->id),
            ['is_done' => 1])->assertSessionHas('task_status');
        $this->assertTrue((bool) $item->fresh()->is_done);
        $this->assertSame($doneBy, $item->fresh()->done_by);

        // DateInput bounds: day + moment duitai.
        foreach (['day' => ['2099-01-01', '9999-01-01', '1999-12-31'],
                  'moment' => ['0999-01-01T10:00', '2040-01-01T10:00']] as $kind => $bad) {
            $rule = \App\Support\DateInput::{$kind}();
            foreach ($bad as $value) {
                $failed = false;
                $rule('date', $value, function () use (&$failed) {
                    $failed = true;
                });
                $this->assertTrue($failed, $kind.' '.$value);
            }
        }
        $rule = \App\Support\DateInput::moment();
        $failed = false;
        $rule('date', '2026-12-30T10:00', function () use (&$failed) {
            $failed = true;
        });
        $this->assertFalse($failed);
    }


    public function test_v111_range_country_variant_backfill_and_target(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        // Ek-side range: notice asbe, chupchap apply hobe na.
        $this->actingAs($bd)->get('/business-development/market?from=2020-01-01')
            ->assertOk()->assertSee('Date range not applied');

        // Double-space country variant filter e ashbe; contact-like
        // country heading e raw dekhabe na.
        $this->quote(['product_name' => 'VariantMango111',
            'country' => 'United  Kingdom']);
        $this->get('/business-development/market?country='.urlencode('United Kingdom'))
            ->assertOk()->assertSee('VariantMango111');
        $this->get('/business-development/market?country='.urlencode('john@gmail.com'))
            ->assertOk()->assertDontSee('john@gmail.com');

        // 20 overdue, due-soon nai: 15 ta dekhabe (backfill).
        for ($i = 1; $i <= 20; $i++) {
            $this->quote(['product_name' => 'Backfill111 '.$i,
                'follow_up_at' => now('Asia/Dhaka')->subDays(30 - $i)->toDateString()]);
        }
        $html = $this->get('/business-development/market')->assertOk()->getContent();
        $this->assertStringContainsString('Backfill111 15', $html);
        QuoteRequest::where('product_name', 'like', 'Backfill111%')
            ->update(['created_at' => now()->subDay()]);

        // Legacy buyer_type: select nai, save e muche jabe na.
        $legacy = $this->quote(['product_name' => 'LegacyType111',
            'buyer_type' => 'retailer']);
        $this->get('/business-development/market')->assertOk()
            ->assertSee('Buyer type set by Sales');
        $this->post(route('bd.quotes.assign', $legacy->id), [
            'follow_up_at' => now('Asia/Dhaka')->addDays(2)->toDateString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame('retailer', $legacy->fresh()->buyer_type);

        // Double-space target row: duplicate banto na.
        \App\Models\BdTarget::create(['country' => 'United  Kingdom',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5, 'created_by' => $bd->id]);
        $this->post(route('bd.targets.store'), [
            'country' => 'United Kingdom',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 9,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, \App\Models\BdTarget::count());
        $this->assertSame(9, (int) \App\Models\BdTarget::first()->target_enquiries);
    }

    public function test_v112_country_variant_merge_and_closed_variant(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        // Ek-i country 3 variant e: bar/suggestion count split hoto.
        $this->quote(['country' => 'United Kingdom']);
        $this->quote(['country' => 'united  kingdom']);
        $this->quote(['country' => 'united  kingdom']);
        $this->quote(['country' => 'UNITED KINGDOM']);
        // Ek variant e closed thakleo onno variant suggestion asto.
        $this->quote(['country' => 'Malaysia', 'status' => 'closed']);
        $this->quote(['country' => 'malaysia ']);

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee('4 enquiry, 0 closed')
            ->assertDontSee('1 enquiry, 0 closed')
            ->assertSee('<strong>4</strong>', false);
    }

    public function test_v112_future_rows_and_weekly_boundary(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->travelTo(now('Asia/Dhaka')->startOfDay()->addHours(12));

        // Calendar week (V116): thik week-start instant duita
        // week ei count hobe na, sudhu this week e.
        $boundary = $this->quote(['country' => 'BoundaryLand']);
        $boundary->forceFill(['created_at' => now('Asia/Dhaka')
            ->startOfWeek()->utc()])->save();

        // Future month target e future-dated enquiry actual asto;
        // future message website 30d count e asto.
        $future = $this->quote(['country' => 'FutureLand']);
        $future->forceFill(['created_at' => now()->addDays(10)])->save();
        \App\Models\BdTarget::create(['country' => 'FutureLand',
            'month' => now('Asia/Dhaka')->addMonth()->format('Y-m'),
            'target_enquiries' => 5, 'created_by' => $bd->id]);
        $message = \App\Models\ContactMessage::create([
            'name' => 'Future Buyer', 'email' => 'future@example.com',
            'country' => 'FutureLand', 'status' => 'new',
            'message' => 'Need mango',
        ]);
        $message->forceFill(['created_at' => now()->addDays(10)])->save();

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee('1 this week · 0 last week')
            ->assertSee('0/5')
            ->assertDontSee('1/5')
            ->assertSee('<strong>0</strong> website messages', false);
        $this->travelBack();
    }

    public function test_v112_duplicate_body_type_and_stale_status(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        // Same title/date, body alada: legit second note cholbe;
        // identical open note ekhono duplicate.
        $note = ['type' => 'market', 'title' => 'London price',
            'country' => 'United Kingdom', 'body' => 'First body'];
        $this->actingAs($bd)->post(route('bd.notes.store'), $note)
            ->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'),
            [...$note, 'body' => 'Second body'])
            ->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'),
            [...$note, 'body' => 'Second body'])
            ->assertSessionHas('bd_error');
        $this->assertSame(2, BdNote::count());

        // Done note abar add kora jabe.
        BdNote::create(['type' => 'market', 'title' => 'Done note',
            'body' => 'Old body', 'status' => 'done',
            'created_by' => $bd->id]);
        $this->post(route('bd.notes.store'), ['type' => 'market',
            'title' => 'Done note', 'body' => 'Old body'])
            ->assertSessionHas('bd_status');

        // Same partner, type alada hole cholbe; same type duplicate.
        $partner = ['name' => 'Same Co', 'country' => 'United Kingdom',
            'type' => 'importer'];
        $this->post(route('bd.partners.store'), $partner)
            ->assertSessionHas('bd_status');
        $this->post(route('bd.partners.store'),
            [...$partner, 'type' => 'distributor'])
            ->assertSessionHas('bd_status');
        $this->post(route('bd.partners.store'), $partner)
            ->assertSessionHas('bd_error');
        $this->assertSame(2, BdPartner::count());

        // Stale tab status overwrite hobe na.
        $savedNote = BdNote::where('title', 'London price')->firstOrFail();
        $this->post(route('bd.notes.status', $savedNote->id), [
            'status' => 'done', 'expected_status' => 'planned',
        ])->assertSessionHas('bd_error');
        $this->assertSame('open', $savedNote->fresh()->status);
        $this->post(route('bd.notes.status', $savedNote->id), [
            'status' => 'done', 'expected_status' => 'open',
        ])->assertSessionHas('bd_status');
        $savedPartner = BdPartner::firstOrFail();
        $this->post(route('bd.partners.status', $savedPartner->id), [
            'status' => 'talking', 'expected_status' => 'active',
        ])->assertSessionHas('bd_error');
        $this->assertSame('lead', $savedPartner->fresh()->status);
    }

    public function test_v112_assign_idempotent_legacy_buyer_caps(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $om = $this->userWithRole(StaffRole::OperationManager);
        $sales = $this->userWithRole(StaffRole::SalesManager);

        // Legacy buyer_type BD bodlate/muchte parbe na, OM parbe.
        $legacy = $this->quote(['buyer_type' => 'retailer']);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $legacy->id),
            ['buyer_type' => 'importer'])->assertSessionHas('bd_error');
        $this->post(route('bd.quotes.assign', $legacy->id),
            ['buyer_type' => ''])->assertSessionHas('bd_error');
        $this->assertSame('retailer', $legacy->fresh()->buyer_type);
        $this->actingAs($om)->post(route('bd.quotes.assign', $legacy->id),
            ['buyer_type' => 'importer'])->assertSessionHas('bd_status');
        $this->assertSame('importer', $legacy->fresh()->buyer_type);

        // Double submit: same value + purono stamp = already saved;
        // alada value + purono stamp = stale error.
        $quote = $this->quote(['product_name' => 'DoubleSubmit112']);
        $assign = ['assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->addDays(2)->toDateString()];
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id),
            $assign)->assertSessionHas('bd_status');
        $this->post(route('bd.quotes.assign', $quote->id),
            [...$assign, 'expected_updated_at' => '2000-01-01 00:00:00'])
            ->assertSessionHas('bd_status');
        $this->post(route('bd.quotes.assign', $quote->id), [
            ...$assign,
            'follow_up_at' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'expected_updated_at' => '2000-01-01 00:00:00',
        ])->assertSessionHas('bd_error');

        // Cap total: calendar/shipment/product gap silent chilo.
        for ($i = 1; $i <= 11; $i++) {
            BdNote::create(['type' => 'fair', 'title' => 'CapNote '.$i,
                'event_date' => now('Asia/Dhaka')->addDays($i)->toDateString(),
                'created_by' => $bd->id]);
            \App\Models\Shipment::create(['product_name' => 'Ship '.$i,
                'destination' => 'Malaysia', 'status' => 'packing',
                'created_by' => $bd->id]);
            Product::factory()->create(['name' => 'GapProd '.$i]);
        }
        // Double-space product asked hole gap e asbe na.
        Product::factory()->create(['name' => 'Green  chilli112']);
        $this->quote(['product_name' => 'green chilli112']);

        // Legacy status select e selected thakbe, unchanged save cholbe.
        $partner = BdPartner::create(['name' => 'Legacy Partner',
            'status' => 'legacy_partner', 'created_by' => $bd->id]);
        $note = BdNote::create(['type' => 'market',
            'title' => 'Legacy note', 'status' => 'waiting_legacy',
            'created_by' => $bd->id]);

        $html = $this->get('/business-development/market')
            ->assertOk()->getContent();
        $this->assertStringContainsString('Showing 10 of 11 dated notes', $html);
        $this->assertStringContainsString('Showing 10 of 11 shipments', $html);
        $this->assertStringContainsString('Showing 10 of 11 products', $html);
        // Asked double-space product gap e nai (total 11, sudhu
        // GapProd), season e ekbar. Raw HTML count Livewire
        // snapshot shoho double count kore, tai page data diye.
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market'));
        \Illuminate\Support\Facades\Auth::login($bd);
        $capPage = new \App\Filament\Staff\Pages\BdMarket;
        $capPage->mount();
        $this->assertSame(11, $capPage->productGapTotal);
        $this->assertNotContains('Green  chilli112', $capPage->productGap);
        $this->assertSame(1, collect($capPage->season)
            ->where('name', 'Green  chilli112')->count());
        // Legacy status option carries the V119 token, not raw.
        $this->assertStringContainsString('value="'
            .\App\Support\ContactGuard::statusToken(
                'legacy_partner', BdPartner::STATUSES).'" selected', $html);
        $this->assertStringContainsString('value="'
            .\App\Support\ContactGuard::statusToken(
                'waiting_legacy', BdNote::STATUSES).'" selected', $html);

        $this->post(route('bd.partners.status', $partner->id), [
            'status' => 'legacy_partner',
            'expected_status' => 'legacy_partner',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.notes.status', $note->id), [
            'status' => 'waiting_legacy',
            'expected_status' => 'waiting_legacy',
        ])->assertSessionHas('bd_status');
    }


    public function test_v114_invisible_unicode_key_and_stale_delete(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => "\u{00A0}\u{200B}",
        ])->assertSessionHasErrors('title');

        // NBSP country target normal spelling er sathe ek row.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => "United\u{00A0}Kingdom",
            'month' => now('Asia/Dhaka')->format('Y-m'), 'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'united  kingdom',
            'month' => now('Asia/Dhaka')->format('Y-m'), 'target_enquiries' => 12,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, \App\Models\BdTarget::count());
        $this->assertSame(12, (int) \App\Models\BdTarget::first()->target_enquiries);

        // Stale delete guard.
        $note = BdNote::create(['type' => 'fair', 'title' => 'V114 note',
            'status' => 'open', 'created_by' => $bd->id]);
        $this->actingAs($bd)->post(route('bd.notes.delete', $note->id), [
            'expected_updated_at' => '2000-01-01 00:00:00',
        ])->assertSessionHas('bd_error');
        $this->assertDatabaseHas('bd_notes', ['id' => $note->id]);
        $this->actingAs($bd)->post(route('bd.notes.delete', $note->id), [
            'expected_updated_at' => $note->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertDatabaseMissing('bd_notes', ['id' => $note->id]);
    }

    public function test_v114_quality_recheck_and_shipment_dates(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);

        // Score bodle re-check cholbe; hubohu duplicate na.
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'product' => 'Green  chilli', 'decision' => 'pass', 'score' => 2,
        ])->assertSessionHas('quality_status');
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'product' => 'Green chilli', 'decision' => 'pass', 'score' => 5,
        ])->assertSessionHas('quality_status');
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'product' => 'green chilli', 'decision' => 'pass', 'score' => 5,
        ])->assertSessionHas('quality_error');
        $this->assertSame(2, \App\Models\QualityCheck::count());

        // ETA departure er age na; delivered future ETA na.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango', 'destination' => 'United Kingdom',
            'departure_date' => now('Asia/Dhaka')->addDays(5)->toDateString(),
            'eta' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'status' => 'planned',
        ])->assertSessionHasErrors('eta');
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango', 'destination' => 'United Kingdom',
            'eta' => now('Asia/Dhaka')->addDays(2)->toDateString(),
            'status' => 'delivered',
        ])->assertSessionHasErrors('eta');
    }

    public function test_v115_message_enquiry_counts_and_note_duplicate_global(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $bd2 = $this->userWithRole(StaffRole::BusinessDevelopment);
        \App\Models\ContactMessage::create([
            'name' => 'Msg Buyer', 'email' => 'msg@example.com',
            'country' => 'United Kingdom', 'products' => 'Green chilli',
            'message' => 'Need weekly supply', 'status' => 'new',
        ]);
        // Message-only filter eo top country dekhabe.
        $this->actingAs($bd)->get('/business-development/market?source=contact')
            ->assertOk()->assertSee('United Kingdom');

        // Ekjon er note onno jon hubohu abar save korte parbe na.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'embassy', 'title' => 'V115 embassy',
            'country' => 'United Kingdom', 'status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->actingAs($bd2)->post(route('bd.notes.store'), [
            'type' => 'embassy', 'title' => 'V115 embassy',
            'country' => 'United Kingdom', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::where('title', 'V115 embassy')->count());

        // Target 0 na.
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 0,
        ])->assertSessionHasErrors('target_enquiries');

        // Quality: held shipment e pass hole hold er kotha bolbe.
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'Green chilli', 'product_name' => 'Green chilli',
            'destination' => 'United Kingdom', 'status' => 'held',
        ]);
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'product' => 'Green chilli', 'shipment_id' => $shipment->id,
            'decision' => 'pass', 'score' => 5,
        ])->assertSessionHas('quality_status',
            'Quality check saved — pass. Shipment is still on quality hold; use Release hold to clear it.');

        // Backward shipment status na.
        $moving = \App\Models\Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'status' => 'in_transit',
        ]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $moving->id), [
                'product' => 'Mango', 'destination' => 'Malaysia',
                'status' => 'planned',
            ])->assertSessionHas('quality_error');
        $this->assertSame('in_transit', $moving->fresh()->status);
    }


    public function test_v116_legacy_shipment_edit_and_duplicate_pair_note_edit(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);

        // Legacy status unchanged rekhe edit cholbe (age validation e atkato).
        $legacy = \App\Models\Shipment::create([
            'product' => 'Legacy Mango', 'product_name' => 'Legacy Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'dispatched', 'note' => 'Old note',
        ]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $legacy->id), [
                'product' => 'Legacy Mango', 'destination' => 'Malaysia',
                'status' => 'dispatched', 'note' => 'Updated note',
            ])->assertSessionHas('quality_status', 'Shipment updated.');
        $this->assertSame('dispatched', $legacy->fresh()->status);
        $this->assertSame('Updated note', $legacy->fresh()->note);

        // Legacy duplicate pair: key field unchanged hole note
        // edit duplicate guard e atkabe na.
        $pair = ['product' => 'Pair Chilli', 'product_name' => 'Pair Chilli',
            'destination' => 'United Kingdom', 'country' => 'United Kingdom',
            'status' => 'packing'];
        $first = \App\Models\Shipment::create($pair + ['note' => 'First']);
        \App\Models\Shipment::create($pair + ['note' => 'Second']);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $first->id), [
                'product' => 'Pair Chilli', 'destination' => 'United Kingdom',
                'status' => 'packing', 'note' => 'First edited',
            ])->assertSessionHas('quality_status', 'Shipment updated.');
        $this->assertSame('First edited', $first->fresh()->note);

        // Key field bodle duplicate banano ekhono badha.
        // Note o duplicate key te (V123), tai pair er note-i dao.
        $other = \App\Models\Shipment::create([
            'product' => 'Other Herb', 'product_name' => 'Other Herb',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'note' => 'Second',
        ]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $other->id), [
                'product' => 'Pair Chilli', 'destination' => 'United Kingdom',
                'status' => 'packing',
            ])->assertSessionHas('quality_error');
        $this->assertSame('Other Herb', $other->fresh()->product_name);
    }

    public function test_v116_noop_saves_write_no_audit(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $audit = fn (string $action) => \App\Models\AuditLog::where('action', $action)->count();

        // Partner same status.
        $partner = BdPartner::create([
            'name' => 'Noop Partner', 'status' => 'lead', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(route('bd.partners.status', $partner->id),
            ['status' => 'lead'])
            ->assertSessionHas('bd_status', 'Partner already Lead.');
        $this->assertSame(0, $audit('bd.partner_status'));

        // Target same value (first save audit 1, second na).
        $target = ['country' => 'United Kingdom',
            'month' => now('Asia/Dhaka')->format('Y-m'), 'target_enquiries' => 10];
        $this->actingAs($bd)->post(route('bd.targets.store'), $target)
            ->assertSessionHas('bd_status', 'Target saved.');
        $this->actingAs($bd)->post(route('bd.targets.store'), $target)
            ->assertSessionHas('bd_status', 'Target already saved.');
        $this->assertSame(1, $audit('bd.target_saved'));

        // Assign same owner/date/type.
        $followUp = now('Asia/Dhaka')->addDays(3)->toDateString();
        $quote = $this->quote(['assigned_to' => $sales->id,
            'follow_up_at' => $followUp, 'buyer_type' => 'importer']);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id, 'follow_up_at' => $followUp,
            'buyer_type' => 'importer',
        ])->assertSessionHas('bd_status', 'Enquiry already saved.');
        $this->assertSame(0, $audit('bd.quote_assigned'));

        // Shipment unchanged.
        $eta = now('Asia/Dhaka')->addDays(10)->toDateString();
        $shipment = \App\Models\Shipment::create([
            'product' => 'Noop Mango', 'product_name' => 'Noop Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'eta' => $eta, 'note' => 'Keep',
        ]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), [
                'product' => 'Noop Mango', 'destination' => 'Malaysia',
                'status' => 'packing', 'eta' => $eta, 'note' => 'Keep',
            ])->assertSessionHas('quality_status',
                'Shipment already saved — nothing changed.');
        $this->assertSame(0, $audit('export.shipment_updated'));

        // Tick same state (first tick audit 1, second na).
        $tick = ['kind' => 'step', 'item_key' => 'grading', 'is_done' => 1];
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), $tick)
            ->assertSessionHas('quality_status', 'Grading done.');
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), $tick)
            ->assertSessionHas('quality_status', 'Grading already done.');
        $this->assertSame(1, $audit('export.check_toggled'));
    }

    public function test_v116_hold_release_keeps_shipment_note(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $note = 'Original note start — '.str_repeat('packing detail ', 20);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Hold Mango', 'destination' => 'Malaysia',
            'status' => 'packing', 'note' => $note,
        ]);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->toggleHold($shipment->id, 'packing');
        $this->assertSame('held', $shipment->fresh()->status);
        $this->assertSame($note, $shipment->fresh()->note);

        $page->toggleHold($shipment->id, 'held');
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertSame($note, $shipment->fresh()->note);
        // V146: release alada action.
        $this->assertSame(1, \App\Models\AuditLog::where(
            'action', 'shipment.quality_hold')->count());
        $this->assertSame(1, \App\Models\AuditLog::where(
            'action', 'shipment.quality_hold_released')->count());
    }

    public function test_v116_pipeline_legacy_task_chart_and_closed_quote_form(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        \App\Models\Shipment::create([
            'product_name' => 'Legacy One', 'status' => 'dispatched',
        ]);
        \App\Models\Shipment::create([
            'product_name' => 'Packed One', 'status' => 'packing',
        ]);
        Task::create(['title' => 'Blocked job', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'blocked', 'priority' => 'normal']);
        Task::create(['title' => 'QA job', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'qa_review', 'priority' => 'normal']);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        // Pipeline row jog total er soman, legacy row ache.
        $this->assertSame($page->shipmentsTotal,
            collect($page->pipeline)->sum('total'));
        $this->assertSame(1, collect($page->pipeline)
            ->firstWhere('label', 'Other (legacy)')['total'] ?? null);
        $taskLabels = collect($page->charts['tasks']['rows'])->pluck('label');
        $this->assertTrue($taskLabels->contains('Blocked'));
        $this->assertTrue($taskLabels->contains('QA review'));
        $this->assertFalse($taskLabels->contains('Cancelled'));

        // Closed quote e BD assign form na, OM note.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->quote(['status' => 'closed', 'product_name' => 'Closed Herb']);
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertSee('Closed — reopen in Sales to reassign.')
            ->assertSee('All countries · all buyer types · last 8 weeks');
    }

    public function test_v116_weekly_calendar_week_and_new_market_cap(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        // Wednesday: last Sunday rolling 7d te porto, calendar
        // week e last week. This Monday this week.
        $this->travelTo(\Illuminate\Support\Carbon::parse(
            '2026-12-30 10:00:00', 'Asia/Dhaka'));
        $this->quote()->forceFill(['created_at' => \Illuminate\Support\Carbon::parse(
            '2026-12-28 10:00:00', 'Asia/Dhaka')->utc()])->save();
        $this->quote()->forceFill(['created_at' => \Illuminate\Support\Carbon::parse(
            '2026-12-27 10:00:00', 'Asia/Dhaka')->utc()])->save();

        $this->actingAs($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $quotes = collect($page->weekly)->firstWhere('label', 'Quotes');
        $this->assertSame(1, $quotes['now']);
        $this->assertSame(1, $quotes['before']);
        $this->travelBack();

        // New market cap: 9 notun + ager United Kingdom = 10.
        foreach (range(1, 9) as $i) {
            $this->quote(['country' => 'Country '.$i]);
        }
        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertSee('Showing 8 of 10 new markets')
            ->assertSee('All countries · all time');
    }


    public function test_v117_bd_held_payslip_and_new_market_hidden(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $run = PayrollRun::create(['month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'approved', 'generated_by' => $bd->id, 'total_net' => 5000]);
        Payslip::create(['payroll_run_id' => $run->id, 'user_id' => $bd->id,
            'basic' => 5000, 'net' => 5000, 'status' => 'held']);
        // Contact-like country "Hidden" suggestion hobe na.
        $this->quote(['country' => 'buyer@example.com', 'status' => 'new']);
        $this->actingAs($bd)->get('/business-development/market')->assertOk()
            ->assertSee('Held — not paid yet. Ask OM.')
            ->assertDontSee('Hidden · 1 enquiry');
    }

    public function test_v117_quality_product_from_shipment_and_tick_note_clear(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'V117 chilli', 'product_name' => 'V117 chilli',
            'destination' => 'United Kingdom', 'country' => 'United Kingdom',
            'status' => 'packing', 'created_by' => $quality->id]);
        // Product faka + shipment pick = shipment er product.
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'product' => '', 'shipment_id' => $shipment->id,
            'decision' => 'pass', 'score' => 5,
        ])->assertSessionHas('quality_status');
        $this->assertDatabaseHas('quality_checks', ['product' => 'V117 chilli']);

        // Tick note reopen e muche jabe.
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'grading', 'is_done' => 1,
            'note' => 'V117 note',
        ])->assertSessionHas('quality_status');
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'grading', 'is_done' => 0,
        ])->assertSessionHas('quality_status');
        $check = \App\Models\ShipmentCheck::where('shipment_id', $shipment->id)
            ->where('item_key', 'grading')->firstOrFail();
        $this->assertNull($check->note);
        $this->assertNull($check->done_by);
    }

    public function test_v117_hold_release_back_to_planned(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'V117 held mango', 'product_name' => 'V117 held mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'planned', 'created_by' => $quality->id]);
        $page = new \App\Filament\Staff\Pages\QualityExportOps();
        $this->actingAs($quality);
        $page->toggleHold($shipment->id, 'planned');
        $this->assertSame('held', $shipment->fresh()->status);
        $page->toggleHold($shipment->id, 'held');
        $this->assertSame('planned', $shipment->fresh()->status);
    }


    public function test_v118_bd_legacy_status_type_masked(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->quote(['status' => 'qstat@example.com',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString()]);
        \App\Models\ContactMessage::create([
            'name' => 'Msg Buyer', 'email' => 'msg@example.com',
            'country' => 'Malaysia', 'products' => 'Mango',
            'status' => 'mstat@example.com', 'message' => 'Need mango',
        ]);
        \App\Models\Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'sstat@example.com', 'created_by' => $bd->id]);
        BdPartner::create(['name' => 'Partner V118', 'country' => 'Malaysia',
            'type' => 'ptype@example.com', 'status' => 'pstat@example.com',
            'created_by' => $bd->id]);
        BdNote::create(['type' => 'market', 'title' => 'Note V118',
            'status' => 'nstat@example.com', 'created_by' => $bd->id]);

        $this->actingAs($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertSame('Hidden', $page->partners[0]['status']);
        // V119: status_raw ekhon token, raw na.
        $this->assertStringStartsWith('legacy:', $page->partners[0]['status_raw']);
        $this->assertSame('Hidden', $page->partners[0]['type']);
        $this->assertSame('Hidden', $page->notesByType['market'][0]['status']);
        $this->assertStringStartsWith('legacy:',
            $page->notesByType['market'][0]['status_raw']);
        $this->assertSame('Hidden', $page->shipments[0]['status']);
        $this->assertSame('Hidden', $page->followUps[0]['status']);
        foreach ($page->latest as $row) {
            $this->assertSame('Hidden', $row['status']);
        }

        // V119: form value teo raw nai, token thake.
        $this->get('/business-development/market')->assertOk()
            ->assertSee('Hidden')
            ->assertDontSee('qstat@example.com')
            ->assertDontSee('mstat@example.com')
            ->assertDontSee('sstat@example.com')
            ->assertDontSee('pstat@example.com')
            ->assertDontSee('nstat@example.com')
            ->assertDontSee('ptype@example.com');
    }

    public function test_v118_quality_legacy_fields_masked_and_derived_product_guard(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'prod@example.com',
            'product_name' => 'prod@example.com',
            'destination' => 'dest@example.com',
            'country' => 'dest@example.com',
            'origin' => 'orig@example.com',
            'note' => 'call buyer@example.com now',
            'status' => 'packing', 'created_by' => $quality->id]);
        \App\Models\QualityCheck::create([
            'shipment_id' => $shipment->id,
            'product' => 'qcprod@example.com',
            'grade' => 'qcgrade@example.com',
            'note' => 'mail qc@example.com please',
            'decision' => 'pass', 'checked_by' => $quality->id]);

        $this->actingAs($quality)
            ->get('/quality-export/quality-export-ops')->assertOk()
            ->assertSee('Hidden')
            ->assertDontSee('prod@example.com')
            ->assertDontSee('dest@example.com')
            ->assertDontSee('orig@example.com')
            ->assertDontSee('buyer@example.com')
            ->assertDontSee('qcprod@example.com')
            ->assertDontSee('qcgrade@example.com')
            ->assertDontSee('qc@example.com');

        // Blank product + legacy contact shipment product:
        // derive er pore guard reject korbe, QC save hobe na.
        $this->post(route('export.quality-checks.store'), [
            'product' => '', 'shipment_id' => $shipment->id,
            'decision' => 'pass',
        ])->assertSessionHasErrors('product');
        $this->assertSame(1, \App\Models\QualityCheck::count());
    }

    public function test_v118_old_stamp_restore_latest_and_clear_forms(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $quote = $this->quote(['status' => 'new',
            'follow_up_at' => now('Asia/Dhaka')->addDays(2)->toDateString()]);

        $this->actingAs($bd)->withSession(['_old_input' => [
            '_form' => 'assign-'.$quote->id,
            'expected_updated_at' => '2020-01-02 03:04:05',
        ]])->get('/business-development/market')->assertOk()
            ->assertSee('value="2020-01-02 03:04:05"', false);

        $this->withSession(['_old_input' => [
            '_form' => 'assign-clear-'.$quote->id,
            'expected_updated_at' => '2020-02-03 04:05:06',
        ]])->get('/business-development/market')->assertOk()
            ->assertSee('value="2020-02-03 04:05:06"', false);
    }

    public function test_v118_bd_write_lock_regressions(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        // Duplicate create: second submit already-saved error.
        $notePayload = ['type' => 'market', 'title' => 'V118 dup note'];
        $this->actingAs($bd)->post(route('bd.notes.store'), $notePayload)
            ->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'), $notePayload)
            ->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());

        $partnerPayload = ['name' => 'V118 dup partner', 'country' => 'Malaysia'];
        $this->post(route('bd.partners.store'), $partnerPayload)
            ->assertSessionHas('bd_status');
        $this->post(route('bd.partners.store'), $partnerPayload)
            ->assertSessionHas('bd_error');
        $this->assertSame(1, BdPartner::count());

        // Stale expected_status / delete stamp ekhono atkabe.
        $note = BdNote::firstOrFail();
        $this->post(route('bd.notes.status', $note->id), [
            'status' => 'done', 'expected_status' => 'planned',
        ])->assertSessionHas('bd_error');
        $this->assertSame('open', $note->fresh()->status);
        $this->post(route('bd.notes.status', $note->id), [
            'status' => 'done', 'expected_status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.notes.delete', $note->id), [
            'expected_updated_at' => '2020-01-01 00:00:00',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());
        $this->post(route('bd.notes.delete', $note->id), [
            'expected_updated_at' => $note->fresh()->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $this->assertSame(0, BdNote::count());
    }

    public function test_v118_legacy_shipment_status_guard_and_hold_audit(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $legacy = \App\Models\Shipment::create([
            'product' => 'V118 legacy', 'product_name' => 'V118 legacy',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'dispatched', 'created_by' => $quality->id]);

        // Unknown status = already left: held/planned/packing na.
        foreach (['held', 'planned', 'packing'] as $target) {
            $this->actingAs($quality)
                ->post(route('export.shipments.update', $legacy->id), [
                    'product' => 'V118 legacy', 'status' => $target,
                ])->assertSessionHas('quality_error');
            $this->assertSame('dispatched', $legacy->fresh()->status);
        }
        // Same-status edit cholbe.
        $this->post(route('export.shipments.update', $legacy->id), [
            'product' => 'V118 legacy', 'status' => 'dispatched',
            'note' => 'V118 note',
        ])->assertSessionHas('quality_status');
        $this->assertSame('V118 note', $legacy->fresh()->note);
        // Blade eo oi option disabled.
        $this->get('/quality-export/quality-export-ops')->assertOk()
            ->assertSee('value="held" disabled', false)
            ->assertSee('value="planned" disabled', false);
        // Shamner status cholbe.
        $this->post(route('export.shipments.update', $legacy->id), [
            'product' => 'V118 legacy', 'status' => 'shipped',
            // V168: shipped hole departure date lagbe.
            'departure_date' => now('Asia/Dhaka')->toDateString(),
        ])->assertSessionHas('quality_status');
        $this->assertSame('shipped', $legacy->fresh()->status);

        // Edit diye held: hold audit, release planned ei ferot.
        $planned = \App\Models\Shipment::create([
            'product' => 'V118 edit hold', 'product_name' => 'V118 edit hold',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'planned', 'created_by' => $quality->id]);
        $this->post(route('export.shipments.update', $planned->id), [
            'product' => 'V118 edit hold', 'status' => 'held',
            'note' => 'Wet carton hold', // V167 hold reason
        ])->assertSessionHas('quality_status');
        $audit = \App\Models\AuditLog::where('action', 'shipment.quality_hold')
            ->where('subject_id', $planned->id)->latest('id')->firstOrFail();
        $this->assertSame('planned', $audit->before['status']);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->toggleHold($planned->id, 'held');
        $this->assertSame('planned', $planned->fresh()->status);

        // Create-as-held: audit shoho, release planned e.
        $this->post(route('export.shipments.store'), [
            'product' => 'V118 create held', 'destination' => 'Malaysia',
            'status' => 'held', 'note' => 'Wet carton hold',
        ])->assertSessionHas('quality_status');
        $created = \App\Models\Shipment::where('product_name', 'V118 create held')
            ->firstOrFail();
        $this->assertSame('held', $created->status);
        $page->toggleHold($created->id, 'held');
        $this->assertSame('planned', $created->fresh()->status);
    }

    public function test_v118_unique_violation_compare_target_and_tick(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $month = now('Asia/Dhaka')->format('Y-m');

        // Race: save er somoy onno row same value diye dhuke gelo
        // — unique violation, kintu value mile tai already-saved.
        $inserted = false;
        \App\Models\BdTarget::saving(function ($target) use (&$inserted, $month) {
            if (! $inserted && $target->country === 'Race Land') {
                $inserted = true;
                \Illuminate\Support\Facades\DB::table('bd_targets')->insert([
                    'country' => 'Race Land', 'month' => $month,
                    'target_enquiries' => 10,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'Race Land', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status', 'Target already saved.');
        $this->assertSame(1, \App\Models\BdTarget::count());

        // Value alada hole already-saved bola jabe na: error + input.
        $insertedTwo = false;
        \App\Models\BdTarget::saving(function ($target) use (&$insertedTwo, $month) {
            if (! $insertedTwo && $target->country === 'Race Two') {
                $insertedTwo = true;
                \Illuminate\Support\Facades\DB::table('bd_targets')->insert([
                    'country' => 'Race Two', 'month' => $month,
                    'target_enquiries' => 99,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->post(route('bd.targets.store'), [
            'country' => 'Race Two', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_error')
            ->assertSessionHasInput('country', 'Race Two');
        $this->assertSame(99, (int) \App\Models\BdTarget::where('country', 'Race Two')
            ->firstOrFail()->target_enquiries);

        // Tick race: saved state intent er soman hole already-saved,
        // alada hole error.
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'V118 tick race', 'product_name' => 'V118 tick race',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);
        $tickInserted = false;
        \App\Models\ShipmentCheck::saving(function ($check) use (&$tickInserted) {
            if (! $tickInserted && $check->item_key === 'grading') {
                $tickInserted = true;
                \Illuminate\Support\Facades\DB::table('shipment_checks')->insert([
                    'shipment_id' => $check->shipment_id, 'kind' => 'step',
                    'item_key' => 'grading', 'is_done' => 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->actingAs($quality)
            ->post(route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading', 'is_done' => 1,
            ])->assertSessionHas('quality_status');
        $this->assertSame(1, \App\Models\ShipmentCheck::count());

        $tickInsertedTwo = false;
        \App\Models\ShipmentCheck::saving(function ($check) use (&$tickInsertedTwo) {
            if (! $tickInsertedTwo && $check->item_key === 'packing') {
                $tickInsertedTwo = true;
                \Illuminate\Support\Facades\DB::table('shipment_checks')->insert([
                    'shipment_id' => $check->shipment_id, 'kind' => 'step',
                    'item_key' => 'packing', 'is_done' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'step', 'item_key' => 'packing', 'is_done' => 1,
        ])->assertSessionHas('quality_error');
    }

    public function test_v118_month_overflow_february_target(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        \App\Models\BdTarget::create([
            'country' => 'Feb Land', 'month' => '2026-02',
            'target_enquiries' => 5, 'created_by' => $bd->id]);

        // 31 March: February ekhono last month.
        \Illuminate\Support\Carbon::setTestNow(
            \Illuminate\Support\Carbon::parse('2026-03-31 12:00:00', 'Asia/Dhaka'));
        try {
            $this->actingAs($bd)->post(route('bd.targets.store'), [
                'country' => 'Feb Two', 'month' => '2026-02',
                'target_enquiries' => 7,
            ])->assertSessionHas('bd_status');

            $page = new \App\Filament\Staff\Pages\BdMarket;
            $page->mount();
            $this->assertTrue(collect($page->targets)
                ->pluck('month')->contains('2026-02'));
        } finally {
            \Illuminate\Support\Carbon::setTestNow(null);
        }
    }

    public function test_v118_subject_only_enquiry_top_and_gap(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $category = \App\Models\Category::create(['name' => 'Fruit V118']);
        foreach (['Mango', 'Green chilli', 'Papaya'] as $name) {
            Product::create(['category_id' => $category->id,
                'name' => $name, 'is_active' => true]);
        }
        \App\Models\ContactMessage::create([
            'name' => 'Msg One', 'email' => 'one@example.com',
            'country' => 'Malaysia', 'products' => '',
            'subject' => 'Mango', 'message' => 'Need mango',
        ]);
        \App\Models\ContactMessage::create([
            'name' => 'Msg Two', 'email' => 'two@example.com',
            'country' => 'Malaysia', 'products' => null,
            'subject' => 'Green chilli, Papaya',
            'message' => 'Need chilli and papaya',
        ]);

        $this->actingAs($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertContains('Mango',
            collect($page->byProduct)->pluck('label')->all());
        $this->assertNotContains('Mango', $page->productGap);
        $this->assertNotContains('Green chilli', $page->productGap);
        $this->assertNotContains('Papaya', $page->productGap);
        $this->assertContains($page->monthly['top_product'],
            ['Mango', 'Green chilli, Papaya']);
    }


    public function test_v119_legacy_status_token_form_and_update(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $partner = BdPartner::create(['name' => 'Partner V119',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'pstat@example.com', 'created_by' => $bd->id]);
        $note = BdNote::create(['type' => 'market', 'title' => 'Note V119',
            'status' => 'nstat@example.com', 'created_by' => $bd->id]);

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertDontSee('pstat@example.com')
            ->assertDontSee('nstat@example.com');

        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $partnerToken = $page->partners[0]['status_raw'];
        $this->assertStringStartsWith('legacy:', $partnerToken);

        // Token diye stale check + status change cholbe.
        $this->post(route('bd.partners.status', $partner->id), [
            'status' => 'talking', 'expected_status' => $partnerToken,
        ])->assertSessionHas('bd_status');
        $this->assertSame('talking', $partner->fresh()->status);

        $noteToken = $page->notesByType['market'][0]['status_raw'];
        $this->post(route('bd.notes.status', $note->id), [
            'status' => $noteToken, 'expected_status' => $noteToken,
        ])->assertSessionHas('bd_status');
        $this->assertSame('nstat@example.com', $note->fresh()->status);
    }

    public function test_v119_quality_masked_edit_preserves_and_product_180(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $longProduct = str_repeat('Mango ', 28).'x'; // 169 chars
        $shipment = \App\Models\Shipment::create([
            'product' => $longProduct, 'product_name' => $longProduct,
            'destination' => 'dest@example.com', 'country' => 'dest@example.com',
            'origin' => 'orig@example.com', 'note' => 'call buyer@example.com',
            'status' => 'planned', 'created_by' => $quality->id]);

        // ETA-only edit: masked blank fields must not clear data,
        // 169-char product must pass validation.
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), [
                'product' => $longProduct, 'destination' => '', 'origin' => '',
                'note' => '', 'status' => 'planned',
                'eta' => now('Asia/Dhaka')->addDays(10)->toDateString(),
                'expected_updated_at' => $shipment->updated_at->toDateTimeString(),
            ])->assertSessionHas('quality_status');
        $fresh = $shipment->fresh();
        $this->assertSame('dest@example.com', $fresh->destination);
        $this->assertSame('orig@example.com', $fresh->origin);
        $this->assertSame('call buyer@example.com', $fresh->note);

        // QC with blank product derives the 169-char product.
        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => '',
            'decision' => 'pass', 'score' => 5,
        ])->assertSessionHas('quality_status');
        $this->assertDatabaseHas('quality_checks', ['product' => $longProduct]);
    }

    public function test_v119_tick_note_ui_save_without_toggle(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);

        $this->actingAs($quality)->get('/quality-export/quality-export-ops')->assertOk()
            ->assertSee('Add note');

        // Note-only submit (no is_done) must not toggle the tick.
        $this->post(route('export.shipments.check', $shipment->id), [
            'kind' => 'document', 'item_key' => 'phytosanitary',
            'note' => 'Certificate office closed today',
        ])->assertSessionHas('quality_status');
        $check = \App\Models\ShipmentCheck::where('shipment_id', $shipment->id)
            ->where('item_key', 'phytosanitary')->firstOrFail();
        $this->assertFalse((bool) $check->is_done);
        $this->assertSame('Certificate office closed today', $check->note);
    }

    public function test_v119_bd_filters_delta_gap_and_range_future(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $category = \App\Models\Category::create(['name' => 'Fruit V119']);
        Product::create(['category_id' => $category->id,
            'name' => 'Mango', 'is_active' => true]);
        Product::create(['category_id' => $category->id,
            'name' => 'gap@example.com', 'is_active' => true]);

        // Malaysia mango enquiry; UK filter e mango gap e thakbe.
        $this->quote(['country' => 'Malaysia', 'product_name' => 'Mango']);
        \App\Models\ContactMessage::create(['name' => 'Msg Buyer',
            'email' => 'msg@example.com', 'country' => 'Malaysia',
            'products' => 'Mango', 'subject' => 'Mango',
            'status' => 'new', 'message' => 'Need mango']);
        $future = $this->quote(['country' => 'Malaysia',
            'product_name' => 'FutureOnly']);
        $future->forceFill(['created_at' => now()->addHours(5)])->save();

        $this->actingAs($bd)->get(
            '/business-development/market?country=United%20Kingdom')
            ->assertOk();
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertContains('Mango', $page->productGap);
        $this->assertContains('Hidden', $page->productGap);

        // Message only + buyer type: message count 0 hobe na.
        $this->get('/business-development/market?source=contact&buyer_type=importer')
            ->assertOk();
        $pageTwo = new \App\Filament\Staff\Pages\BdMarket;
        $pageTwo->mount();
        $cards = collect($pageTwo->cards)->keyBy('label');
        $this->assertSame(1, $cards->first(
            fn ($c) => str_starts_with($c['label'], 'Messages'))['value']);
        $this->assertSame('+1', $cards['vs before']['value']);
    }

    public function test_v119_quality_arrival_overdue_first_and_shipment_note_duplicate(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        \App\Models\Shipment::create(['product' => 'Future ETA',
            'product_name' => 'Future ETA', 'destination' => 'Malaysia',
            'country' => 'Malaysia', 'status' => 'shipped',
            'eta' => now('Asia/Dhaka')->addDays(20)->toDateString(),
            'created_by' => $quality->id]);
        \App\Models\Shipment::create(['product' => 'Arrival overdue',
            'product_name' => 'Arrival overdue', 'destination' => 'Malaysia',
            'country' => 'Malaysia', 'status' => 'shipped',
            'arrival_date' => now('Asia/Dhaka')->subDays(10)->toDateString(),
            'created_by' => $quality->id]);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertSame('Arrival overdue', $page->shipments[0]['product']);

        // Same fields, different note = legit second consignment.
        $payload = ['product' => 'Chilli', 'destination' => 'Malaysia',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString()];
        $this->post(route('export.shipments.store'),
            $payload + ['note' => 'First lot'])->assertSessionHas('quality_status');
        $this->post(route('export.shipments.store'),
            $payload + ['note' => 'Second lot'])->assertSessionHas('quality_status');
        $this->assertSame(2, \App\Models\Shipment::where(
            'product_name', 'Chilli')->count());
    }

    public function test_v120_note_reopen_duplicate_rejected(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $fields = ['type' => 'market', 'title' => 'V120 embassy note',
            'body' => 'Same body', 'country' => 'Malaysia',
            'created_by' => $bd->id];
        BdNote::create([...$fields, 'status' => 'open']);
        $done = BdNote::create([...$fields, 'status' => 'done']);

        // Done note reopen korle duita open duplicate hobe.
        $this->actingAs($bd)->post(route('bd.notes.status', $done->id), [
            'status' => 'open', 'expected_status' => 'done',
        ])->assertSessionHas('bd_error', 'This note is already saved.');
        $this->assertSame('done', $done->fresh()->status);

        // Duplicate na thakle reopen cholbe.
        $unique = BdNote::create(['type' => 'market',
            'title' => 'V120 unique note', 'status' => 'closed',
            'created_by' => $bd->id]);
        $this->post(route('bd.notes.status', $unique->id), [
            'status' => 'open', 'expected_status' => 'closed',
        ])->assertSessionHas('bd_status');
        $this->assertSame('open', $unique->fresh()->status);
    }

    public function test_v120_invisible_optional_text_rejected(): void
    {
        $invisible = "\u{00A0}\u{200B}";
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $om = $this->userWithRole(StaffRole::OperationManager);

        // BD note body invisible hole save na.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'V120 invisible body',
            'body' => $invisible,
        ])->assertSessionHasErrors('body');
        $this->assertSame(0, BdNote::count());

        // Shipment destination invisible hole puronotai thakbe;
        // faka pathale clear ekhono cholbe.
        $shipment = \App\Models\Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'planned', 'created_by' => $quality->id]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id),
            ['destination' => $invisible])
            ->assertSessionHasErrors('destination');
        $this->assertSame('Malaysia', $shipment->fresh()->destination);
        $this->post(route('export.shipments.update', $shipment->id),
            ['destination' => ''])->assertSessionHas('quality_status');
        $this->assertNull($shipment->fresh()->destination);

        // QC grade invisible hole record na.
        $this->post(route('export.quality-checks.store'), [
            'product' => 'Mango', 'decision' => 'pass',
            'grade' => $invisible,
        ])->assertSessionHasErrors('grade');
        $this->assertSame(0, \App\Models\QualityCheck::count());

        // Rework karon invisible hole controller + service duitai na.
        $task = Task::create(['title' => 'V120 rework task',
            'assigned_to' => $quality->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'rework', 'defect_reason' => $invisible,
        ])->assertSessionHasErrors('defect_reason');
        try {
            app(\App\Services\QualityService::class)->review(
                $om, $task, 'rework', null, [], $invisible, null);
            $this->fail('Invisible rework reason must be rejected.');
        } catch (\DomainException $e) {
            $this->assertSame('Rework needs a defect reason or review note.',
                $e->getMessage());
        }
        $this->assertSame(0, \App\Models\QaReview::count());
        $this->assertSame('submitted', $task->fresh()->status);
    }

    public function test_v120_foreign_checklist_id_rejected(): void
    {
        $om = $this->userWithRole(StaffRole::OperationManager);
        // V146: nijer kaj nije QA review kora jabe na —
        // task worker er, review OM er.
        $worker = $this->userWithRole(StaffRole::QualityExport);
        $task = Task::create(['title' => 'V120 checklist task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $item = $task->checklist()->create(['label' => 'Step V120',
            'is_done' => true]);

        // Onno task er id chupchap bad jabe na, review o hobe na.
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved', 'checklist' => [999999 => '1'],
        ])->assertSessionHas('quality_error',
            'Checklist changed. Refresh the page, then review again.');
        $this->assertSame(0, \App\Models\QaReview::count());
        $this->assertSame('submitted', $task->fresh()->status);

        // Nijer id diye review cholbe.
        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved', 'checklist' => [$item->id => '1'],
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, \App\Models\QaReview::count());
    }

    public function test_v120_bd_cards_not_in_filter(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->quote();
        \App\Models\ContactMessage::create(['name' => 'Msg Buyer',
            'email' => 'msg@example.com', 'country' => 'Malaysia',
            'products' => 'Mango', 'subject' => 'Mango',
            'status' => 'new', 'message' => 'Need mango']);

        // Message only: quote card 0 na, not-in-filter.
        $this->actingAs($bd)->get('/business-development/market?source=contact')
            ->assertOk()->assertSee('Quotes · not in filter');
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $cards = collect($page->cards)->keyBy('label');
        $this->assertSame('—', $cards['Quotes · not in filter']['value']);
        $this->assertSame('—', $cards['New · not in filter']['value']);
        $this->assertSame('—', $cards['Quoted/closed · not in filter']['value']);
        $this->assertSame(1, $cards['Messages']['value']);

        // Quote only: message card not-in-filter.
        $this->get('/business-development/market?source=quote')->assertOk();
        $pageTwo = new \App\Filament\Staff\Pages\BdMarket;
        $pageTwo->mount();
        $cardsTwo = collect($pageTwo->cards)->keyBy('label');
        $this->assertSame('—', $cardsTwo['Messages · not in filter']['value']);
        $this->assertSame(1, $cardsTwo['Quotes 90d']['value']);
    }

    public function test_v120_top_path_and_qa_task_title_masked(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $quality = $this->userWithRole(StaffRole::QualityExport);
        PageView::create(['path' => '/quote?email=buyer@example.com',
            'viewed_on' => now('Asia/Dhaka')->toDateString(), 'views' => 5]);

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertDontSee('buyer@example.com');
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertStringNotContainsString('buyer@example.com',
            $page->topPaths[0]['label']);
        $this->assertStringContainsString('Hidden', $page->topPaths[0]['label']);

        $task = Task::create(['title' => 'Call buyer@example.com now',
            'assigned_to' => $quality->id, 'assigned_by' => $quality->id,
            'status' => 'approved', 'priority' => 'normal']);
        \App\Models\QaReview::create(['task_id' => $task->id,
            'reviewer_id' => $quality->id, 'decision' => 'approved',
            'score' => 5]);
        $this->actingAs($quality)->get('/quality-export/quality-export-ops')
            ->assertOk()->assertDontSee('buyer@example.com');
        $qualityPage = new \App\Filament\Staff\Pages\QualityExportOps;
        $qualityPage->mount();
        $this->assertStringNotContainsString('buyer@example.com',
            $qualityPage->qa[0]['task']);
        $this->assertStringContainsString('Hidden', $qualityPage->qa[0]['task']);
    }

    public function test_v120_note_partner_aba_stale_rejected(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $note = BdNote::create(['type' => 'market', 'title' => 'V120 ABA note',
            'status' => 'open', 'created_by' => $bd->id]);
        $noteStamp = $note->updated_at->toDateTimeString();
        // ABA: open -> done -> open, stamp bodle geche.
        $note->forceFill(['status' => 'done',
            'updated_at' => $note->updated_at->copy()->addMinute()])->save();
        $note->forceFill(['status' => 'open',
            'updated_at' => $note->updated_at->copy()->addMinute()])->save();

        $this->actingAs($bd)->post(route('bd.notes.status', $note->id), [
            'status' => 'planned', 'expected_status' => 'open',
            'expected_updated_at' => $noteStamp,
        ])->assertSessionHas('bd_error',
            'Changed in another tab. Refresh the page.');
        $this->assertSame('open', $note->fresh()->status);

        $partner = BdPartner::create(['name' => 'V120 ABA partner',
            'country' => 'Malaysia', 'status' => 'lead',
            'created_by' => $bd->id]);
        $partnerStamp = $partner->updated_at->toDateTimeString();
        $partner->forceFill(['status' => 'talking',
            'updated_at' => $partner->updated_at->copy()->addMinute()])->save();
        $partner->forceFill(['status' => 'lead',
            'updated_at' => $partner->updated_at->copy()->addMinute()])->save();

        $this->post(route('bd.partners.status', $partner->id), [
            'status' => 'active', 'expected_status' => 'lead',
            'expected_updated_at' => $partnerStamp,
        ])->assertSessionHas('bd_error',
            'Changed in another tab. Refresh the page.');
        $this->assertSame('lead', $partner->fresh()->status);

        // Stamp na pathale purono form ager motoi cholbe.
        $this->post(route('bd.notes.status', $note->id), [
            'status' => 'planned', 'expected_status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->assertSame('planned', $note->fresh()->status);
    }

    public function test_v120_top_countries_showing_note(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        foreach (range(1, 11) as $i) {
            $this->quote(['country' => 'Country'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        }

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()->assertSee('Showing 10 of 11 countries.');
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertCount(10, $page->byCountry);
        $this->assertSame(11, $page->byCountryTotal);
    }

    public function test_v120_cancelled_only_tasks_chart_demo(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        Task::create(['title' => 'V120 cancelled task',
            'assigned_to' => $quality->id, 'assigned_by' => $quality->id,
            'status' => 'cancelled', 'priority' => 'normal']);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        // Sudhu cancelled thakle all-zero real chart na, Demo.
        $this->assertTrue($page->charts['tasks']['demo']);
    }

    public function test_v121_quality_review_checklist_and_contact_guard(): void
    {
        $om = $this->userWithRole(StaffRole::OperationManager);
        // V146: self-review bondho — worker er task OM review.
        $worker = $this->userWithRole(StaffRole::QualityExport);
        $task = Task::create(['title' => 'V121 review task',
            'assigned_to' => $worker->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $item = $task->checklist()->create(['label' => 'Step V121',
            'is_done' => true]);

        // Label/email key checklist e save hobe na.
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved',
            'checklist' => ['buyer@example.com' => '1'],
        ])->assertSessionHas('quality_error');
        // Tick value 0/1 chara onno kichu na.
        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved', 'checklist' => [$item->id => 'yes'],
        ])->assertSessionHasErrors();
        // Defect/note e phone-email na.
        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'rework',
            'defect_reason' => 'Call +880 1712 345678',
        ])->assertSessionHas('quality_error');
        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved', 'note' => 'mail buyer@example.com',
        ])->assertSessionHas('quality_error');
        $this->assertSame(0, \App\Models\QaReview::count());
        $this->assertSame('submitted', $task->fresh()->status);

        // Nijer item id + 0/1 diye review cholbe.
        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved', 'checklist' => [$item->id => '1'],
            'note' => 'Packing clean',
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, \App\Models\QaReview::count());
    }

    public function test_v121_tick_note_form_keeps_current_tick(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);
        \App\Models\ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true,
            'done_by' => $quality->id, 'done_at' => now()]);

        // Note form e is_done thakbe na (sudhu tick button e) —
        // stale page er purono tick note save e ferot asto.
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/quality-export-ops.blade.php'));
        $this->assertSame(2, substr_count($blade, 'name="is_done"'));

        // Note-only save e done tick done-i thakbe.
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => 'Grade A lot',
            ])->assertSessionHas('quality_status');
        $check = \App\Models\ShipmentCheck::where(
            'shipment_id', $shipment->id)->firstOrFail();
        $this->assertTrue((bool) $check->is_done);
        $this->assertSame('Grade A lot', $check->note);
    }

    public function test_v121_hold_release_aba_stamp_rejected(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'V121 ABA mango', 'product_name' => 'V121 ABA mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);
        $stamp = $shipment->updated_at->toDateTimeString();
        // ABA: packing -> held -> packing, stamp bodle geche.
        $shipment->forceFill(['status' => 'held',
            'updated_at' => $shipment->updated_at->copy()->addMinute()])->save();
        $shipment->forceFill(['status' => 'packing',
            'updated_at' => $shipment->updated_at->copy()->addMinute()])->save();

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->toggleHold($shipment->id, 'packing', $stamp);
        $this->assertSame('packing', $shipment->fresh()->status);
        $this->assertSame('Changed in another tab. Refresh the page.',
            session('quality_error'));

        // Fresh stamp diye hold cholbe.
        $page->toggleHold($shipment->id, 'packing',
            $shipment->fresh()->updated_at->toDateTimeString());
        $this->assertSame('held', $shipment->fresh()->status);
    }

    public function test_v121_unknown_decisions_hidden_legacy_chart_other(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        \App\Models\QualityCheck::create(['product' => 'Mango',
            'decision' => 'secret-decision', 'checked_by' => $quality->id]);
        $task = Task::create(['title' => 'V121 legacy task',
            'assigned_to' => $quality->id, 'assigned_by' => $quality->id,
            'status' => 'legacy_status', 'priority' => 'normal']);
        \App\Models\QaReview::create(['task_id' => $task->id,
            'reviewer_id' => $quality->id, 'decision' => 'secret-qa',
            'score' => 4]);

        $this->actingAs($quality)->get('/quality-export/quality-export-ops')
            ->assertOk()->assertDontSee('secret-decision')
            ->assertDontSee('secret-qa');
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertSame('Hidden', $page->qualityChecks[0]['decision']);
        $this->assertSame('Hidden', $page->qa[0]['decision']);
        // Legacy QA/task chart e Other row, demo na, jog mile.
        $qaRows = collect($page->charts['qa']['rows'])->keyBy('label');
        $this->assertSame(1, $qaRows['Other']['total']);
        $this->assertFalse($page->charts['qa']['demo']);
        $taskRows = collect($page->charts['tasks']['rows'])->keyBy('label');
        $this->assertSame(1, $taskRows['Other']['total']);
        $this->assertFalse($page->charts['tasks']['demo']);
    }

    public function test_v121_bd_shipment_route_order(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $mk = fn (array $extra) => \App\Models\Shipment::create([
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'created_by' => $bd->id, ...$extra]);
        $mk(['product' => 'Delivered old', 'product_name' => 'Delivered old',
            'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->subDays(30)->toDateString()]);
        $mk(['product' => 'Eta far', 'product_name' => 'Eta far',
            'eta' => now('Asia/Dhaka')->addDays(10)->toDateString()]);
        $mk(['product' => 'No date', 'product_name' => 'No date']);
        $mk(['product' => 'Arrival near', 'product_name' => 'Arrival near',
            'arrival_date' => now('Asia/Dhaka')->addDays(2)->toDateString()]);
        $mk(['product' => 'Eta near', 'product_name' => 'Eta near',
            'eta' => now('Asia/Dhaka')->addDays(1)->toDateString()]);

        $this->actingAs($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertSame(
            ['Eta near', 'Arrival near', 'Eta far', 'No date', 'Delivered old'],
            array_column($page->shipments, 'product'));
    }

    public function test_v121_bd_csv_filename_range_and_filters(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $from = now('Asia/Dhaka')->subDays(20)->toDateString();
        $to = now('Asia/Dhaka')->subDays(1)->toDateString();

        // Valid range + filter name e asbe.
        $this->actingAs($bd)->get('/business-development/market?from='.$from
            .'&to='.$to.'&source=quote&buyer_type=importer'
            .'&country=United%20Kingdom')
            ->assertOk()->assertSee('desh-maya-market-latest0-'.$from
                .'-to-'.$to.'-united-kingdom-quote-importer.csv');

        // Invalid (reversed) range: data days window er, name o tai.
        $this->get('/business-development/market?from='.$to.'&to='.$from)
            ->assertOk()->assertSee('desh-maya-market-latest0-90d.csv'); // V182 asol count
    }

    public function test_v121_top_destinations_other_and_hidden_bucket(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        foreach (['United Kingdom', 'Malaysia', 'Saudi Arabia',
            'Singapore', 'Qatar', 'Oman'] as $country) {
            \App\Models\Shipment::create(['product' => 'Mango',
                'product_name' => 'Mango', 'destination' => $country,
                'country' => $country, 'status' => 'packing',
                'created_by' => $quality->id]);
        }
        foreach (['buyer1@example.com', 'buyer2@example.com'] as $hidden) {
            \App\Models\Shipment::create(['product' => 'Mango',
                'product_name' => 'Mango', 'destination' => $hidden,
                'country' => $hidden, 'status' => 'packing',
                'created_by' => $quality->id]);
        }

        $this->actingAs($quality)->get('/quality-export/quality-export-ops')
            ->assertOk()->assertSee('Showing 8 of 8 shipments')
            ->assertDontSee('buyer1@example.com');
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $rows = collect($page->charts['destinations']['rows']);
        // Masked duita ek Hidden bucket (2), baki top-5 er baire Other (2).
        $this->assertSame(1, $rows->where('label', 'Hidden')->count());
        $this->assertSame(2, $rows->firstWhere('label', 'Hidden')['total']);
        $this->assertSame(2, $rows->firstWhere('label', 'Other')['total']);
        $this->assertSame(8, $rows->sum('total'));
        $this->assertSame(8, $page->charts['destinations']['total']);
        $this->assertFalse($page->charts['destinations']['demo']);
    }

    public function test_v122_legacy_target_month_unknown_note_and_overdue(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        \App\Models\BdTarget::create(['country' => 'United Kingdom',
            'month' => 'garbage', 'target_enquiries' => 5,
            'created_by' => $bd->id]);
        BdNote::create(['type' => 'buyer@example.com', 'title' => 'Fair visit',
            'status' => 'open', 'created_by' => $bd->id,
            'event_date' => now('Asia/Dhaka')->addDay()->toDateString()]);
        BdNote::create(['type' => 'sample', 'title' => 'Sample return',
            'status' => 'sent', 'created_by' => $bd->id,
            'event_date' => now('Asia/Dhaka')->subDay()->toDateString()]);

        $this->actingAs($bd)->get('/business-development/market')->assertOk()
            ->assertDontSee('garbage')
            ->assertDontSee('buyer@example.com')
            ->assertSee('Note: Fair visit')
            ->assertSee('Invalid month')
            ->assertSee('overdue');

        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertSame('Invalid month', $page->targets[0]['month']);
        $this->assertSame(0, $page->targets[0]['actual']);
        $this->assertArrayHasKey('_other', $page->notesByType);
        $this->assertTrue($page->notesByType['sample'][0]['overdue']);
        $overdueRow = collect($page->calendar)->firstWhere('overdue', true);
        $this->assertNotNull($overdueRow);
        $this->assertStringContainsString('Sample return', $overdueRow['label']);
    }

    public function test_v122_planned_shipment_past_eta_rejected(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();

        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Past Mango', 'destination' => 'Malaysia',
            'status' => 'planned', 'eta' => $yesterday,
        ])->assertSessionHasErrors('eta');
        $this->assertDatabaseMissing('shipments',
            ['product_name' => 'Past Mango']);

        // Shipped + past ETA legit (overdue cholche).
        $this->post(route('export.shipments.store'), [
            'product' => 'Shipped Mango', 'destination' => 'Malaysia',
            'status' => 'shipped', 'eta' => $yesterday,
            'departure_date' => $yesterday, // V168
        ])->assertSessionHas('quality_status');
        $this->assertDatabaseHas('shipments',
            ['product_name' => 'Shipped Mango']);
    }

    public function test_v122_legacy_score_clamped_in_lists_and_average(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        \App\Models\QualityCheck::create(['product' => 'Legacy QC',
            'decision' => 'pass', 'score' => 99,
            'checked_by' => $quality->id]);
        $task = Task::create(['title' => 'Legacy QA task',
            'assigned_to' => $quality->id, 'assigned_by' => $quality->id,
            'status' => 'approved', 'priority' => 'normal']);
        \App\Models\QaReview::create(['task_id' => $task->id,
            'reviewer_id' => $quality->id, 'decision' => 'approved',
            'score' => 99]);

        $this->actingAs($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertNull($page->qualityChecks[0]['score']);
        $this->assertNull($page->qa[0]['score']);
        $this->assertNull($page->charts['qa']['avg_score']);
        $this->get('/quality-export/quality-export-ops')->assertOk()->assertDontSee('99/5');
    }

    public function test_v122_shipment_duplicate_across_status(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $eta = now('Asia/Dhaka')->addDays(5)->toDateString();
        \App\Models\Shipment::create(['product_name' => 'Lot Mango',
            'destination' => 'Malaysia', 'status' => 'packing',
            'eta' => $eta, 'note' => 'Lot 1', 'created_by' => $quality->id]);

        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Lot Mango', 'destination' => 'Malaysia',
            'status' => 'planned', 'eta' => $eta, 'note' => 'Lot 1',
        ])->assertSessionHas('quality_error');
        $this->assertSame(1, \App\Models\Shipment::count());
    }

    public function test_v122_bd_task_duplicate_across_actors(): void
    {
        $bdOne = $this->userWithRole(StaffRole::BusinessDevelopment);
        $bdTwo = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $due = now('Asia/Dhaka')->addDay()->toDateString();

        $this->actingAs($bdOne)->post(route('bd.tasks.store'), [
            'title' => 'Call fair organiser', 'assigned_to' => $sales->id,
            'due_at' => $due,
        ])->assertSessionHas('bd_status');
        $this->actingAs($bdTwo)->post(route('bd.tasks.store'), [
            'title' => 'Call fair organiser', 'assigned_to' => $sales->id,
            'due_at' => $due,
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, Task::where('title', 'Call fair organiser')->count());
    }

    public function test_v122_tick_note_stale_guard(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Note Mango', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);
        $check = \App\Models\ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false, 'note' => 'old note']);
        $freshStamp = $check->updated_at->toDateTimeString();

        // Stale stamp + alada note = badha, note bodlabe na.
        $this->actingAs($quality)
            ->post("/export/shipments/{$shipment->id}/check", [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => 'stale overwrite',
                'expected_updated_at' => '2020-01-01 00:00:00',
            ])->assertSessionHas('quality_error');
        $this->assertSame('old note', $check->fresh()->note);

        // Fresh stamp hole save hobe.
        $this->post("/export/shipments/{$shipment->id}/check", [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => 'new note', 'expected_updated_at' => $freshStamp,
        ])->assertSessionHas('quality_status');
        $this->assertSame('new note', $check->fresh()->note);
    }

    public function test_v122_inactive_assignee_country_chip_and_eta_label(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $inactive = $this->userWithRole(StaffRole::SalesManager);
        $inactive->forceFill(['is_active' => false])->save();
        $this->quote(['assigned_to' => $inactive->id,
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString()]);
        \App\Models\Shipment::create(['product_name' => 'Eta Mango',
            'destination' => 'Malaysia', 'status' => 'in_transit',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
            'created_by' => $bd->id]);

        $this->actingAs($bd)->get('/business-development/market')->assertOk()
            ->assertSee('owner changed — reassign here')
            ->assertSee('In Transit')
            ->assertDontSee('In_transit')
            ->assertDontSee('Country filter:');
        $this->get('/business-development/market?country=Malaysia')
            ->assertOk()->assertSee('Country filter: Malaysia');

        // Unfiltered page: follow-ups follow the country filter
        // (V115), ar quote ta United Kingdom er.
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market'));
        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertTrue($page->followUps[0]['assignee_inactive']);
        $this->assertTrue($page->shipments[0]['arrival_is_eta']);
        $this->assertSame('In Transit', $page->shipments[0]['status_label']);
    }

    public function test_v122_delete_audit_snapshots(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $partner = BdPartner::create(['name' => 'Snapshot Partner',
            'country' => 'Malaysia', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $bd->id]);
        $target = \App\Models\BdTarget::create(['country' => 'Malaysia',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 7, 'created_by' => $bd->id]);
        $note = BdNote::create(['type' => 'fair', 'title' => 'Snapshot note',
            'country' => 'Malaysia', 'status' => 'planned',
            'created_by' => $bd->id]);

        $this->actingAs($bd)->post(route('bd.partners.delete', $partner->id))
            ->assertSessionHas('bd_status');
        $this->post(route('bd.targets.delete', $target->id))
            ->assertSessionHas('bd_status');
        $this->post(route('bd.notes.delete', $note->id))
            ->assertSessionHas('bd_status');

        $partnerAudit = \App\Models\AuditLog::where(
            'action', 'bd.partner_deleted')->latest('id')->firstOrFail();
        $this->assertSame('Snapshot Partner', $partnerAudit->before['name']);
        $targetAudit = \App\Models\AuditLog::where(
            'action', 'bd.target_deleted')->latest('id')->firstOrFail();
        $this->assertSame(7, $targetAudit->before['target_enquiries']);
        $noteAudit = \App\Models\AuditLog::where(
            'action', 'bd.note_deleted')->latest('id')->firstOrFail();
        $this->assertSame('Snapshot note', $noteAudit->before['title']);
    }

    public function test_v122_home_me_hero_and_checklist_sr_text(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $bd->forceFill(['name' => 'Bd Hero V122'])->save();
        $task = Task::create(['title' => 'Submitted V122 task',
            'assigned_to' => $bd->id, 'assigned_by' => $bd->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $task->forceFill(['progress_percent' => 150])->save();
        \App\Models\TaskChecklist::create(['task_id' => $task->id,
            'label' => 'Pack list', 'is_done' => true]);

        $this->actingAs($bd)->get('/business-development')->assertOk()
            ->assertSee('Bd Hero V122')
            ->assertSee('(done)')
            ->assertSee('Progress 100%')
            ->assertDontSee('150%');
    }

    public function test_v123_contact_guard_symbol_separator_phone(): void
    {
        // V123: emoji/symbol separator phone pass kore jeto.
        foreach ([
            '01712😀345678',
            '01712×345678',
            '01712−345678',
            '01712§345678',
            '01712…345678',
            '+880×1712×345678',
        ] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        $this->assertSame('Hidden',
            \App\Support\ContactGuard::mask('01712×345678'));
        $this->assertSame('Call Hidden soon',
            \App\Support\ContactGuard::maskText('Call 01712😀345678 soon'));

        // Dimension/price/date ager motoi pass.
        foreach ([
            '1200×800×600',
            'Carton 1200 × 800 × 600 mm',
            '1200x800x600',
            'Mango 120, 130, 140, 150',
            '1250, 1300, 1400',
            '1,250,000,000 BDT',
            'London expo 2026-12-29',
            'Season 2026-2027 plan',
        ] as $ok) {
            $this->assertFalse(\App\Support\ContactGuard::contains($ok), $ok);
        }
    }

    public function test_v123_inactive_user_cannot_access_bd_quality_pages(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        \Illuminate\Support\Facades\Auth::login($quality);
        $this->assertTrue(\App\Filament\Staff\Pages\QualityExportOps::canAccess());
        // Null is_active = active (canAccessPanel er motoi).
        $quality->is_active = null;
        $this->assertTrue(\App\Filament\Staff\Pages\QualityExportOps::canAccess());
        $quality->forceFill(['is_active' => false])->save();
        $this->assertFalse(\App\Filament\Staff\Pages\QualityExportOps::canAccess());

        \Illuminate\Support\Facades\Auth::login($bd);
        $this->assertTrue(\App\Filament\Staff\Pages\BdMarket::canAccess());
        $bd->forceFill(['is_active' => false])->save();
        $this->assertFalse(\App\Filament\Staff\Pages\BdMarket::canAccess());
    }

    public function test_v123_shipment_edit_duplicate_key_status_note(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);

        // Legacy identical pair: status-only edit cholbe
        // (status duplicate key te nai).
        $pair = ['product' => 'Pair Mango', 'product_name' => 'Pair Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing', 'note' => 'Lot A'];
        $first = \App\Models\Shipment::create($pair);
        \App\Models\Shipment::create($pair);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $first->id), [
                'product' => 'Pair Mango', 'destination' => 'Malaysia',
                'status' => 'shipped', 'note' => 'Lot A',
                'departure_date' => now('Asia/Dhaka')->toDateString(),
            ])->assertSessionHas('quality_status', 'Shipment updated.');
        $this->assertSame('shipped', $first->fresh()->status);

        // Note bodle onno row er hubhu duplicate banano badha
        // (note duplicate key te ache).
        $notePair = ['product' => 'Note Chilli',
            'product_name' => 'Note Chilli',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'status' => 'packing'];
        $noteFirst = \App\Models\Shipment::create($notePair + ['note' => 'First']);
        \App\Models\Shipment::create($notePair + ['note' => 'Second']);
        $this->post(route('export.shipments.update', $noteFirst->id), [
            'product' => 'Note Chilli', 'destination' => 'Malaysia',
            'status' => 'packing', 'note' => 'Second',
        ])->assertSessionHas('quality_error');
        $this->assertSame('First', $noteFirst->fresh()->note);
    }

    public function test_v123_tick_note_empty_stamp_stale_guard(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Empty Stamp Mango',
            'destination' => 'Malaysia', 'status' => 'packing',
            'created_by' => $quality->id]);
        $check = \App\Models\ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false,
            'note' => 'fresh note']);

        // Row na thaka page er faka stamp: onner note
        // overwrite hobe na.
        $this->actingAs($quality)
            ->post("/export/shipments/{$shipment->id}/check", [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => 'stale overwrite', 'expected_updated_at' => '',
            ])->assertSessionHas('quality_error');
        $this->assertSame('fresh note', $check->fresh()->note);

        // Ek-i note re-save idempotent — badha na.
        $this->post("/export/shipments/{$shipment->id}/check", [
            'kind' => 'step', 'item_key' => 'grading',
            'note' => 'fresh note', 'expected_updated_at' => '',
        ])->assertSessionHas('quality_status');

        // Row ekhono nai emon step e faka stamp e save cholbe.
        $this->post("/export/shipments/{$shipment->id}/check", [
            'kind' => 'step', 'item_key' => 'packing',
            'note' => 'first note', 'expected_updated_at' => '',
        ])->assertSessionHas('quality_status');
        $this->assertDatabaseHas('shipment_checks', [
            'shipment_id' => $shipment->id, 'item_key' => 'packing',
            'note' => 'first note']);
    }

    public function test_v123_quality_check_duplicate_across_users(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $om = $this->userWithRole(StaffRole::OperationManager);
        $payload = ['product' => 'Cross Mango', 'decision' => 'pass',
            'score' => 4, 'grade' => 'A', 'note' => 'Clean lot'];

        $this->actingAs($quality)
            ->post(route('export.quality-checks.store'), $payload)
            ->assertSessionHas('quality_status');
        // Onno jon hubhu ek-i check dile duplicate.
        $this->actingAs($om)
            ->post(route('export.quality-checks.store'), $payload)
            ->assertSessionHas('quality_error');
        $this->assertSame(1, \App\Models\QualityCheck::count());

        // Note alada hole notun check cholbe.
        $this->post(route('export.quality-checks.store'),
            [...$payload, 'note' => 'Second look'])
            ->assertSessionHas('quality_status');
        $this->assertSame(2, \App\Models\QualityCheck::count());
    }

    public function test_v123_terminal_status_create_duplicate(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);

        // Done note double submit: ditiyo ta duplicate.
        $note = ['type' => 'fair', 'title' => 'Done fair',
            'country' => 'Malaysia', 'status' => 'done'];
        $this->actingAs($bd)->post(route('bd.notes.store'), $note)
            ->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'), $note)
            ->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());
        // Open create terminal er pore cholbe (V112).
        $this->post(route('bd.notes.store'), [...$note, 'status' => 'open'])
            ->assertSessionHas('bd_status');
        $this->assertSame(2, BdNote::count());

        // Closed partner double submit: ditiyo ta duplicate.
        $partner = ['name' => 'Closed Partner', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'closed'];
        $this->post(route('bd.partners.store'), $partner)
            ->assertSessionHas('bd_status');
        $this->post(route('bd.partners.store'), $partner)
            ->assertSessionHas('bd_error');
        $this->assertSame(1, BdPartner::count());
        // Open create closed er pore cholbe (V102).
        $this->post(route('bd.partners.store'), [...$partner, 'status' => 'lead'])
            ->assertSessionHas('bd_status');
        $this->assertSame(2, BdPartner::count());
    }

    public function test_v123_held_past_eta_and_planned_past_departure(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $future = now('Asia/Dhaka')->addDays(5)->toDateString();

        // Held create e past ETA badha.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Held Mango', 'destination' => 'Malaysia',
            'status' => 'held', 'eta' => $yesterday,
        ])->assertSessionHasErrors('eta');
        $this->assertDatabaseMissing('shipments',
            ['product_name' => 'Held Mango']);

        // Planned create e past departure badha.
        $this->post(route('export.shipments.store'), [
            'product' => 'Depart Mango', 'destination' => 'Malaysia',
            'status' => 'planned', 'departure_date' => $yesterday,
        ])->assertSessionHasErrors('departure_date');
        $this->assertDatabaseMissing('shipments',
            ['product_name' => 'Depart Mango']);

        // Edit e departure past e bodlano badha.
        $planned = \App\Models\Shipment::create([
            'product_name' => 'Edit Depart Mango',
            'destination' => 'Malaysia', 'status' => 'planned',
            'departure_date' => $future, 'created_by' => $quality->id]);
        $this->post(route('export.shipments.update', $planned->id), [
            'product' => 'Edit Depart Mango', 'destination' => 'Malaysia',
            'status' => 'planned', 'departure_date' => $yesterday,
        ])->assertSessionHasErrors('departure_date');
        $this->assertSame($future,
            $planned->fresh()->departure_date->format('Y-m-d'));

        // Held edit e ETA past e bodlano badha.
        $held = \App\Models\Shipment::create([
            'product_name' => 'Edit Held Mango',
            'destination' => 'Malaysia', 'status' => 'held',
            'eta' => $future, 'created_by' => $quality->id]);
        $this->post(route('export.shipments.update', $held->id), [
            'product' => 'Edit Held Mango', 'destination' => 'Malaysia',
            'status' => 'held', 'eta' => $yesterday,
        ])->assertSessionHasErrors('eta');
        $this->assertSame($future, $held->fresh()->eta->format('Y-m-d'));

        // Legacy past date unchanged rekhe note edit cholbe.
        $legacy = \App\Models\Shipment::create([
            'product_name' => 'Legacy Date Mango',
            'destination' => 'Malaysia', 'status' => 'planned',
            'departure_date' => $yesterday, 'eta' => $yesterday,
            'note' => 'Old', 'created_by' => $quality->id]);
        $this->post(route('export.shipments.update', $legacy->id), [
            'product' => 'Legacy Date Mango', 'destination' => 'Malaysia',
            'status' => 'planned', 'note' => 'New note',
        ])->assertSessionHas('quality_status', 'Shipment updated.');
        $this->assertSame('New note', $legacy->fresh()->note);
    }

    public function test_v124_bd_other_note_bucket_not_a_create_option(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        BdNote::create(['type' => 'legacy_type', 'title' => 'Legacy fair',
            'status' => 'open', 'created_by' => $bd->id,
            'event_date' => now('Asia/Dhaka')->addDay()->toDateString()]);
        // Empty legacy status: blank selected option, Update dead chilo.
        \App\Models\BdPartner::create(['name' => 'No Status Partner',
            'country' => 'Malaysia', 'status' => '', 'created_by' => $bd->id]);
        BdNote::create(['type' => 'market', 'title' => 'No status note',
            'status' => '', 'created_by' => $bd->id]);

        $this->actingAs($bd)->get('/business-development/market')->assertOk()
            // _other bucket section thakbe, create select e na.
            ->assertSee('Other note')
            ->assertDontSee('value="_other"', false)
            ->assertSee('No status — pick one')
            ->assertSee('id="dm-bd-note-type"', false)
            // Target month picker controller bound er baire jabe na.
            ->assertSee('min="'.now('Asia/Dhaka')->startOfMonth()
                ->subMonth()->format('Y-m').'"', false)
            ->assertSee('max="'.now('Asia/Dhaka')->startOfMonth()
                ->addMonths(12)->format('Y-m').'"', false);
    }

    public function test_v124_bd_calendar_upcoming_not_hidden_by_overdue(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        for ($i = 1; $i <= 10; $i++) {
            BdNote::create(['type' => 'fair', 'title' => 'Old fair '.$i,
                'status' => 'planned', 'created_by' => $bd->id,
                'event_date' => now('Asia/Dhaka')->subDays($i)->toDateString()]);
        }
        BdNote::create(['type' => 'fair', 'title' => 'Tomorrow fair',
            'status' => 'planned', 'created_by' => $bd->id,
            'event_date' => now('Asia/Dhaka')->addDay()->toDateString()]);

        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $labels = collect($page->calendar)->pluck('label')->implode(' | ');
        $this->assertSame(11, $page->calendarTotal);
        $this->assertCount(10, $page->calendar);
        $this->assertStringContainsString('Tomorrow fair', $labels);
        $this->assertStringContainsString('Old fair', $labels);
    }

    public function test_v124_bd_payslip_month_and_season_months_clean(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $run = PayrollRun::create(['month' => 'garbage',
            'status' => 'released']);
        Payslip::create(['payroll_run_id' => $run->id, 'user_id' => $bd->id,
            'net' => 1000, 'status' => 'released']);
        Product::factory()->create(['name' => 'Season Mango',
            'season_months' => [12, 1, 12, 6, 13]]);

        $this->actingAs($bd)->get('/business-development/market')->assertOk()
            ->assertDontSee('garbage')
            ->assertSee('Invalid month')
            ->assertSee('Jan, Jun, Dec');
    }

    public function test_v124_quality_arrival_label_and_tick_duplicate_latest(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Arrival Mango', 'destination' => 'Malaysia',
            'status' => 'shipped', 'created_by' => $quality->id,
            'arrival_date' => now('Asia/Dhaka')->addDays(3)->toDateString()]);
        // Legacy duplicate tick: purono done, notun not-done.
        // Unique index thakle duplicate row hotei pare na, tai
        // legacy (index chara) table simulate koro.
        \Illuminate\Support\Facades\Schema::table('shipment_checks',
            fn ($table) => $table->dropUnique(
                ['shipment_id', 'kind', 'item_key']));
        $old = \App\Models\ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => true]);
        $old->forceFill(['updated_at' => now()->subDay()])->saveQuietly();
        \App\Models\ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => 'grading', 'is_done' => false]);

        \Illuminate\Support\Facades\Auth::login($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertSame('Arrival', $page->shipments[0]['eta_label']);
        $grading = collect($page->shipments[0]['steps'])
            ->firstWhere('key', 'grading');
        $this->assertFalse($grading['done']);
        $this->assertSame(0, $page->shipments[0]['steps_percent']);
        $this->assertSame(0, $page->exportProgress['steps_percent']);

        $this->actingAs($quality)->get('/quality-export/quality-export-ops')
            ->assertOk()->assertSee('Arrival '
                .now('Asia/Dhaka')->addDays(3)->format('d M Y'));
    }

    public function test_v124_quality_tick_note_old_input_restored(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Tick Mango', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);

        $this->actingAs($quality)->withSession(['_old_input' => [
            '_form' => 'tick-note-'.$shipment->id.'-step-grading',
            'note' => 'Typed tick note', 'expected_updated_at' => '',
        ]])->get('/quality-export/quality-export-ops')->assertOk()
            ->assertSee('value="Typed tick note"', false);
    }

    public function test_v125_word_phone_and_ideographic_email_blocked(): void
    {
        $this->assertTrue(\App\Support\ContactGuard::contains('01712 call 345678'));
        $this->assertTrue(\App\Support\ContactGuard::contains('john@gmail。com'));
        $this->assertFalse(\App\Support\ContactGuard::contains('Mango 120, 130, 140, 150'));
        $this->assertFalse(\App\Support\ContactGuard::contains('500 kg, 2026 season'));
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Buyer note',
            'body' => 'Call 01712 call 345678', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertDatabaseCount('bd_notes', 0);
        // Punctuation-only partner name o na.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => '---', 'country' => 'United Kingdom',
        ])->assertSessionHasErrors('name');
    }

    public function test_v125_double_delete_redirects_not_404(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Delete me V125', 'status' => 'open',
        ])->assertSessionHas('bd_status');
        $note = BdNote::firstOrFail();
        $this->actingAs($bd)->post(route('bd.notes.delete', $note->id))
            ->assertSessionHas('bd_status');
        $this->actingAs($bd)->post(route('bd.notes.delete', $note->id))
            ->assertRedirect()->assertSessionHas('bd_status', 'Already deleted.');
    }

    public function test_v125_tick_stale_stamp_and_future_quality_hidden(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Tick V125', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'is_done' => 1, 'expected_updated_at' => '',
            ])->assertSessionHas('quality_status');
        $check = \App\Models\ShipmentCheck::firstOrFail();
        $stamp = $check->updated_at->toDateTimeString();
        // Stale page (faka stamp) reopen korte parbe na.
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'is_done' => 0, 'expected_updated_at' => '',
            ])->assertSessionHas('quality_error');
        $this->assertTrue((bool) $check->fresh()->is_done);
        // Thik stamp e reopen cholbe.
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'is_done' => 0, 'expected_updated_at' => $stamp,
            ])->assertSessionHas('quality_status');
        $this->assertFalse((bool) $check->fresh()->is_done);

        $future = \App\Models\Shipment::create([
            'product_name' => 'Future V125', 'destination' => 'Malaysia',
            'status' => 'packing', 'created_by' => $quality->id]);
        $future->forceFill(['created_at' => now()->addDay()])->saveQuietly();
        \Illuminate\Support\Facades\Auth::login($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertSame(1, $page->shipmentsTotal);
        $this->assertCount(1, $page->shipments);
    }


    public function test_v126_delivered_shipment_locked_and_future_write_blocked(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Mango V126', 'destination' => 'UK',
            'status' => 'delivered', 'created_by' => $quality->id]);
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), [
                'product' => 'Renamed', 'destination' => 'UK',
                'status' => 'delivered',
            ])->assertSessionHas('quality_error');
        $this->assertSame('Mango V126', $shipment->fresh()->product_name);

        $future = \App\Models\Shipment::create([
            'product_name' => 'Future V126', 'destination' => 'UK',
            'status' => 'packing', 'created_by' => $quality->id]);
        $future->forceFill(['created_at' => now()->addDay()])->saveQuietly();
        $this->actingAs($quality)->post(
            route('export.shipments.update', $future->id), [
                'product' => 'Changed', 'destination' => 'UK',
                'status' => 'packing',
            ])->assertSessionHas('quality_error');
        $this->assertSame('Future V126', $future->fresh()->product_name);
    }


    public function test_v127_quality_page_loads_and_legacy_tick_and_held_departure(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Mango V127', 'destination' => 'UK',
            'status' => 'packing', 'created_by' => $quality->id]);
        // V126 crash: buildCharts undefined $notFuture.
        \Illuminate\Support\Facades\Auth::login($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertNotEmpty($page->charts);

        $check = \App\Models\ShipmentCheck::create([
            'shipment_id' => $shipment->id, 'kind' => 'step',
            'item_key' => array_key_first(\App\Models\Shipment::STEPS),
            'is_done' => false]);
        $check->forceFill(['created_at' => null, 'updated_at' => null])
            ->saveQuietly();
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => $check->item_key,
                'is_done' => 1, 'expected_updated_at' => '',
            ])->assertSessionMissing('quality_error');
        $this->assertTrue((bool) $check->fresh()->is_done);

        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Held Mango', 'destination' => 'UK',
            'status' => 'held',
            'departure_date' => now('Asia/Dhaka')->subDay()->toDateString(),
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
        ])->assertSessionHasErrors('departure_date');
    }


    public function test_v128_future_task_delete_snapshot_and_delivered_qc(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $om = $this->userWithRole(StaffRole::OperationManager);

        // Future created_at task Quality pulse/queue/review e na.
        $task = Task::create(['title' => 'Future QA V128',
            'assigned_to' => $quality->id, 'assigned_by' => $om->id,
            'status' => 'submitted', 'priority' => 'normal']);
        $task->forceFill(['created_at' => now()->addDay()])->saveQuietly();
        \Illuminate\Support\Facades\Auth::login($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertSame(0, $page->pulse['qa_waiting']);
        $this->assertSame(0, $page->pulse['my_open']);
        $this->actingAs($om)->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved',
        ])->assertSessionHas('quality_error');
        $this->assertDatabaseCount('qa_reviews', 0);

        // Delete audit e note body / partner contact_note thakbe.
        $note = BdNote::create(['type' => 'fair', 'title' => 'Fair V128',
            'body' => 'Buyer demand rising in London',
            'country' => 'United Kingdom', 'status' => 'planned',
            'created_by' => $bd->id]);
        $partner = BdPartner::create(['name' => 'Partner V128',
            'country' => 'United Kingdom', 'type' => 'importer',
            'status' => 'lead', 'contact_note' => 'Met at fair, wants samples',
            'created_by' => $bd->id]);
        $this->actingAs($bd)->post(route('bd.notes.delete', $note->id))
            ->assertSessionHas('bd_status');
        $this->post(route('bd.partners.delete', $partner->id))
            ->assertSessionHas('bd_status');
        $noteAudit = \App\Models\AuditLog::where('action', 'bd.note_deleted')
            ->latest('id')->firstOrFail();
        $this->assertSame('Buyer demand rising in London',
            $noteAudit->before['body']);
        $partnerAudit = \App\Models\AuditLog::where(
            'action', 'bd.partner_deleted')->latest('id')->firstOrFail();
        $this->assertSame('Met at fair, wants samples',
            $partnerAudit->before['contact_note']);

        // Delivered shipment e notun quality check save hobe na.
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Delivered Mango V128',
            'destination' => 'UK', 'status' => 'delivered',
            'created_by' => $quality->id]);
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id,
            'product' => 'Delivered Mango V128', 'decision' => 'pass',
        ])->assertSessionHasErrors('shipment_id');
        $this->assertDatabaseCount('quality_checks', 0);

        // Draft expiry restore er age cholbe (blade order).
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertLessThan(strpos($blade, 'localStorage.getItem(tk)'),
            strpos($blade, '86400000'));
    }


    public function test_v129_legacy_shipment_lock_future_duplicate_qa_stats(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $quality = $this->userWithRole(StaffRole::QualityExport);

        // Legacy "Delivered" tick lock bypass korbe na.
        $shipment = \App\Models\Shipment::create([
            'product_name' => 'Legacy delivered V129',
            'destination' => 'UK', 'status' => 'planned',
            'created_by' => $quality->id]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $shipment->id)->update(['status' => 'Delivered']);
        $this->actingAs($quality)->post(
            route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => array_key_first(
                    \App\Models\Shipment::STEPS), 'is_done' => 1,
            ])->assertSessionHas('quality_error');
        $this->assertDatabaseCount('shipment_checks', 0);

        // Future note ajker same note create atkabe na.
        $future = BdNote::create([
            'type' => 'fair', 'title' => 'Future fair V129',
            'country' => 'United Kingdom', 'status' => 'planned',
            'created_by' => $bd->id]);
        \Illuminate\Support\Facades\DB::table('bd_notes')
            ->where('id', $future->id)
            ->update(['created_at' => now()->addDay()]);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'fair', 'title' => 'Future fair V129',
            'country' => 'United Kingdom', 'status' => 'planned',
        ])->assertSessionHas('bd_status');

        // Future QA + 99 score stats e dhukbe na.
        $worker = $this->userWithRole(StaffRole::Social);
        $task = Task::create(['title' => 'QA V129',
            'assigned_to' => $worker->id, 'assigned_by' => $quality->id,
            'status' => 'approved', 'priority' => 'normal']);
        \Illuminate\Support\Facades\DB::table('qa_reviews')->insert([
            ['task_id' => $task->id, 'reviewer_id' => $quality->id,
                'assignee_id' => $worker->id, 'decision' => 'approved',
                'score' => 99, 'created_at' => now(), 'updated_at' => now()],
            ['task_id' => $task->id, 'reviewer_id' => $quality->id,
                'assignee_id' => $worker->id, 'decision' => 'approved',
                'score' => 5, 'created_at' => now()->addDay(),
                'updated_at' => now()->addDay()],
        ]);
        $stats = app(\App\Services\QualityService::class)->statsFor($worker);
        $this->assertSame(1, $stats['reviews']);
        $this->assertNull($stats['average_score']);
    }

    public function test_v130_inactive_export_legacy_status_future_reopen_old_date(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $om = $this->userWithRole(StaffRole::OperationManager);

        // Deactivated Quality direct POST e shipment banate parbe na.
        $inactive = $this->userWithRole(StaffRole::QualityExport);
        $inactive->forceFill(['is_active' => false])->save();
        $this->actingAs($inactive)->post(route('export.shipments.store'), [
            'product' => 'Mango V130', 'destination' => 'UK',
            'status' => 'planned',
        ])->assertForbidden();
        $this->assertDatabaseCount('shipments', 0);

        // Deactivated OM quality manager na; active OM manager.
        $inactiveOm = $this->userWithRole(StaffRole::OperationManager);
        $inactiveOm->forceFill(['is_active' => false])->save();
        $this->assertFalse(app(\App\Services\QualityService::class)
            ->isManager($inactiveOm));
        $this->assertTrue(app(\App\Services\QualityService::class)
            ->isManager($om));

        // Future identical note/partner reopen atkabe na.
        $done = BdNote::create(['type' => 'fair', 'title' => 'Fair V130',
            'country' => 'United Kingdom', 'status' => 'done',
            'created_by' => $bd->id]);
        $futureNote = BdNote::create(['type' => 'fair', 'title' => 'Fair V130',
            'country' => 'United Kingdom', 'status' => 'open',
            'created_by' => $bd->id]);
        \Illuminate\Support\Facades\DB::table('bd_notes')
            ->where('id', $futureNote->id)
            ->update(['created_at' => now()->addDay()]);
        $this->actingAs($bd)->post(route('bd.notes.status', $done->id),
            ['status' => 'open'])->assertSessionHas('bd_status');
        $this->assertSame('open', $done->fresh()->status);

        $closed = BdPartner::create(['name' => 'Partner V130',
            'country' => 'United Kingdom', 'type' => 'importer',
            'status' => 'closed', 'created_by' => $bd->id]);
        $futurePartner = BdPartner::create(['name' => 'Partner V130',
            'country' => 'United Kingdom', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $bd->id]);
        \Illuminate\Support\Facades\DB::table('bd_partners')
            ->where('id', $futurePartner->id)
            ->update(['created_at' => now()->addDay()]);
        $this->actingAs($bd)->post(route('bd.partners.status', $closed->id),
            ['status' => 'talking'])->assertSessionHas('bd_status');
        $this->assertSame('talking', $closed->fresh()->status);

        // Legacy quote status card count + can_edit; legacy
        // "Done" note overdue na.
        $closedQuote = $this->quote();
        $newQuote = $this->quote(['product_name' => 'Mango']);
        \Illuminate\Support\Facades\DB::table('quote_requests')
            ->where('id', $closedQuote->id)->update(['status' => 'Closed']);
        \Illuminate\Support\Facades\DB::table('quote_requests')
            ->where('id', $newQuote->id)->update(['status' => 'New']);
        $pastNote = BdNote::create(['type' => 'visit',
            'title' => 'Visit V130', 'status' => 'open',
            'event_date' => now('Asia/Dhaka')->subDays(3)->toDateString(),
            'created_by' => $bd->id]);
        \Illuminate\Support\Facades\DB::table('bd_notes')
            ->where('id', $pastNote->id)->update(['status' => 'Done']);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/business-development/market'));
        \Illuminate\Support\Facades\Auth::login($bd);
        $page = new \App\Filament\Staff\Pages\BdMarket;
        $page->mount();
        $this->assertSame(1, collect($page->cards)
            ->firstWhere('label', 'New')['value']);
        $this->assertSame('50%', collect($page->cards)
            ->firstWhere('label', 'Quoted/closed')['value']);
        $this->assertFalse(collect($page->latest)
            ->firstWhere('id', $closedQuote->id)['can_edit']);
        $this->assertFalse(collect($page->notesByType['visit'])
            ->firstWhere('id', $pastNote->id)['overdue']);

        // Legacy "Delivered" overdue/active progress e na;
        // legacy "Held" pulse e dhukbe.
        $delivered = \App\Models\Shipment::create([
            'product_name' => 'Delivered V130', 'destination' => 'UK',
            'status' => 'planned', 'created_by' => $quality->id,
            'eta' => now('Asia/Dhaka')->subDays(5)->toDateString()]);
        $held = \App\Models\Shipment::create([
            'product_name' => 'Held V130', 'destination' => 'UK',
            'status' => 'planned', 'created_by' => $quality->id]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $delivered->id)->update(['status' => 'Delivered']);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $held->id)->update(['status' => 'Held']);
        \Illuminate\Support\Facades\Auth::login($quality);
        $qualityPage = new \App\Filament\Staff\Pages\QualityExportOps;
        $qualityPage->mount();
        $this->assertFalse(collect($qualityPage->shipments)
            ->firstWhere('id', $delivered->id)['overdue']);
        $this->assertSame(1, $qualityPage->exportProgress['active']);
        $this->assertSame(1, $qualityPage->pulse['held']);

        // Onek purono year typo date save hobe na.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Old departure V130', 'destination' => 'UK',
            'status' => 'shipped',
            'departure_date' => now('Asia/Dhaka')->subYears(10)->toDateString(),
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
        ])->assertSessionHasErrors('departure_date');
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Old eta V130', 'destination' => 'UK',
            'status' => 'delivered',
            'eta' => now('Asia/Dhaka')->subYears(10)->toDateString(),
        ])->assertSessionHasErrors('eta');
        $this->assertSame(2, \App\Models\Shipment::count());
    }


    public function test_v131_legacy_reopen_future_target_qc_blank_product(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $om = $this->userWithRole(StaffRole::OperationManager);

        // Legacy 'Done' note reopen duplicate guard bypass na.
        $open = BdNote::create(['type' => 'visit', 'title' => 'Visit V131',
            'status' => 'open', 'created_by' => $bd->id]);
        $done = BdNote::create(['type' => 'visit', 'title' => 'Visit V131',
            'status' => 'open', 'created_by' => $bd->id]);
        \Illuminate\Support\Facades\DB::table('bd_notes')
            ->where('id', $done->id)->update(['status' => 'Done']);
        $this->actingAs($bd)->post(route('bd.notes.status', $done->id), [
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame('Done', $done->fresh()->status);
        $this->assertSame('open', $open->fresh()->status);

        // Punctuation-only country save hobe na.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Partner V131', 'country' => '---',
            'type' => 'importer', 'status' => 'lead',
        ])->assertSessionHasErrors('country');

        // Future-created target adopt hobe, false success na.
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = \App\Models\BdTarget::create([
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id]);
        \Illuminate\Support\Facades\DB::table('bd_targets')
            ->where('id', $target->id)
            ->update(['created_at' => now()->addDay()]);
        $this->actingAs($bd)->post(route('bd.targets.store'), [
            'country' => 'United Kingdom', 'month' => $month,
            'target_enquiries' => 10,
        ])->assertSessionHas('bd_status');
        $this->assertTrue($target->fresh()->created_at->lte(now()));
        $this->assertSame(1, \App\Models\BdTarget::count());

        // Blank-product shipment e typed product diye QC hobe;
        // '---' product shipment derive hole QC hobe na.
        $blank = \App\Models\Shipment::create([
            'product' => 'placeholder', 'destination' => 'UK',
            'status' => 'packing', 'created_by' => $quality->id]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $blank->id)
            ->update(['product' => '', 'product_name' => '']);
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'shipment_id' => $blank->id, 'product' => 'Mango V131',
            'decision' => 'pass', 'score' => 4,
        ])->assertSessionHas('quality_status');
        $junk = \App\Models\Shipment::create([
            'product' => '---', 'destination' => 'UK',
            'status' => 'packing', 'created_by' => $quality->id]);
        $this->actingAs($quality)->post(route('export.quality-checks.store'), [
            'shipment_id' => $junk->id, 'decision' => 'pass', 'score' => 4,
        ])->assertSessionHasErrors('product');

        // Legacy 'Submitted' task QA review hobe.
        $task = Task::create(['title' => 'Qa V131',
            'assigned_to' => $bd->id, 'assigned_by' => $om->id,
            'status' => 'new', 'proof_note' => 'Done proof']);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $task->id)->update(['status' => 'Submitted']);
        $qualityService = app(\App\Services\QualityService::class);
        $this->assertSame(1, $qualityService->queueCount());
        $qualityService->review($om, $task->fresh(), 'approved', 5);
        $this->assertSame('approved', $task->fresh()->status);

        // Legacy 'Held' shipment pipeline + toggle thik.
        $held = \App\Models\Shipment::create([
            'product' => 'Held V131', 'destination' => 'UK',
            'status' => 'planned', 'created_by' => $quality->id]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $held->id)->update(['status' => 'Held']);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/quality-export/quality-export-ops'));
        \Illuminate\Support\Facades\Auth::login($quality);
        $page = new \App\Filament\Staff\Pages\QualityExportOps;
        $page->mount();
        $this->assertSame(1, collect($page->pipeline)
            ->firstWhere('status', 'held')['total']);
        $this->assertSame('held', collect($page->shipments)
            ->firstWhere('id', $held->id)['status']);
    }


    public function test_v133_received_note_and_legacy_closed_partner_readd(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        // 'received' sample terminal — same sample abar deya jabe.
        BdNote::create(['type' => 'sample', 'title' => 'Sample V133',
            'country' => 'UK', 'status' => 'received', 'created_by' => $bd->id]);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'sample', 'title' => 'Sample V133',
            'country' => 'UK', 'status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->assertSame(2, BdNote::where('title', 'Sample V133')->count());
        // Legacy 'Closed' partner notun lead hishebe abar add hobe.
        $partner = BdPartner::create(['name' => 'Partner V133',
            'country' => 'UK', 'type' => 'importer',
            'status' => 'lead', 'created_by' => $bd->id]);
        \Illuminate\Support\Facades\DB::table('bd_partners')
            ->where('id', $partner->id)->update(['status' => 'Closed']);
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Partner V133', 'country' => 'UK',
            'type' => 'importer', 'status' => 'lead',
        ])->assertSessionHas('bd_status');
        $this->assertSame(2, BdPartner::where('name', 'Partner V133')->count());
    }


    public function test_v134_trashed_owner_visible_and_filter_note(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $gone = $this->userWithRole(StaffRole::SalesManager);
        \App\Models\QuoteRequest::create([
            'name' => 'Buyer BD V134', 'email' => 'bdv134@example.com',
            'country' => 'UK', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $gone->id,
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        $gone->delete();
        $this->actingAs($bd)->get('/business-development/market?source=contact')
            ->assertOk()
            ->assertSee('No follow-up due for this filter');
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString('at\\s+\\w+\\s+dot', $blade);
    }


    public function test_v136_held_legacy_no_false_audit_masked_country_and_legacy_dates(): void
    {
        $quality = $this->userWithRole(StaffRole::QualityExport);
        $shipment = \App\Models\Shipment::create([
            'product' => 'Potato', 'product_name' => 'Potato',
            'destination' => null, 'country' => 'buyer@example.com',
            'status' => 'planned',
        ]);
        \Illuminate\Support\Facades\DB::table('shipments')
            ->where('id', $shipment->id)
            ->update(['status' => 'Held', 'eta' => '2040-01-01']);
        $shipment->refresh();
        // Note-only edit: legacy Held + 2040 ETA unchanged,
        // masked country muche jabe na, false hold audit na.
        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), [
                'product' => 'Potato', 'destination' => '',
                'status' => 'held', 'eta' => '2040-01-01',
                'note' => 'Checked',
            ])->assertSessionHas('quality_status');
        $fresh = $shipment->fresh();
        $this->assertSame('buyer@example.com', $fresh->country);
        $this->assertSame('Checked', $fresh->note);
        $this->assertSame(0, \App\Models\AuditLog::where(
            'action', 'shipment.quality_hold')->count());
        // BD follow-up legacy 2040 date unchanged rekhe assign.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $sales = $this->userWithRole(StaffRole::SalesManager);
        $quote = $this->quote(['follow_up_at' => '2040-01-01']);
        $this->actingAs($bd)->post(route('bd.quotes.assign', $quote->id), [
            'assigned_to' => $sales->id, 'follow_up_at' => '2040-01-01',
        ])->assertSessionHas('bd_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
        // Legacy-cased open task duplicate guard e dhora porbe.
        $task = Task::create([
            'title' => 'Call buyer', 'assigned_to' => $sales->id,
            'assigned_by' => $bd->id, 'status' => 'new',
            'priority' => 'normal',
        ]);
        \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $task->id)->update(['status' => 'New']);
        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'Call buyer', 'assigned_to' => $sales->id,
        ])->assertSessionHas('bd_error');
    }

    public function test_v137_contact_guard_unicode_letter_homograph_and_split_fields(): void
    {
        // V137: non-ASCII letter diye bhag kora phone, homograph
        // domain ar gmail_com/gmail;com obfuscation badha;
        // dimension/dam ager motoi pass.
        foreach (["01712\u{0995}345678", "01712\u{0430}345678",
            "john@gm\u{0430}il.com", 'john@gmail_com',
            'john@gmail-dot-com', 'john@gmail;com',
            'john-at-gmail.com'] as $bad) {
            $this->assertTrue(\App\Support\ContactGuard::contains($bad), $bad);
        }
        foreach (['1200x800x600', 'mango@1200-1300',
            'mango@1200,1300'] as $ok) {
            $this->assertFalse(\App\Support\ContactGuard::contains($ok), $ok);
        }

        // Phone title+body te bhag kore dileo save hobe na.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Call 01712',
            'body' => '345678 for mango',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());
        // Partner name+note e bhag kora email o badha.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'john@gmail', 'contact_note' => '.com importer',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdPartner::count());
    }

    public function test_v137_legacy_invalid_role_and_held_payslip_on_bd_page(): void
    {
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        // Legacy invalid role string: age enum cast e page crash
        // korto, ekhon select theke bad diye page cholbe.
        $legacy = User::factory()->create(['name' => 'Legacy Role Person']);
        \Illuminate\Support\Facades\DB::table('users')
            ->where('id', $legacy->id)->update(['role' => 'old_role']);
        // Legacy 'Held' payslip o dekhabe (canonical status shoho).
        $run = PayrollRun::create(['month' => now('Asia/Dhaka')->format('Y-m'),
            'status' => 'approved', 'generated_by' => $bd->id, 'total_net' => 7000]);
        $slip = Payslip::create(['payroll_run_id' => $run->id,
            'user_id' => $bd->id, 'basic' => 7000, 'net' => 7000,
            'status' => 'held']);
        \Illuminate\Support\Facades\DB::table('payslips')
            ->where('id', $slip->id)->update(['status' => 'Held']);

        $this->actingAs($bd)->get('/business-development/market')
            ->assertOk()
            ->assertSee('Held — not paid yet. Ask OM.')
            ->assertDontSee('Legacy Role Person');
    }


    public function test_v138_contact_guard_multiletter_and_entity_and_inactive_pages(): void
    {
        foreach (['01712call345678', '8801712abc345678',
            'john&#64;gmail.com', 'john&#x40;gmail.com',
            'john&commat;gmail.com', 'john%2540gmail.com'] as $bad) {
            $this->assertTrue(
                \App\Support\ContactGuard::contains($bad), $bad);
        }
        foreach (['1200x800x600', 'Grade A, 500 kg',
            'Fish &amp; chips 1200'] as $ok) {
            $this->assertFalse(
                \App\Support\ContactGuard::contains($ok), $ok);
        }
        $this->assertStringContainsString('Hidden',
            \App\Support\ContactGuard::maskText('Call 01712call345678 now'));

        // Inactive staff payslip/profile page khulte parbe na.
        $bd = $this->userWithRole(StaffRole::BusinessDevelopment);
        $bd->forceFill(['is_active' => false])->save();
        \Illuminate\Support\Facades\Auth::login($bd);
        $this->assertFalse(
            \App\Filament\Staff\Pages\MyPayslip::canAccess());
        $this->assertFalse(
            \App\Filament\Staff\Pages\MyProfile::canAccess());
        $bd->forceFill(['is_active' => true])->save();
        \Illuminate\Support\Facades\Auth::login($bd->fresh());
        $this->assertTrue(
            \App\Filament\Staff\Pages\MyPayslip::canAccess());
    }

}
