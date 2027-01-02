<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\TaskBoard;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\SalesTarget;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V208: unknown task status, month separator, email/country/unit punctuation. */
class V208DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v208_unknown_status_task_in_new_column(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Board V208');
        $worker = $this->staff(StaffRole::Social, 'Worker Board V208');
        $task = Task::create([
            'title' => 'Unknown status V208', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new',
            'priority' => 'normal', 'due_at' => now()->subDay(),
        ]);
        // Legacy/import status board er kono column ei nai —
        // count e dhukto, kintu task tai hariye jeto.
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => 'pending_review']);
        $this->actingAs($om);
        request()->query->replace([]);
        $page = new TaskBoard;
        $page->mount(app(TaskService::class));
        $this->assertSame(1, $page->taskTotal);
        $column = collect($page->columns)->firstWhere('status', 'new');
        $this->assertCount(1, $column['tasks']);
        $this->assertTrue(collect($column['tasks'])
            ->firstWhere('id', $task->id)['overdue']);

        request()->query->replace(['status' => 'new']);
        $filtered = new TaskBoard;
        $filtered->mount(app(TaskService::class));
        $this->assertSame(1, $filtered->taskTotal);
        $column = collect($filtered->columns)->firstWhere('status', 'new');
        $this->assertCount(1, $column['tasks']);
    }

    public function test_v208_bd_target_month_dot_separator_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Target V208');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => str_replace('-', '.', $month)]);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->targets)->firstWhere('id', $target->id);
        $this->assertNotNull($row);
        $this->assertSame($month, $row['month']);

        $this->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(25, $target->fresh()->target_enquiries);
        $this->assertSame($month, $target->fresh()->month);
    }

    public function test_v208_sales_target_month_slash_separator_no_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Target V208');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = SalesTarget::create([
            'user_id' => $sales->id, 'month' => $month,
            'target_quotes' => 10,
        ]);
        DB::table('sales_targets')->where('id', $target->id)
            ->update(['month' => str_replace('-', '/', $month)]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(10, $page->target['target_quotes'] ?? 0);

        $this->post(route('sales-target.store'),
            ['target_quotes' => 25, 'month' => $month])
            ->assertSessionHas('sales_status');
        $this->assertSame(1, SalesTarget::count());
        $this->assertSame(25, $target->fresh()->target_quotes);
        $this->assertSame($month, $target->fresh()->month);
    }

    public function test_v208_quote_legacy_email_trailing_dot_no_duplicate(): void
    {
        Mail::fake();
        $category = Category::create([
            'name' => 'Fruit V208', 'slug' => 'fruit-v208']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V208',
            'slug' => 'mango-v208', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V208',
            'email' => 'buyer208@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());

        // Legacy row te domain er seshe dot (FQDN form) —
        // ek-i mailbox, duplicate lead hobe na. Majher dot
        // (a.b@) kintu alada mailbox, seta bad jabe na.
        DB::table('quote_requests')
            ->update(['email' => 'buyer208@example.com.']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v208_bd_target_country_semicolon_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Country V208');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['country' => 'Malaysia;']);

        $this->actingAs($bd);
        $this->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(25, $target->fresh()->target_enquiries);
    }

    public function test_v208_quote_legacy_unit_semicolon_no_duplicate(): void
    {
        Mail::fake();
        $category = Category::create([
            'name' => 'Fruit Unit V208', 'slug' => 'fruit-unit-v208']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango Unit V208',
            'slug' => 'mango-unit-v208', 'is_active' => true]);
        $payload = [
            'name' => 'Unit Buyer V208',
            'email' => 'unit208@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());

        DB::table('quote_requests')->update(['unit' => 'kg;']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }
}
