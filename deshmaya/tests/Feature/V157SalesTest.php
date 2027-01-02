<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V157 Sales: deactivated redirect, terminal dedupe, whitespace fallback, duplicate rows, closed assign, greeting date. */
class V157SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function product(string $name, array $extra = []): Product
    {
        $category = Category::create(['name' => 'Cat V157 '.uniqid()]);

        return Product::create(array_merge([
            'category_id' => $category->id, 'name' => $name,
            'is_active' => true,
        ], $extra));
    }

    public function test_v157_deactivated_product_quote_redirects_to_quote_page(): void
    {
        Mail::fake();
        $product = $this->product('Mango V157');
        $product->forceFill(['is_active' => false])->save();

        $this->from('/products/'.$product->slug)
            ->post(route('request-quote.submit'), [
                'name' => 'Import Buyer', 'email' => 'buyer157@example.com',
                'country' => 'Canada', 'product_id' => $product->id,
                'quantity' => '5', 'unit' => 'kg',
            ])->assertRedirect(route('request-quote'))
            ->assertSessionHas('status');
        $this->assertSame(1, QuoteRequest::count());
        $this->assertNull(QuoteRequest::firstOrFail()->product_id);
    }

    public function test_v157_closed_quote_resubmit_creates_new_lead(): void
    {
        Mail::fake();
        $payload = [
            'name' => 'Import Buyer', 'company' => 'Fresh Co V157',
            'email' => 'closed157@example.com', 'country' => 'Canada',
            'quantity' => '5', 'unit' => 'kg', 'message' => 'Hello V157',
        ];
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        QuoteRequest::firstOrFail()
            ->forceFill(['status' => ' Closed '])->save();

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        $this->assertSame(2, QuoteRequest::count());
    }

    public function test_v157_replied_contact_resubmit_creates_new_lead(): void
    {
        Mail::fake();
        $payload = [
            'name' => 'Import Buyer', 'company' => 'Fresh Co V157',
            'email' => 'replied157@example.com', 'country' => 'Canada',
            'subject' => 'Enquiry V157', 'message' => 'Hello V157',
        ];
        $this->post(route('contact.submit'), $payload)
            ->assertSessionHas('status');
        ContactMessage::firstOrFail()
            ->forceFill(['status' => 'Replied'])->save();

        $this->post(route('contact.submit'), $payload)
            ->assertSessionHas('status');
        $this->assertSame(2, ContactMessage::count());
    }

    public function test_v157_whitespace_fallbacks_and_duplicate_product_rows(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Ws V157');
        $a = $this->product('Mango', ['stock_status' => ' ']);
        $b = $this->product('Mango');
        $blank = $this->product(' ');
        Shipment::create([
            'product' => ' ', 'product_name' => 'Papaya V157',
            'country' => ' ', 'destination' => 'Malaysia',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(5)->toDateString(),
        ]);
        QuoteRequest::create([
            'name' => 'Buyer Name V157', 'company' => ' ',
            'email' => 'ws157@example.com', 'country' => 'Canada',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new',
        ]);

        $this->actingAs($sales);
        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $rowA = collect($tools->products)->firstWhere('id', $a->id);
        $rowB = collect($tools->products)->firstWhere('id', $b->id);
        $rowBlank = collect($tools->products)->firstWhere('id', $blank->id);
        $this->assertSame('Mango #'.$a->id, $rowA['name']);
        $this->assertSame('Mango #'.$b->id, $rowB['name']);
        $this->assertSame('Hidden #'.$blank->id, $rowBlank['name']);
        $this->assertSame('unknown', $rowA['stock_status']);
        $ship = collect($tools->shipments)
            ->firstWhere('product', 'Papaya V157');
        $this->assertNotNull($ship);
        $this->assertSame('Malaysia', $ship['country']);

        $quotes = new \App\Filament\Staff\Pages\SalesQuotes;
        $quotes->mount();
        $this->assertSame('Buyer Name V157', $quotes->quotes[0]['company']);
    }

    public function test_v157_alive_whitespace_owner_not_labelled_deleted(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Own V157');
        $owner = $this->staff(StaffRole::SalesManager, ' ');
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Owner Co V157',
            'email' => 'owner157@example.com', 'country' => 'Canada',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new', 'assigned_to' => $owner->id,
        ]);

        $this->actingAs($sales);
        $quotes = new \App\Filament\Staff\Pages\SalesQuotes;
        $quotes->mount();
        $this->assertSame('Hidden #'.$owner->id, $quotes->quotes[0]['owner']);
    }

    public function test_v157_closed_quote_assign_form_hidden_for_manager(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Closed V157');
        QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Closed Co V157',
            'email' => 'closedform157@example.com', 'country' => 'Canada',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'closed',
        ]);

        $this->actingAs($om)->get('/sales/quotes')->assertOk()
            ->assertSee('reopen to reassign', false)
            ->assertDontSee('Set owner for Closed Co V157 quote', false);
    }

    public function test_v157_greeting_datetime_remind_on_due_soon_count(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V157');
        $reminder = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Due Buyer V157',
            'remind_on' => now('Asia/Dhaka')->addDays(30)->toDateString(),
            'type' => 'birthday',
        ]);
        // Legacy datetime-stored value.
        DB::table('greeting_reminders')->where('id', $reminder->id)
            ->update(['remind_on' => now('Asia/Dhaka')->addDays(30)
                ->toDateString().' 15:00:00']);

        $this->actingAs($sales);
        $tools = new \App\Filament\Staff\Pages\SalesTools;
        $tools->mount();
        $this->assertSame(1, $tools->dueGreetingsTotal);
        $this->assertContains('Due Buyer V157',
            array_column($tools->dueGreetings, 'name'));
    }
}
