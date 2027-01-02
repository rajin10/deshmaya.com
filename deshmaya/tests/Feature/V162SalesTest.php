<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Admin\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ListQuoteRequests;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/** V162 Sales: inactive product form, BD landline, search oracle, single-line, price author, admin columns. */
class V162SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function product(string $name, bool $active = true): Product
    {
        $category = Category::create(['name' => 'Cat V162 '.uniqid()]);

        return Product::create([
            'category_id' => $category->id, 'name' => $name,
            'is_active' => $active,
        ]);
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V162',
            'email' => 'buyer162@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    public function test_v162_inactive_product_survives_other_validation_error(): void
    {
        Mail::fake();
        $product = $this->product('Inactive Fruit V162', false);
        $payload = [
            'name' => 'Import Buyer', 'company' => 'Fresh Co V162',
            'email' => 'not-an-email', 'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '5', 'unit' => 'kg',
            'message' => 'Hello V162',
        ];

        $this->from(route('request-quote'))
            ->post(route('request-quote.submit'), $payload)
            ->assertSessionHasErrors('email');
        $this->get(route('request-quote'))->assertOk()
            ->assertSee('Inactive Fruit V162 (inactive)')
            ->assertSee('value="'.$product->id.'" selected', false);

        $payload['email'] = 'buyer162i@example.com';
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHas('status');
        $quote = QuoteRequest::firstOrFail();
        $this->assertSame('Inactive Fruit V162', $quote->product_name);
        $this->assertNull($quote->product_id);
    }

    public function test_v162_bd_landline_dedupes_quote_and_contact(): void
    {
        Mail::fake();
        $payload = [
            'name' => 'Landline Buyer', 'company' => 'Fresh Co V162',
            'email' => 'landline162@example.com', 'country' => 'Canada',
            'quantity' => '5', 'unit' => 'kg', 'message' => 'Hello V162',
        ];
        foreach (['02 9612 3456', '+880 2 9612 3456',
            '+880 02 9612 3456'] as $phone) {
            $this->post(route('request-quote.submit'),
                $payload + ['phone' => $phone]);
        }
        $this->assertSame(1, QuoteRequest::count());

        $contact = [
            'name' => 'Landline Buyer', 'company' => 'Fresh Co V162',
            'country' => 'Canada',
            'email' => 'landlinec162@example.com',
            'message' => 'Hello V162',
        ];
        foreach (['0296123456', '+880296123456'] as $phone) {
            $this->post(route('contact.submit'),
                $contact + ['phone' => $phone]);
        }
        $this->assertSame(1, ContactMessage::count());
    }

    public function test_v162_bd_landline_call_and_whatsapp(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Land V162');
        $this->quote(['assigned_to' => $sales->id,
            'phone' => '0296123456', 'email' => 'land1-162@example.com']);
        $this->quote(['assigned_to' => $sales->id,
            'phone' => '+880296123456',
            'email' => 'land2-162@example.com',
            'company' => 'Second Co V162']);

        $this->actingAs($sales)->get('/sales/quotes')->assertOk()
            ->assertSee('tel:+880296123456', false)
            ->assertSee('wa.me/880296123456', false);
    }

    public function test_v162_one_digit_and_punctuation_search_not_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer V162');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner V162');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => '01712345678',
            'product_name' => 'UniqueFruitV162',
            'country' => 'Bangladesh.',
            'email' => 'locked162@example.com',
        ]);
        $this->quote([
            'assigned_to' => $viewer->id, 'status' => 'quoted',
            'company' => 'Own 5 Co.',
            'product_name' => 'OwnFruitV162',
            'email' => 'own162@example.com',
        ]);

        $this->actingAs($viewer);
        foreach (['5', '.'] as $term) {
            $this->get('/sales/quotes?q='.urlencode($term))
                ->assertOk()
                ->assertDontSee('UniqueFruitV162')
                ->assertSee('OwnFruitV162');
        }
    }

    public function test_v162_single_line_fields_reject_crlf(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Line V162');
        $quote = $this->quote(['assigned_to' => $sales->id,
            'note' => 'Old note V162']);
        $this->actingAs($sales)
            ->post(route('quotes.details', $quote->id), [
                'note' => "Line one\nLine two",
            ])->assertSessionHasErrors('note');
        $this->assertSame('Old note V162', $quote->fresh()->note);

        // Legacy multiline note unchanged hole amount save cholbe.
        $legacy = $this->quote(['assigned_to' => $sales->id,
            'email' => 'legacy162@example.com',
            'note' => "Legacy\nnote V162"]);
        $this->post(route('quotes.details', $legacy->id), [
            'note' => "Legacy\nnote V162",
            'amount' => '100', 'currency' => 'BDT',
        ])->assertSessionHasNoErrors();
        $this->assertSame("Legacy\nnote V162", $legacy->fresh()->note);
        $this->assertSame(100.0, (float) $legacy->fresh()->amount);

        $product = $this->product('Price Fruit V162');
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => '---',
        ])->assertSessionHasErrors('note');
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => "Price\nup V162",
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, PriceNote::count());

        $this->post(route('greeting-reminders.store'), [
            'name' => "Buyer\nV162",
            'remind_on' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'type' => 'birthday',
        ])->assertSessionHasErrors('name');
        $this->assertSame(0, GreetingReminder::count());

        $this->post(route('tasks.quick'), [
            'title' => "Pack\nmango V162", 'assigned_to' => $sales->id,
        ])->assertSessionHasErrors('title');

        $om = $this->staff(StaffRole::OperationManager, 'OM Line V162');
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => "Mango\nV162", 'country' => 'United Kingdom',
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
        ])->assertSessionHasErrors('product');
        $this->post(route('shipments.store'), [
            'product' => 'Mango V162', 'country' => 'United Kingdom',
            'status' => 'planned', 'note' => "Note\nline V162",
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, Shipment::count());
    }

    public function test_v162_price_note_author_seen_after_soft_delete(): void
    {
        $author = $this->staff(StaffRole::SalesManager, 'Author Gone V162');
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Note V162');
        $product = $this->product('Author Fruit V162');
        PriceNote::create([
            'product_id' => $product->id,
            'note' => 'Price up V162', 'created_by' => $author->id,
        ]);
        $author->delete();

        $this->actingAs($viewer);
        $tools = new SalesTools;
        $tools->mount();
        $this->assertSame('Author Gone V162', $tools->priceNotes[0]['by']);
        $row = collect($tools->products)->firstWhere('id', $product->id);
        $this->assertSame('Author Gone V162', $row['price_note_by']);
    }

    public function test_v162_admin_lists_show_unit_owner_handler(): void
    {
        $admin = User::factory()->create(['name' => 'Admin V162']);
        $admin->forceFill(['is_admin' => true, 'is_active' => true])->save();
        Filament::setCurrentPanel('admin');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Admin V162');
        $handler = $this->staff(
            StaffRole::SalesManager, 'Handler Admin V162');
        $this->quote(['assigned_to' => $owner->id, 'unit' => 'cartons']);
        ContactMessage::create([
            'name' => 'Buyer', 'company' => 'Fresh Co V162',
            'country' => 'Canada', 'email' => 'admin162@example.com',
            'subject' => 'Enquiry', 'message' => 'Hello',
            'status' => 'read', 'handled_by' => $handler->id,
        ]);
        // Trashed holeo naam thakbe (withTrashed eager load).
        $owner->delete();
        $handler->delete();

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->assertSee('cartons')
            ->assertSee('Owner Admin V162');
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->assertSee('Handler Admin V162');
    }
}
