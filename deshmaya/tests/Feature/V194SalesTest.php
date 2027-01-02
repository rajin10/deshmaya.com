<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** V194 Sales: blank task status, shipment nameKey, price-note label, UAE landline, greeting null date. */
class V194SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v194_blank_status_task_can_be_accepted(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Blank V194');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Blank V194');
        $task = Task::create([
            'title' => 'Blank status V194', 'assigned_to' => $sales->id,
            'assigned_by' => $om->id, 'status' => 'new',
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => '']);

        // Blank status = new (quote/shipment er motoi) —
        // kaj atke thakbe na.
        $moved = app(TaskService::class)
            ->transition($sales, $task->fresh(), 'accepted');
        $this->assertSame('accepted', $moved->status);
    }

    public function test_v194_sales_shipment_hyphen_duplicate_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ship V194');
        $payload = [
            'product' => 'Green-Chilli', 'country' => 'Malaysia',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'note' => 'Lot A V194',
        ];
        $this->actingAs($om)->post(route('shipments.store'), $payload)
            ->assertSessionHas('sales_status');
        $this->assertSame(1, Shipment::count());

        $payload['product'] = 'Green Chilli';
        $this->post(route('shipments.store'), $payload)
            ->assertSessionHas('sales_error',
                'This shipment is already saved.');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v194_price_note_label_no_collision(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Note V194');
        $category = Category::create(['name' => 'Fruit V194']);
        $first = Product::create(['category_id' => $category->id,
            'name' => 'Mango', 'is_active' => true]);
        Product::create(['category_id' => $category->id,
            'name' => 'Mango', 'is_active' => true]);
        $third = Product::create(['category_id' => $category->id,
            'name' => 'Mango #'.$first->id, 'is_active' => true]);
        PriceNote::create(['product_id' => $first->id,
            'note' => 'Price A V194', 'created_by' => $sales->id]);
        PriceNote::create(['product_id' => $third->id,
            'note' => 'Price C V194', 'created_by' => $sales->id]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();

        $labels = array_column($page->priceNotes, 'product');
        $this->assertCount(2, array_unique($labels));
    }

    public function test_v194_uae_landline_whatsapp_button(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales UAE V194');
        QuoteRequest::create([
            'name' => 'Dubai Buyer V194', 'company' => 'Dubai Co V194',
            'email' => 'dubai194@example.com',
            'country' => 'United Arab Emirates',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $sales->id,
            'phone' => '04 312 3456',
        ]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)
            ->firstWhere('company', 'Dubai Co V194');
        $this->assertNotNull($row);
        $this->assertSame('97143123456', $row['whatsapp'] ?? null);
    }

    public function test_v194_greeting_null_remind_on_editable_and_total(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V194');
        Schema::table('greeting_reminders', fn (Blueprint $t) => $t
            ->date('remind_on')->nullable()->change());
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Legacy Greet V194',
            'type' => 'greeting',
            'remind_on' => now('Asia/Dhaka')->addDays(5)->toDateString(),
        ]);
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['remind_on' => null]);

        // List e nai emon row total eo gonbe na.
        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(count($page->greetings),
            $page->greetingsTotal);

        // Notun date diye edit crash korbe na.
        $future = now('Asia/Dhaka')->addDays(10)->toDateString();
        $this->post(route('greeting-reminders.update', $reminder->id), [
            'name' => 'Legacy Greet V194', 'type' => 'greeting',
            'remind_on' => $future,
        ])->assertSessionHas('sales_status');
        $this->assertSame($future,
            $reminder->fresh()->remind_on->toDateString());
    }
}
