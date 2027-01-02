<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Admin\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Admin\Resources\ContactMessages\Pages\ViewContactMessage;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ListQuoteRequests;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ViewQuoteRequest;
use App\Filament\Exports\ContactMessageExporter;
use App\Filament\Exports\QuoteRequestExporter;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** V155 Sales: admin lock/future/no-op, bulk delete, price-note null, closed assign, greeting gate, exporter/infolist, legacy casing. */
class V155SalesTest extends TestCase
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
        $admin = User::factory()->create(['name' => 'Admin V155']);
        $admin->forceFill(['is_admin' => true, 'is_active' => true])->save();
        Filament::setCurrentPanel('admin');

        return $admin;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V155',
            'email' => 'buyer155@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    protected function contact(array $extra = []): ContactMessage
    {
        return ContactMessage::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V155',
            'email' => 'contact155@example.com',
            'country' => 'United Kingdom', 'subject' => 'Enquiry',
            'message' => 'Hello', 'status' => 'new',
        ], $extra));
    }

    public function test_v155_admin_future_quote_and_contact_rejected(): void
    {
        $admin = $this->admin();
        $quote = $this->quote();
        $contact = $this->contact();
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['created_at' => now()->addDay()]);
        DB::table('contact_messages')->where('id', $contact->id)
            ->update(['created_at' => now()->addDay()]);

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $quote,
                data: ['status' => QuoteRequest::STATUS_QUOTED])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->callTableAction('update_status', $contact,
                data: ['status' => ContactMessage::STATUS_REPLIED])
            ->assertHasNoTableActionErrors();

        // Sales path er motoi future row claim/close hobe na.
        $this->assertSame('new', $quote->fresh()->status);
        $this->assertNull($quote->fresh()->assigned_to);
        $this->assertSame('new', $contact->fresh()->status);
        $this->assertNull($contact->fresh()->handled_by);
        $this->assertNull($contact->fresh()->read_at);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_v155_admin_no_effective_change_skips_audit(): void
    {
        $admin = $this->admin();
        $owner = $this->staff(StaffRole::SalesManager, 'Owner V155');
        $quote = $this->quote(['assigned_to' => $owner->id,
            'status' => 'reviewing']);
        $contact = $this->contact(['handled_by' => $owner->id,
            'status' => 'read', 'read_at' => '2026-12-20 10:00:00']);
        $legacy = $this->quote(['assigned_to' => $owner->id,
            'status' => 'closed', 'closed_at' => '2026-12-20 10:00:00',
            'email' => 'legacy155@example.com']);
        DB::table('quote_requests')->where('id', $legacy->id)
            ->update(['status' => ' Closed ']);
        $stamp = '2026-12-01 09:00:00';
        DB::table('quote_requests')
            ->whereIn('id', [$quote->id, $legacy->id])
            ->update(['updated_at' => $stamp]);
        DB::table('contact_messages')->where('id', $contact->id)
            ->update(['updated_at' => $stamp]);

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $quote,
                data: ['status' => QuoteRequest::STATUS_REVIEWING])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $legacy,
                data: ['status' => QuoteRequest::STATUS_CLOSED])
            ->assertHasNoTableActionErrors();
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->callTableAction('update_status', $contact,
                data: ['status' => ContactMessage::STATUS_READ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(0, AuditLog::count());
        $this->assertSame($stamp,
            $quote->fresh()->updated_at->format('Y-m-d H:i:s'));
        $this->assertSame($stamp,
            $legacy->fresh()->updated_at->format('Y-m-d H:i:s'));
        $this->assertSame($stamp,
            $contact->fresh()->updated_at->format('Y-m-d H:i:s'));

        // Asol change hole update + audit ekhono hobe.
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $quote,
                data: ['status' => QuoteRequest::STATUS_QUOTED])
            ->assertHasNoTableActionErrors();
        $this->assertSame('quoted', $quote->fresh()->status);
        $this->assertSame($owner->id, $quote->fresh()->assigned_to);
        $this->assertSame(1, AuditLog::where('action',
            'quote.status_updated')->count());
    }

    public function test_v155_admin_lead_tables_have_no_bulk_delete(): void
    {
        $admin = $this->admin();
        $this->quote();
        $this->contact();

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->assertTableBulkActionDoesNotExist('delete');
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->assertTableBulkActionDoesNotExist('delete');

        $this->assertSame(1, QuoteRequest::count());
        $this->assertSame(1, ContactMessage::count());
    }

    public function test_v155_price_note_null_latest_only_blocks(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Note V155');
        $product = Product::factory()->create([
            'name' => 'Mango V155', 'is_active' => true]);
        $null = PriceNote::create(['product_id' => $product->id,
            'note' => 'Mango price up', 'created_by' => $sales->id]);
        DB::table('price_notes')->where('id', $null->id)
            ->update(['created_at' => null, 'updated_at' => null]);

        // Null note-i latest hole hubohu twin block hobe.
        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Mango price up',
        ])->assertSessionHas('sales_error');
        $this->assertSame(1, PriceNote::count());

        // Notun dated note ashle null note ar latest na —
        // same price abar deya jabe.
        $dated = PriceNote::create(['product_id' => $product->id,
            'note' => 'Mango price down', 'created_by' => $sales->id]);
        DB::table('price_notes')->where('id', $dated->id)
            ->update(['created_at' => now()->subDays(2)]);
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Mango price up',
        ])->assertSessionHas('sales_status')
            ->assertSessionHasNoErrors();
        $this->assertSame(3, PriceNote::count());

        // Porer null note latest hole ager null text o
        // abar deya jabe; future note latest na.
        $okra = Product::factory()->create([
            'name' => 'Okra V155', 'is_active' => true]);
        foreach (['Okra price up', 'Okra price down'] as $text) {
            $note = PriceNote::create(['product_id' => $okra->id,
                'note' => $text, 'created_by' => $sales->id]);
            DB::table('price_notes')->where('id', $note->id)
                ->update(['created_at' => null, 'updated_at' => null]);
        }
        $this->post(route('price-notes.store'), [
            'product_id' => $okra->id, 'note' => 'Okra price up',
        ])->assertSessionHas('sales_status');

        $chilli = Product::factory()->create([
            'name' => 'Chilli V155', 'is_active' => true]);
        $nullChilli = PriceNote::create(['product_id' => $chilli->id,
            'note' => 'Chilli price up', 'created_by' => $sales->id]);
        DB::table('price_notes')->where('id', $nullChilli->id)
            ->update(['created_at' => null, 'updated_at' => null]);
        $future = PriceNote::create(['product_id' => $chilli->id,
            'note' => 'Chilli price down', 'created_by' => $sales->id]);
        DB::table('price_notes')->where('id', $future->id)
            ->update(['created_at' => now()->addDay()]);
        $this->post(route('price-notes.store'), [
            'product_id' => $chilli->id, 'note' => 'Chilli price up',
        ])->assertSessionHas('sales_error');
    }

    public function test_v155_manager_closed_trashed_owner_already_set(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM V155');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales V155');
        $owner = $this->staff(StaffRole::SalesManager, 'Closer V155');
        $quote = $this->quote(['assigned_to' => $owner->id,
            'status' => 'closed', 'closed_at' => '2026-12-20 10:00:00']);
        $owner->delete();

        $this->actingAs($om)->post(route('quotes.assign', $quote), [
            'assigned_to' => $owner->id,
        ])->assertSessionHas('quote_status',
            'Owner already set — nothing changed.')
            ->assertSessionHasNoErrors();
        $this->assertSame($owner->id, $quote->fresh()->assigned_to);
        $this->assertSame(0, AuditLog::count());

        // Sales er closed-lock ager motoi thakbe.
        $this->actingAs($sales)->post(route('quotes.assign', $quote), [
            'assigned_to' => $owner->id,
        ])->assertSessionHas('quote_error',
            'Closed quote is locked; ask OM.');
        $this->assertSame($owner->id, $quote->fresh()->assigned_to);
    }

    public function test_v155_greeting_reminders_sales_gate_only(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V155');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Greet V155');
        $payload = [
            'name' => 'Buyer Greet V155',
            'remind_on' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'type' => 'birthday',
        ];
        $own = GreetingReminder::create($payload + ['user_id' => $bd->id]);

        $this->actingAs($bd)->post(route('greeting-reminders.store'),
            array_merge($payload, ['name' => 'Other Buyer V155']))
            ->assertSessionHas('sales_error');
        $this->post(route('greeting-reminders.delete', $own->id))
            ->assertSessionHas('sales_error');
        $this->assertSame(1, GreetingReminder::count());

        $this->actingAs($sales)->post(route('greeting-reminders.store'),
            $payload)->assertSessionHas('sales_status')
            ->assertSessionHasNoErrors();
        $mine = GreetingReminder::where('user_id', $sales->id)
            ->firstOrFail();
        $this->post(route('greeting-reminders.delete', $mine->id))
            ->assertSessionHas('sales_status');
        $this->assertSame(1, GreetingReminder::count());
    }

    public function test_v155_exporter_pipeline_columns(): void
    {
        $quoteNames = array_map(
            fn ($column) => $column->getName(),
            QuoteRequestExporter::getColumns());
        foreach (['assigned_to', 'owner_name', 'note', 'amount',
            'currency', 'follow_up_at', 'closed_at'] as $name) {
            $this->assertContains($name, $quoteNames);
        }

        $contactNames = array_map(
            fn ($column) => $column->getName(),
            ContactMessageExporter::getColumns());
        $this->assertContains('handled_by', $contactNames);
        $this->assertContains('handler_name', $contactNames);
    }

    public function test_v155_infolist_pipeline_fields(): void
    {
        $admin = $this->admin();
        $owner = $this->staff(StaffRole::SalesManager, 'Pipeline Owner V155');
        $quote = $this->quote(['assigned_to' => $owner->id,
            'status' => 'quoted', 'note' => 'Buyer wants weekly supply',
            'amount' => 1200, 'currency' => 'USD',
            'follow_up_at' => '2027-01-05']);
        $contact = $this->contact(['handled_by' => $owner->id,
            'status' => 'read', 'read_at' => '2026-12-20 10:00:00']);

        Livewire::actingAs($admin)
            ->test(ViewQuoteRequest::class, ['record' => $quote->id])
            ->assertSee('Assigned owner')
            ->assertSee('Pipeline Owner V155')
            ->assertSee('Buyer wants weekly supply')
            ->assertSee('USD')
            ->assertSee('Follow up')
            ->assertSee('Closed');
        Livewire::actingAs($admin)
            ->test(ViewContactMessage::class, ['record' => $contact->id])
            ->assertSee('Handled by')
            ->assertSee('Pipeline Owner V155');
    }

    public function test_v155_legacy_status_filter_and_fill_form(): void
    {
        $admin = $this->admin();
        $legacyQuote = $this->quote(['status' => 'quoted']);
        $normalQuote = $this->quote(['status' => 'quoted',
            'email' => 'normal155@example.com']);
        $newQuote = $this->quote(['email' => 'new155@example.com']);
        DB::table('quote_requests')->where('id', $legacyQuote->id)
            ->update(['status' => ' Quoted ']);

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->filterTable('status', QuoteRequest::STATUS_QUOTED)
            ->assertCanSeeTableRecords([$legacyQuote, $normalQuote])
            ->assertCanNotSeeTableRecords([$newQuote]);
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->mountTableAction('update_status', $legacyQuote)
            ->assertTableActionDataSet(
                ['status' => QuoteRequest::STATUS_QUOTED]);

        $legacyContact = $this->contact(['status' => 'replied',
            'read_at' => '2026-12-20 10:00:00']);
        $normalContact = $this->contact(['status' => 'replied',
            'read_at' => '2026-12-20 10:00:00',
            'email' => 'normalc155@example.com']);
        $newContact = $this->contact(
            ['email' => 'newc155@example.com']);
        DB::table('contact_messages')->where('id', $legacyContact->id)
            ->update(['status' => ' Replied ']);

        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->filterTable('status', ContactMessage::STATUS_REPLIED)
            ->assertCanSeeTableRecords([$legacyContact, $normalContact])
            ->assertCanNotSeeTableRecords([$newContact]);
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->mountTableAction('update_status', $legacyContact)
            ->assertTableActionDataSet(
                ['status' => ContactMessage::STATUS_REPLIED]);
    }
}
