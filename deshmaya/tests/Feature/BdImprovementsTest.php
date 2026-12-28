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
}
