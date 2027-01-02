<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\GreetingReminder;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V193 Sales: tab status quote, duplicate label, tab greeting type, blank held. */
class V193SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(User $sales, array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer V193', 'company' => 'Buyer Co V193',
            'email' => 'buyer193@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 100, 'unit' => 'kg',
            'status' => 'closed', 'assigned_to' => $sales->id,
        ], $extra));
    }

    public function test_v193_tab_closed_quote_count_and_filter(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Quote V193');
        $quote = $this->quote($sales);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => "closed\t"]);

        $this->actingAs($sales);
        request()->query->replace(['status' => 'closed']);
        $page = new SalesQuotes;
        $page->mount();

        $this->assertSame(1, $page->counts['closed'] ?? 0);
        $this->assertContains($quote->id, array_column($page->quotes, 'id'));
    }

    public function test_v193_tab_closed_quote_not_in_follow_up(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Follow V193');
        $quote = $this->quote($sales, [
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => "\u{2003}closed"]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();

        $this->assertSame(0, $page->followUpTotal);
        $this->assertNotContains($quote->id,
            array_column($page->dueFollowUps, 'id'));
    }

    public function test_v193_duplicate_product_label_no_collision(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Label V193');
        $category = Category::create(['name' => 'Fruit V193']);
        $first = Product::create(['category_id' => $category->id,
            'name' => 'Mango', 'is_active' => true]);
        Product::create(['category_id' => $category->id,
            'name' => 'Mango', 'is_active' => true]);
        Product::create(['category_id' => $category->id,
            'name' => 'Mango #'.$first->id, 'is_active' => true]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();

        $names = array_column($page->productOptions, 'name');
        $this->assertCount(3, array_unique($names));
    }

    public function test_v193_tab_birthday_type_due_and_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V193');
        $past = now('Asia/Dhaka')->addDays(10)->subYear();
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Buyer Greet V193',
            'type' => 'birthday', 'remind_on' => $past->toDateString(),
        ]);
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['type' => "birthday\t"]);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(1, $page->dueGreetingsTotal);

        $next = now('Asia/Dhaka')->addDays(10)->toDateString();
        $this->post(route('greeting-reminders.store'), [
            'name' => 'Buyer Greet V193', 'type' => 'birthday',
            'remind_on' => $next,
        ])->assertSessionHas('sales_error',
            'This reminder is already saved.');
        $this->assertSame(1, GreetingReminder::count());
    }

    public function test_v193_blank_status_shipment_can_hold(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Held V193');
        $shipment = Shipment::create([
            'product' => 'Mango V193', 'product_name' => 'Mango V193',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'created_by' => $om->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => '']);

        $this->actingAs($om)->post(
            route('shipments.update', $shipment->id), [
                'status' => 'held', 'note' => 'QC hold V193',
                'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            ])->assertSessionHas('sales_status')
            ->assertSessionMissing('sales_error');
        $this->assertSame('held', $shipment->fresh()->status);
    }
}
