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

/** V207: blank-status task board column, target month + email punctuation. */
class V207DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v207_blank_status_task_in_new_column(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Board V207');
        $worker = $this->staff(StaffRole::Social, 'Worker Board V207');
        $blank = Task::create([
            'title' => 'Blank status V207', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new',
            'priority' => 'normal',
        ]);
        DB::table('tasks')->where('id', $blank->id)->update(['status' => '']);
        $punct = Task::create([
            'title' => 'Punct status V207', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'new',
            'priority' => 'normal',
        ]);
        DB::table('tasks')->where('id', $punct->id)->update(['status' => ';']);

        // Blank mane new (V195) — count eo, New column eo.
        $this->actingAs($om);
        request()->query->replace([]);
        $page = new TaskBoard;
        $page->mount(app(TaskService::class));
        $this->assertSame(2, $page->taskTotal);
        $column = collect($page->columns)->firstWhere('status', 'new');
        $this->assertCount(2, $column['tasks']);

        // ?status=new filter eo blank task ashbe.
        request()->query->replace(['status' => 'new']);
        $filtered = new TaskBoard;
        $filtered->mount(app(TaskService::class));
        $this->assertSame(2, $filtered->taskTotal);
        $column = collect($filtered->columns)->firstWhere('status', 'new');
        $this->assertCount(2, $column['tasks']);
    }

    public function test_v207_bd_target_month_semicolon_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Target V207');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $month.';']);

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

    public function test_v207_sales_target_month_dot_no_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Target V207');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = SalesTarget::create([
            'user_id' => $sales->id, 'month' => $month,
            'target_quotes' => 10,
        ]);
        DB::table('sales_targets')->where('id', $target->id)
            ->update(['month' => $month.'.']);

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

    public function test_v207_quote_legacy_email_semicolon_no_duplicate(): void
    {
        Mail::fake();
        $category = Category::create([
            'name' => 'Fruit V207', 'slug' => 'fruit-v207']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V207',
            'slug' => 'mango-v207', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V207',
            'email' => 'buyer207@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());

        // Legacy/import row te email er seshe ';' — ek-i buyer,
        // resubmit e duplicate lead hobe na.
        DB::table('quote_requests')
            ->update(['email' => 'buyer207@example.com;']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }
}
