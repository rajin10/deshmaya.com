<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\RoleOverview;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** V192 Sales: null task, greeting sort, legacy picker, sql variant, NBSP amount clear. */
class V192SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v192_null_status_task_on_sales_home(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Null V192');
        $task = Task::create([
            'title' => 'Null Status V192', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'new',
        ]);
        // Legacy DB te status null thakte pare (schema ekhon
        // NOT NULL) — test er jonno nullable kore nao.
        Schema::table('tasks', fn (Blueprint $t) => $t
            ->string('status')->nullable()->change());
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => null]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new RoleOverview;
        $page->mount();

        $this->assertSame(1, $page->openTasks);
        $this->assertSame(1, $page->totalTasks);
        $this->assertContains($task->id,
            array_column($page->myTasks, 'id'));
    }

    public function test_v192_greeting_same_date_id_order_numeric(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V192');
        $past = now('Asia/Dhaka')->subYear()->toDateString();
        foreach (range(92, 103) as $id) {
            GreetingReminder::forceCreate([
                'id' => $id, 'user_id' => $sales->id,
                'name' => 'Buyer '.$id, 'type' => 'birthday',
                'remind_on' => $past,
            ]);
        }

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();

        $ids = array_column($page->dueGreetings, 'id');
        $this->assertSame(range(92, 103), $ids);
    }

    public function test_v192_legacy_role_staff_in_quick_task_picker(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Picker V192');
        $legacy = $this->staff(StaffRole::SalesManager, 'Legacy Picker V192');
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => ' Sales Manager ']);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new RoleOverview;
        $page->mount();

        $this->assertContains($legacy->id,
            array_column($page->people, 'id'));
    }

    public function test_v192_tab_and_em_space_closed_quote_target_count(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Closed V192');
        foreach (["closed\t", "\u{2003}closed"] as $i => $status) {
            $quote = QuoteRequest::create([
                'name' => 'Buyer V192', 'company' => 'Imports V192',
                'email' => 'closed192-'.$i.'@example.com',
                'country' => 'Malaysia', 'product_name' => 'Mango',
                'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
                'assigned_to' => $sales->id,
            ]);
            DB::table('quote_requests')->where('id', $quote->id)
                ->update(['status' => $status, 'closed_at' => now()]);
        }

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();

        $this->assertSame(2, $page->target['closed']);
        $this->assertSame(2, $page->weekly['quotes_closed']);
    }

    public function test_v192_nbsp_only_amount_clears(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Amount V192');
        $quote = QuoteRequest::create([
            'name' => 'Buyer V192', 'company' => 'Imports V192',
            'email' => 'amount192@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'quoted', 'assigned_to' => $sales->id,
            'amount' => 500, 'currency' => 'BDT',
        ]);

        $this->actingAs($sales)
            ->post(route('quotes.details', $quote->id), [
                'amount' => "\u{00A0}",
            ])->assertSessionHas('quote_status');

        $this->assertNull($quote->fresh()->amount);
    }
}
