<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\GreetingReminder;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use App\Support\PhoneKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V197 Sales: landline bare local, duplicate nameKey, punctuation status, buyer-name separator search, UAE/Italy landline search. */
class V197SalesTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function quote(array $extra = []): QuoteRequest
    {
        return QuoteRequest::create(array_merge([
            'name' => 'Buyer V197', 'company' => 'Buyer Co V197',
            'email' => 'buyer197-'.uniqid().'@example.com',
            'country' => 'Malaysia', 'product_name' => 'Mango',
            'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
        ], $extra));
    }

    public function test_v197_landline_bare_local_whatsapp_call_and_dedupe(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Land V197');
        $cases = [
            // company, country, bare local, international digits
            ['Kuwait Co V197', 'Kuwait', '22345678', '96522345678'],
            ['Oman Co V197', 'Oman', '24123456', '96824123456'],
            ['Bahrain Co V197', 'Bahrain', '17123456', '97317123456'],
            ['Singapore Co V197', 'Singapore', '61234567', '6561234567'],
        ];
        foreach ($cases as [$company, $country, $phone, $intl]) {
            $this->quote([
                'company' => $company, 'country' => $country,
                'phone' => $phone, 'assigned_to' => $sales->id,
            ]);
            // Bare local ar international lekha ek-i dedupe key.
            $this->assertSame($intl,
                PhoneKey::canonical($phone, $country), $company);
            $this->assertSame($intl,
                PhoneKey::canonical('+'.$intl, $country), $company);
        }

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();
        foreach ($cases as [$company, $country, $phone, $intl]) {
            $row = collect($page->quotes)
                ->firstWhere('company', $company);
            $this->assertNotNull($row, $company);
            $this->assertSame($intl, $row['whatsapp'] ?? null, $company);
            $this->assertSame('+'.$intl, $row['tel'] ?? null, $company);
        }
    }

    public function test_v197_duplicate_hyphen_space_twin_blocked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Dup V197');
        $date = now('Asia/Dhaka')->addDays(5)->toDateString();
        $this->actingAs($sales);

        // Greeting store + update: hyphen/space naam ek-i.
        $this->post(route('greeting-reminders.store'), [
            'name' => 'Fresh-Buyer V197', 'type' => 'greeting',
            'remind_on' => $date, 'note' => 'Note V197',
        ])->assertSessionHas('sales_status');
        $other = GreetingReminder::create([
            'user_id' => $sales->id, 'name' => 'Other Buyer V197',
            'type' => 'greeting', 'remind_on' => $date,
            'note' => 'Note V197',
        ]);
        $this->post(route('greeting-reminders.update', $other->id), [
            'name' => 'Fresh Buyer V197', 'type' => 'greeting',
            'remind_on' => $date, 'note' => 'Note V197',
        ])->assertSessionHas('sales_error',
            'This reminder is already saved.');
        $this->assertSame('Other Buyer V197', $other->fresh()->name);

        $this->post(route('greeting-reminders.store'), [
            'name' => 'Fresh Buyer V197', 'type' => 'greeting',
            'remind_on' => $date, 'note' => 'Note V197',
        ])->assertSessionHas('sales_error',
            'This reminder is already saved.');
        $this->assertSame(2, GreetingReminder::count());

        // Quick task title hyphen/space twin.
        Task::create([
            'title' => 'Call-Fresh Buyer V197',
            'assigned_to' => $sales->id, 'assigned_by' => $sales->id,
            'status' => 'new',
        ]);
        $this->post(route('tasks.quick'), [
            'title' => 'Call Fresh Buyer V197',
            'assigned_to' => $sales->id,
        ])->assertSessionHas('task_error',
            'This open task is already saved for this person.');
        $this->assertSame(1, Task::count());

        // Price-note note hyphen/space twin.
        $category = Category::create(['name' => 'Fruit V197']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'Mango V197', 'is_active' => true]);
        PriceNote::create(['product_id' => $product->id,
            'note' => 'Price-High V197', 'created_by' => $sales->id]);
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Price High V197',
        ])->assertSessionHas('sales_error',
            'This price note is already saved.');
        $this->assertSame(1, PriceNote::count());
    }

    public function test_v197_punctuation_status_everywhere(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Punct V197');
        $category = Category::create(['name' => 'Fruit Punct V197']);
        $product = Product::create(['category_id' => $category->id,
            'name' => 'Okra V197', 'is_active' => true,
            'stock_status' => 'out_of_stock']);
        DB::table('products')->where('id', $product->id)
            ->update(['stock_status' => 'out of stock.']);

        $proofTask = Task::create([
            'title' => 'Proof Task V197', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'accepted',
        ]);
        DB::table('tasks')->where('id', $proofTask->id)
            ->update(['status' => 'accepted.']);
        $waitingTask = Task::create([
            'title' => 'Waiting Task V197', 'assigned_to' => $sales->id,
            'assigned_by' => $sales->id, 'status' => 'submitted',
            'due_at' => now()->subDay(),
        ]);
        DB::table('tasks')->where('id', $waitingTask->id)
            ->update(['status' => 'submitted.']);

        // Contact order: new age, read majhe, 'replied.' seshe.
        $read = ContactMessage::create([
            'name' => 'Read V197', 'email' => 'read197@example.com',
            'country' => 'Malaysia', 'subject' => 'Mango',
            'message' => 'Hi', 'status' => 'read',
        ]);
        $replied = ContactMessage::create([
            'name' => 'Replied V197', 'email' => 'replied197@example.com',
            'country' => 'Malaysia', 'subject' => 'Mango',
            'message' => 'Hi', 'status' => 'read',
        ]);
        DB::table('contact_messages')->where('id', $replied->id)
            ->update(['status' => 'replied.']);
        $new = ContactMessage::create([
            'name' => 'New V197', 'email' => 'new197@example.com',
            'country' => 'Malaysia', 'subject' => 'Mango',
            'message' => 'Hi', 'status' => 'new',
        ]);

        $closed = $this->quote([
            'company' => 'Closed Co V197', 'status' => 'closed',
            'assigned_to' => $sales->id,
        ]);
        $open = $this->quote([
            'company' => 'Open Co V197', 'status' => 'new',
            'assigned_to' => $sales->id,
        ]);

        // Stock key + calendar waiting punctuation shoho.
        $this->actingAs($sales);
        request()->query->replace([]);
        $tools = new SalesTools;
        $tools->mount();
        $row = collect($tools->products)
            ->firstWhere('id', $product->id);
        $this->assertNotNull($row);
        $this->assertSame('out_of_stock', $row['stock_status'] ?? null);
        $this->assertTrue($row['stock_known'] ?? false);
        $this->assertSame('Out of stock', $row['stock_label'] ?? null);
        $waitingTitles = array_column(
            $tools->calendar['Waiting for review'] ?? [], 'title');
        $this->assertContains('Waiting Task V197', $waitingTitles);
        $overdueTitles = array_column(
            $tools->calendar['Overdue'] ?? [], 'title');
        $this->assertNotContains('Waiting Task V197', $overdueTitles);

        // ?status=closed. filter + contact ordering.
        request()->query->replace(['status' => 'closed.']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame('closed', $page->statusFilter);
        $ids = array_column($page->quotes, 'id');
        $this->assertContains($closed->id, $ids);
        $this->assertNotContains($open->id, $ids);
        $this->assertSame([$new->id, $read->id, $replied->id],
            array_column($page->contacts, 'id'));

        // 'accepted.' task proof submit cholbe.
        $this->post(route('tasks.submit-proof', $proofTask->id), [
            'proof_note' => 'Done V197',
        ])->assertSessionHas('task_status',
            'Task submitted with proof.');
        $this->assertSame('submitted', $proofTask->fresh()->status);
    }

    public function test_v197_buyer_name_separator_search_locked_safe(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Name V197');
        $other = $this->staff(StaffRole::SalesManager, 'Sales Lock V197');
        $this->quote([
            'name' => 'Fresh-Buyer V197', 'company' => 'Own Co V197',
            'assigned_to' => $sales->id,
        ]);
        $this->quote([
            'name' => 'Locked-Buyer V197', 'company' => 'Locked Co V197',
            'assigned_to' => $other->id,
        ]);

        // Nijer buyer naam space diye khujle hyphen stored milbe.
        $this->actingAs($sales);
        request()->query->replace(['q' => 'Fresh Buyer']);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertContains('Own Co V197',
            array_column($page->quotes, 'company'));

        // Locked buyer naam diye oracle khulbe na.
        request()->query->replace(['q' => 'Locked Buyer']);
        $lockedPage = new SalesQuotes;
        $lockedPage->mount();
        $this->assertNotContains('Locked Co V197',
            array_column($lockedPage->quotes, 'company'));
    }

    public function test_v197_uae_italy_landline_intl_search(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Intl V197');
        $this->quote([
            'company' => 'UAE Land Co V197',
            'country' => 'United Arab Emirates',
            'phone' => '042345678', 'assigned_to' => $sales->id,
        ]);
        $this->quote([
            'company' => 'Italy Land Co V197', 'country' => 'Italy',
            'phone' => '061234567', 'assigned_to' => $sales->id,
        ]);
        $this->quote([
            'company' => 'UAE Mobile Co V197',
            'country' => 'United Arab Emirates',
            'phone' => '0501234567', 'assigned_to' => $sales->id,
        ]);
        $this->quote([
            'company' => 'Italy Mobile Co V197', 'country' => 'Italy',
            'phone' => '3123456789', 'assigned_to' => $sales->id,
        ]);

        $this->actingAs($sales);
        foreach ([
            '+97142345678' => 'UAE Land Co V197',
            '+39061234567' => 'Italy Land Co V197',
            // Mobile search ager motoi cholbe.
            '+971501234567' => 'UAE Mobile Co V197',
            '+393123456789' => 'Italy Mobile Co V197',
        ] as $q => $company) {
            request()->query->replace(['q' => $q]);
            $page = new SalesQuotes;
            $page->mount();
            $this->assertContains($company,
                array_column($page->quotes, 'company'),
                "Search '{$q}' milbe");
        }
    }
}
