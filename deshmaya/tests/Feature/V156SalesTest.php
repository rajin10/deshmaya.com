<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Admin\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Admin\Resources\ContactMessages\Pages\ViewContactMessage;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ListQuoteRequests;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ViewQuoteRequest;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/** V156 Sales: mailto encode, unknown status, trashed owner, note trim, rename dedupe, +id assign. */
class V156SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function admin(): User
    {
        $admin = User::factory()->create(['name' => 'Admin V156']);
        $admin->forceFill(['is_admin' => true, 'is_active' => true])->save();
        Filament::setCurrentPanel('admin');

        return $admin;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V156',
            'email' => 'buyer156@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    protected function contact(array $extra = []): ContactMessage
    {
        return ContactMessage::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V156',
            'email' => 'contact156@example.com',
            'country' => 'United Kingdom', 'subject' => 'Enquiry',
            'message' => 'Hello', 'status' => 'new',
        ], $extra));
    }

    public function test_v156_admin_mailto_header_injection_encoded(): void
    {
        $admin = $this->admin();
        $quote = $this->quote(['email' => 'a?bcc=evil156@example.com']);
        $contact = $this->contact(['email' => 'b?bcc=evil156@example.com']);

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->assertSee('mailto:a%3Fbcc=evil156@example.com', false)
            ->assertDontSee('mailto:a?bcc', false);
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->assertSee('mailto:b%3Fbcc=evil156@example.com', false)
            ->assertDontSee('mailto:b?bcc', false);
        Livewire::actingAs($admin)
            ->test(ViewQuoteRequest::class, ['record' => $quote->id])
            ->assertSee('mailto:a%3Fbcc=evil156@example.com', false);
        Livewire::actingAs($admin)
            ->test(ViewContactMessage::class, ['record' => $contact->id])
            ->assertSee('mailto:b%3Fbcc=evil156@example.com', false);
    }

    public function test_v156_unknown_legacy_status_keeps_closed_at(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Legacy V156');
        $quote = $this->quote(['assigned_to' => $sales->id,
            'status' => 'quoted']);
        DB::table('quote_requests')->where('id', $quote->id)->update([
            'status' => 'pending',
            'closed_at' => '2026-12-20 10:00:00',
        ]);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => 'Legacy note V156',
        ])->assertSessionHas('quote_status');

        $fresh = $quote->fresh();
        $this->assertSame('Legacy note V156', $fresh->note);
        $this->assertNotNull($fresh->closed_at);
        $this->assertSame('2026-12-20',
            $fresh->closed_at->toDateString());
    }

    public function test_v156_trashed_owner_name_in_view_and_accessor(): void
    {
        $admin = $this->admin();
        $owner = $this->staff(StaffRole::SalesManager, 'Former Owner V156');
        $quote = $this->quote(['assigned_to' => $owner->id]);
        $contact = $this->contact(['handled_by' => $owner->id]);
        $owner->delete();

        $this->assertSame('Former Owner V156',
            $quote->fresh()->owner_name);
        $this->assertSame('Former Owner V156',
            $contact->fresh()->handler_name);

        Livewire::actingAs($admin)
            ->test(ViewQuoteRequest::class, ['record' => $quote->id])
            ->assertSee('Former Owner V156');
        Livewire::actingAs($admin)
            ->test(ViewContactMessage::class, ['record' => $contact->id])
            ->assertSee('Former Owner V156');
    }

    public function test_v156_note_space_trim_double_submit_and_long_note(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Trim V156');
        $quote = $this->quote(['assigned_to' => $sales->id,
            'status' => 'quoted']);

        $this->actingAs($sales)->post(route('quotes.details', $quote->id), [
            'note' => '  Weekly supply V156  ',
        ])->assertSessionHas('quote_status');
        $this->assertSame('Weekly supply V156', $quote->fresh()->note);

        // Ek-i spaced payload abar: already saved, stale error na.
        $this->post(route('quotes.details', $quote->id), [
            'note' => '  Weekly supply V156  ',
        ])->assertSessionHas('quote_status',
            'Quote note already saved.');

        // Lomba legacy note leading space shoho: exemption milbe.
        $longNote = str_repeat('a', 2100);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['note' => $longNote]);
        $this->post(route('quotes.details', $quote->id), [
            'note' => ' '.$longNote, 'amount' => '1250',
            'currency' => 'BDT',
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('quote_status');
        $this->assertSame($longNote, $quote->fresh()->note);
    }

    public function test_v156_product_rename_resubmit_no_duplicate_lead(): void
    {
        Mail::fake();
        $category = Category::create([
            'name' => 'Fruit V156', 'slug' => 'fruit-v156']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V156',
            'slug' => 'mango-v156', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V156',
            'email' => 'rename156@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());

        $product->update(['name' => 'Mango Premium V156']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v156_plus_id_same_owner_closed_quote_noop(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Plus V156');
        $quote = $this->quote(['assigned_to' => $sales->id,
            'status' => 'closed',
            'closed_at' => '2026-12-20 10:00:00']);

        $this->actingAs($sales)->post(route('quotes.assign', $quote->id), [
            'assigned_to' => '+'.$sales->id,
        ])->assertSessionHas('quote_status');
        $this->assertSame($sales->id, $quote->fresh()->assigned_to);
    }
}
