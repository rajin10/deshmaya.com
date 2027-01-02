<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\GreetingReminder;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V179 Sales: null status/type row, edit form open, Clear list rakhe. */
class V179SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v179_blank_status_quote_in_followup(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Null V179');
        $quote = QuoteRequest::create([
            'name' => 'Buyer V179', 'company' => 'Null Status Co V179',
            'email' => 'null179@example.com', 'country' => 'Canada',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new', 'phone' => '01712345678',
            'assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->toDateString(),
        ]);
        # Schema NOT NULL — legacy faka string diye check
        # (null holeo code whereNull diye dhore, BD pattern).
        $quote->forceFill(['status' => ''])->save();
        // Closed quote ekhono baad thakbe.
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Closed Co V179',
            'email' => 'closed179@example.com', 'country' => 'Canada',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'closed', 'phone' => '01712345679',
            'assigned_to' => $sales->id,
            'follow_up_at' => now('Asia/Dhaka')->toDateString(),
        ]);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame(1, $page->followUpTotal);
        $companies = array_column($page->dueFollowUps, 'company');
        $this->assertContains('Null Status Co V179', $companies);
        $this->assertNotContains('Closed Co V179', $companies);
    }

    public function test_v179_past_blank_type_greeting_visible(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V179');
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Past Null V179',
            'type' => 'greeting',
            'remind_on' => now('Asia/Dhaka')->subDays(3)->toDateString(),
        ]);
        $reminder->forceFill(['type' => ''])->save();

        $this->actingAs($sales);
        $page = new SalesTools;
        $page->mount();
        $names = array_column($page->greetings, 'name');
        $this->assertContains('Past Null V179', $names);
        $this->assertSame($page->greetingsTotal, count($page->greetings));
    }

    public function test_v179_edit_open_and_clear_keeps_expanded(): void
    {
        $tools = file_get_contents(resource_path(
            'views/filament/staff/pages/sales-tools.blade.php'));
        $this->assertStringContainsString(
            "old('_form') === 'greeting-edit-'.\$greeting['id']) open",
            $tools);
        $quotes = file_get_contents(resource_path(
            'views/filament/staff/pages/sales-quotes.blade.php'));
        $this->assertStringContainsString('fullUrlWithQuery', $quotes);
        $this->assertStringNotContainsString(
            'href="{{ url()->current() }}">Clear', $quotes);
    }
}
