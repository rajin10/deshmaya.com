<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\RoleOverview;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V142 Sales: assignable people, unowned quote claim, notification rollback. */
class V142SalesTest extends TestCase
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
            'name' => 'Buyer V142', 'company' => 'Fresh Imports V142',
            'email' => 'buyer142@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 500,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    public function test_v142_viewer_and_invalid_role_not_assignable(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V142');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Assign V142');
        $legacy = $this->staff(StaffRole::Social, 'Legacy Assign V142');
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => 'legacy_role']);

        $this->actingAs($sales);
        $page = new RoleOverview;
        $page->mount();
        $peopleIds = array_column($page->people, 'id');
        $this->assertContains($sales->id, $peopleIds);
        $this->assertNotContains($viewer->id, $peopleIds);
        $this->assertNotContains($legacy->id, $peopleIds);

        $this->post(route('tasks.quick'), [
            'title' => 'Viewer task V142', 'assigned_to' => $viewer->id,
        ])->assertSessionHas('task_error');
        $this->assertSame(0, Task::count());
    }

    public function test_v142_unowned_quote_first_sales_touch_claims(): void
    {
        $salesA = $this->staff(StaffRole::SalesManager, 'Sales A V142');
        $salesB = $this->staff(StaffRole::SalesManager, 'Sales B V142');
        $statusQuote = $this->quote(['email' => 'status142@example.com']);
        $detailsQuote = $this->quote(['email' => 'details142@example.com']);

        $this->actingAs($salesA)->post(route('quotes.status', $statusQuote->id), [
            'status' => 'reviewing',
        ])->assertSessionHas('quote_status');
        $this->assertSame($salesA->id, $statusQuote->fresh()->assigned_to);

        $this->actingAs($salesB)->post(route('quotes.status', $statusQuote->id), [
            'status' => 'quoted',
        ])->assertSessionHas('quote_error');
        $this->assertSame('reviewing', $statusQuote->fresh()->status);

        $this->actingAs($salesA)->post(route('quotes.details', $detailsQuote->id), [
            'note' => 'First touch V142',
        ])->assertSessionHas('quote_status');
        $this->assertSame($salesA->id, $detailsQuote->fresh()->assigned_to);
    }

    public function test_v142_notification_failure_rolls_back(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Notify V142');

        $this->actingAs($sales)->get('/sales')->assertOk()
            ->assertSee('Not saved. Try again.', false)
            ->assertSee('return r.ok', false)
            ->assertSee('badgeN=badgeWas', false);
    }
}
