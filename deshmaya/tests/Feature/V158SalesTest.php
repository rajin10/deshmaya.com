<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Admin\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Admin\Resources\QuoteRequests\Pages\ListQuoteRequests;
use App\Filament\Admin\Widgets\LatestSubmissions;
use App\Filament\Admin\Widgets\SubmissionStats;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\AuditLog;
use App\Models\BlogSubmission;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Support\StaleStamp;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** V158 Sales: latest widget null/future, price-note reversion, admin stale guard, tel guard, stats count, table sort, quote-form duplicate name. */
class V158SalesTest extends TestCase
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
        $admin = User::factory()->create(['name' => 'Admin V158']);
        $admin->forceFill(['is_admin' => true, 'is_active' => true])->save();
        Filament::setCurrentPanel('admin');

        return $admin;
    }

    protected function product(string $name): Product
    {
        $category = Category::create(['name' => 'Cat V158 '.uniqid()]);

        return Product::create([
            'category_id' => $category->id, 'name' => $name,
            'is_active' => true,
        ]);
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V158',
            'email' => 'buyer158@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'quantity' => 5, 'unit' => 'kg', 'status' => 'new',
            'phone' => '01712345678',
        ], $extra));
    }

    protected function contact(array $extra = []): ContactMessage
    {
        return ContactMessage::create(array_merge([
            'name' => 'Buyer', 'company' => 'Fresh Imports V158',
            'email' => 'contact158@example.com',
            'country' => 'United Kingdom', 'subject' => 'Enquiry',
            'message' => 'Hello', 'status' => 'new',
        ], $extra));
    }

    protected function blog(array $extra = []): BlogSubmission
    {
        return BlogSubmission::create(array_merge([
            'title' => 'Story V158', 'author_name' => 'Guest Writer',
            'author_email' => 'guest158@example.com',
            'excerpt' => 'Excerpt', 'body' => 'Body',
            'journal_image_key' => 'sourcing', 'status' => 'pending',
        ], $extra));
    }

    public function test_v158_latest_submissions_null_last_future_excluded(): void
    {
        $admin = $this->admin();
        $dated = $this->contact(['name' => 'Dated Contact V158',
            'email' => 'dated158@example.com']);
        $recent = $this->quote(['name' => 'Recent Quote V158',
            'email' => 'recent158@example.com']);
        $nullContact = $this->contact(['name' => 'Null Contact V158',
            'email' => 'null158@example.com']);
        $nullBlog = $this->blog(['title' => 'Null Blog V158']);
        $futureContact = $this->contact(['name' => 'Future Contact V158',
            'email' => 'futurec158@example.com']);
        $futureQuote = $this->quote(['name' => 'Future Quote V158',
            'email' => 'futureq158@example.com']);
        $futureBlog = $this->blog(['title' => 'Future Blog V158',
            'author_email' => 'futureb158@example.com']);
        DB::table('contact_messages')->where('id', $dated->id)
            ->update(['created_at' => now()->subHours(2)]);
        DB::table('quote_requests')->where('id', $recent->id)
            ->update(['created_at' => now()->subHour()]);
        DB::table('contact_messages')->where('id', $nullContact->id)
            ->update(['created_at' => null]);
        DB::table('blog_submissions')->where('id', $nullBlog->id)
            ->update(['created_at' => null]);
        DB::table('contact_messages')->where('id', $futureContact->id)
            ->update(['created_at' => now()->addDay()]);
        DB::table('quote_requests')->where('id', $futureQuote->id)
            ->update(['created_at' => now()->addDay()]);
        DB::table('blog_submissions')->where('id', $futureBlog->id)
            ->update(['created_at' => now()->addDay()]);

        $method = new \ReflectionMethod(
            LatestSubmissions::class, 'getViewData');
        $method->setAccessible(true);
        $rows = $method->invoke(new LatestSubmissions)['submissions'];
        $names = $rows->pluck('name')->all();
        $this->assertSame(
            ['Recent Quote V158', 'Dated Contact V158'],
            array_slice($names, 0, 2));
        // Null date sese, future ekdom nai.
        $this->assertEqualsCanonicalizing(
            ['Null Contact V158', 'Guest Writer'],
            array_slice($names, 2));
        $this->assertNull($rows->last()['created_at']);

        // Blade o null date te crash korbe na.
        $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertSee('Null Contact V158')
            ->assertDontSee('Future Contact V158')
            ->assertDontSee('Future Quote V158')
            ->assertDontSee('Future Blog V158');
    }

    public function test_v158_price_note_reversion_same_day_allowed(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Note V158');
        $product = $this->product('Mango Note V158');
        $post = fn (string $note) => $this->actingAs($sales)
            ->post(route('price-notes.store'), [
                'product_id' => $product->id, 'note' => $note,
            ]);

        // A -> A blocked, A -> B -> A firte parbe, tarpor
        // A abar blocked (ekhon A-i latest).
        $post('Mango price steady')->assertSessionHas('sales_status');
        $post('Mango price steady')->assertSessionHas('sales_error');
        $post('Mango price up')->assertSessionHas('sales_status');
        $post('Mango price steady')->assertSessionHas('sales_status');
        $post('Mango price steady')->assertSessionHas('sales_error');
        $this->assertSame(3, PriceNote::where(
            'product_id', $product->id)->count());
    }

    public function test_v158_price_note_future_match_does_not_block(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Future V158');
        $product = $this->product('Papaya Note V158');
        $future = PriceNote::create(['product_id' => $product->id,
            'note' => 'Papaya price steady', 'created_by' => $sales->id]);
        DB::table('price_notes')->where('id', $future->id)
            ->update(['created_at' => now()->addDay()]);

        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Papaya price steady',
        ])->assertSessionHas('sales_status');
        // Ekhon dated note-i latest non-future — abar blocked.
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Papaya price steady',
        ])->assertSessionHas('sales_error');
        $this->assertSame(2, PriceNote::where(
            'product_id', $product->id)->count());
    }

    public function test_v158_admin_update_status_stale_guard(): void
    {
        $admin = $this->admin();
        $quote = $this->quote();
        $contact = $this->contact();

        // fillForm stamp capture kore.
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->mountTableAction('update_status', $quote)
            ->assertTableActionDataSet([
                'status' => QuoteRequest::STATUS_NEW,
                'expected_updated_at' => StaleStamp::make(
                    $quote->fresh(), StaleStamp::QUOTE),
            ]);
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->mountTableAction('update_status', $contact)
            ->assertTableActionDataSet([
                'status' => ContactMessage::STATUS_NEW,
                'expected_updated_at' => StaleStamp::make(
                    $contact->fresh(), StaleStamp::CONTACT),
            ]);

        $quoteStamp = StaleStamp::make($quote->fresh(), StaleStamp::QUOTE);
        $contactStamp = StaleStamp::make(
            $contact->fresh(), StaleStamp::CONTACT);
        // Modal kholar pore onno keu change koreche.
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => 'reviewing']);
        DB::table('contact_messages')->where('id', $contact->id)
            ->update(['status' => 'read',
                'read_at' => '2026-12-20 10:00:00']);

        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $quote, data: [
                'status' => QuoteRequest::STATUS_QUOTED,
                'expected_updated_at' => $quoteStamp,
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified(
                'This quote changed. Refresh the page, then save again.');
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->callTableAction('update_status', $contact, data: [
                'status' => ContactMessage::STATUS_REPLIED,
                'expected_updated_at' => $contactStamp,
            ])
            ->assertHasNoTableActionErrors()
            ->assertNotified(
                'This message changed. Refresh the page, then save again.');

        $this->assertSame('reviewing', $quote->fresh()->status);
        $this->assertSame('read', $contact->fresh()->status);
        $this->assertSame(0, AuditLog::count());

        // Fresh stamp hole save ekhono hobe.
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->callTableAction('update_status', $quote->fresh(), data: [
                'status' => QuoteRequest::STATUS_QUOTED,
                'expected_updated_at' => StaleStamp::make(
                    $quote->fresh(), StaleStamp::QUOTE),
            ])->assertHasNoTableActionErrors();
        $this->assertSame('quoted', $quote->fresh()->status);
    }

    public function test_v158_tel_uses_whatsapp_length_guards(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Tel V158');
        $mk = fn (string $phone, string $email) => $this->quote([
            'assigned_to' => $sales->id, 'phone' => $phone,
            'email' => $email]);
        $bdShort = $mk('+880 171234567', 'bdshort158@example.com');
        $bdPrefix = $mk('+880 1212345678', 'bdprefix158@example.com');
        $ukShort = $mk('+44 7700 90012', 'ukshort158@example.com');
        $indiaLong = $mk('+91 98765 432100', 'indialong158@example.com');
        $nanpArea = $mk('+1 123 456 7890', 'nanparea158@example.com');
        $nanpExchange = $mk('+1 212 156 7890', 'nanpex158@example.com');
        $ukExt = $mk('+44 7700 900123 ext 89', 'ukext158@example.com');
        $bdOk = $mk('+880 1712 345678', 'bdok158@example.com');
        $nanpOk = $mk('+1 212 555 7890', 'nanpok158@example.com');

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $rows = array_column($page->quotes, null, 'id');
        foreach ([$bdShort, $bdPrefix, $ukShort, $indiaLong,
            $nanpArea, $nanpExchange] as $bad) {
            $this->assertNull($rows[$bad->id]['tel']);
            $this->assertNull($rows[$bad->id]['whatsapp']);
        }
        // Extension ;ext= ager motoi thakbe.
        $this->assertSame('+447700900123;ext=89', $rows[$ukExt->id]['tel']);
        $this->assertSame('+8801712345678', $rows[$bdOk->id]['tel']);
        $this->assertSame('+12125557890', $rows[$nanpOk->id]['tel']);
    }

    public function test_v158_submission_stats_legacy_casing_and_future(): void
    {
        $legacyContact = $this->contact(['email' => 'legacyc158@example.com']);
        $nullContact = $this->contact(['email' => 'nullc158@example.com']);
        $futureContact = $this->contact(['email' => 'futurec2-158@example.com']);
        $this->contact(['email' => 'read158@example.com', 'status' => 'read']);
        $legacyQuote = $this->quote(['email' => 'legacyq158@example.com']);
        $futureQuote = $this->quote(['email' => 'futureq2-158@example.com']);
        $legacyBlog = $this->blog(['author_email' => 'legacyb158@example.com']);
        $futureBlog = $this->blog(['author_email' => 'futureb2-158@example.com']);
        DB::table('contact_messages')->where('id', $legacyContact->id)
            ->update(['status' => ' New ']);
        DB::table('contact_messages')->where('id', $nullContact->id)
            ->update(['created_at' => null]);
        DB::table('contact_messages')->where('id', $futureContact->id)
            ->update(['created_at' => now()->addDay()]);
        DB::table('quote_requests')->where('id', $legacyQuote->id)
            ->update(['status' => 'NEW']);
        DB::table('quote_requests')->where('id', $futureQuote->id)
            ->update(['created_at' => now()->addDay()]);
        DB::table('blog_submissions')->where('id', $legacyBlog->id)
            ->update(['status' => ' Pending ']);
        DB::table('blog_submissions')->where('id', $futureBlog->id)
            ->update(['created_at' => now()->addDay()]);

        $method = new \ReflectionMethod(SubmissionStats::class, 'getStats');
        $method->setAccessible(true);
        $values = array_map(
            fn ($stat) => $stat->getValue(),
            $method->invoke(new SubmissionStats));
        // Contact: legacy + null = 2 (future/read bad).
        // Quote: legacy = 1 (future bad). Blog: legacy = 1.
        $this->assertSame([2, 1, 1], $values);
    }

    public function test_v158_admin_lead_tables_stable_default_sort(): void
    {
        $admin = $this->admin();
        $q1 = $this->quote(['email' => 'q1-158@example.com']);
        $q2 = $this->quote(['email' => 'q2-158@example.com']);
        $q3 = $this->quote(['email' => 'q3-158@example.com']);
        DB::table('quote_requests')->whereIn('id', [$q1->id, $q2->id])
            ->update(['created_at' => '2026-12-30 10:00:00']);
        DB::table('quote_requests')->where('id', $q3->id)
            ->update(['created_at' => '2026-12-29 10:00:00']);
        $c1 = $this->contact(['email' => 'c1-158@example.com']);
        $c2 = $this->contact(['email' => 'c2-158@example.com']);
        $c3 = $this->contact(['email' => 'c3-158@example.com']);
        DB::table('contact_messages')->whereIn('id', [$c1->id, $c2->id])
            ->update(['created_at' => '2026-12-30 10:00:00']);
        DB::table('contact_messages')->where('id', $c3->id)
            ->update(['created_at' => '2026-12-29 10:00:00']);

        // Ek-i second e boro id age, purono date sese —
        // id boro holeo na.
        Livewire::actingAs($admin)->test(ListQuoteRequests::class)
            ->assertCanSeeTableRecords([$q2, $q1, $q3], inOrder: true);
        Livewire::actingAs($admin)->test(ListContactMessages::class)
            ->assertCanSeeTableRecords([$c2, $c1, $c3], inOrder: true);
    }

    public function test_v158_quote_form_duplicate_name_variants_get_id(): void
    {
        $a = $this->product('Mango V158');
        $b = $this->product(' mango v158 ');
        $c = $this->product('Mango  V158');
        $unique = $this->product('Papaya V158');

        $this->get(route('request-quote'))->assertOk()
            ->assertSee('Mango V158 #'.$a->id)
            ->assertSee('mango v158 #'.$b->id)
            ->assertSee('Mango  V158 #'.$c->id)
            ->assertSee('Papaya V158')
            ->assertDontSee('Papaya V158 #'.$unique->id);
    }
}
