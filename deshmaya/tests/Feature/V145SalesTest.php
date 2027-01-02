<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\RoleOverview;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\Category;
use App\Models\PriceNote;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V145 Sales: staff-name mask, search oracle, split reverse, task text, tel, duplicates. */
class V145SalesTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Fresh Imports',
            'email' => 'buyer145@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5,
            'unit' => 'kg', 'status' => 'new', 'phone' => '01712345678',
        ], $extra));
    }

    protected function product(string $name, string $slug): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'fruit-v145'],
            ['name' => 'Fruit V145', 'is_active' => true]);

        return Product::create([
            'category_id' => $category->id, 'name' => $name,
            'slug' => $slug, 'is_active' => true]);
    }

    public function test_v145_staff_name_contact_masked_everywhere(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Name V145');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Name V145');
        DB::table('users')->where('id', $owner->id)
            ->update(['name' => '01712345678']);
        $quote = $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'email' => 'locked145@example.com',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        $product = $this->product('Mango V145', 'mango-v145');
        PriceNote::create([
            'product_id' => $product->id, 'note' => 'Price 1250',
            'created_by' => $owner->id,
        ]);

        $this->actingAs($viewer);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertStringNotContainsString('01712345678',
            json_encode($page->owners));
        $row = collect($page->quotes)->firstWhere('id', $quote->id);
        $this->assertSame('Hidden', $row['owner']);
        $this->assertStringNotContainsString('01712345678', $row['lock_label']);
        $follow = collect($page->dueFollowUps)->firstWhere('id', $quote->id);
        $this->assertNotNull($follow);
        $this->assertSame('Hidden', $follow['owner']);

        $tools = new SalesTools;
        $tools->mount();
        $this->assertSame('Hidden', $tools->priceNotes[0]['by']);
        $productRow = collect($tools->products)->firstWhere('id', $product->id);
        $this->assertSame('Hidden', $productRow['price_note_by']);

        // Split: owner naam fragment + locked company fragment.
        $splitOwner = $this->staff(StaffRole::SalesManager, 'Split Owner V145');
        DB::table('users')->where('id', $splitOwner->id)
            ->update(['name' => '5678']);
        $splitQuote = $this->quote([
            'assigned_to' => $splitOwner->id, 'status' => 'quoted',
            'company' => '0171234', 'email' => 'split145@example.com',
        ]);
        $page = new SalesQuotes;
        $page->mount();
        $row = collect($page->quotes)->firstWhere('id', $splitQuote->id);
        $this->assertTrue($row['company'] === 'Hidden'
            || $row['owner'] === 'Hidden');
    }

    public function test_v145_search_separator_and_domain_not_locked_oracle(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Search V145');
        $owner = $this->staff(StaffRole::SalesManager, 'Owner Search V145');
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => '0171_234_5678',
            'product_name' => 'UniqueFruitV145',
            'email' => 'underscore145@example.com',
        ]);
        $this->quote([
            'assigned_to' => $owner->id, 'status' => 'quoted',
            'company' => 'buyer@gmail.com',
            'product_name' => 'UniqueMailFruitV145',
            'email' => 'domain145@example.com',
        ]);

        $this->actingAs($viewer)->get('/sales/quotes?q=0171_23')
            ->assertOk()->assertDontSee('UniqueFruitV145');
        $this->get('/sales/quotes?q=gmail.com')
            ->assertOk()->assertDontSee('UniqueMailFruitV145');
        // Owner nije ekhono pabe.
        $this->actingAs($owner)->get('/sales/quotes?q=0171_23')
            ->assertOk()->assertSee('UniqueFruitV145');
    }

    public function test_v145_split_contact_reverse_order_rejected(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Split V145');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Split V145');

        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'gmail.com', 'country' => 'Mango',
            'note' => 'john@', 'status' => 'planned',
        ])->assertSessionHas('sales_error',
            'Do not add phone or email in shipment details.');
        $this->assertSame(0, Shipment::count());

        $product = $this->product('gmail.com', 'gmail-v145');
        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'john@',
        ])->assertSessionHas('sales_error',
            'Do not put a phone number or email in a price note.');
        $this->assertSame(0, PriceNote::count());

        // Normal note ekhono save hobe.
        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Price up',
        ])->assertSessionHas('sales_status');
        $this->assertSame(1, PriceNote::count());
    }

    public function test_v145_legacy_task_title_brief_masked_home_and_calendar(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Task V145');
        $om = $this->staff(StaffRole::OperationManager, 'Manager Task V145');
        Task::create([
            'title' => 'Call 01712345678 today',
            'brief' => 'mail buyer@example.com please',
            'assigned_to' => $sales->id, 'assigned_by' => $om->id,
            'status' => 'new', 'priority' => 'normal',
            'due_at' => now()->addDay(),
        ]);

        $this->actingAs($sales);
        $home = new RoleOverview;
        $home->mount();
        $this->assertStringNotContainsString('01712345678',
            json_encode($home->myTasks));
        $this->assertStringNotContainsString('buyer@example.com',
            json_encode($home->myTasks));
        $this->assertStringContainsString('Call', $home->myTasks[0]['title']);

        $tools = new SalesTools;
        $tools->mount();
        $this->assertStringNotContainsString('01712345678',
            json_encode($tools->calendar));
    }

    public function test_v145_tel_strips_trunk_zero_like_whatsapp(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Tel V145');
        $bd = $this->quote(['assigned_to' => $sales->id,
            'phone' => '+880 01712345678', 'email' => 'bd145@example.com']);
        $uk = $this->quote(['assigned_to' => $sales->id,
            'phone' => '+44 07700 900123', 'email' => 'uk145@example.com']);
        $sg = $this->quote(['assigned_to' => $sales->id,
            'phone' => '+65 091234567', 'email' => 'sg145@example.com']);

        $this->actingAs($sales);
        $page = new SalesQuotes;
        $page->mount();
        $rows = array_column($page->quotes, null, 'id');
        $this->assertSame('+8801712345678', $rows[$bd->id]['tel']);
        $this->assertSame('+447700900123', $rows[$uk->id]['tel']);
        $this->assertNull($rows[$sg->id]['tel']);
        $this->assertSame('8801712345678', $rows[$bd->id]['whatsapp']);
    }

    public function test_v145_duplicate_names_case_space_get_id(): void
    {
        $viewer = $this->staff(StaffRole::SalesManager, 'Viewer Dup V145');
        $one = $this->staff(StaffRole::SalesManager, 'Rahim Uddin');
        $two = $this->staff(StaffRole::SalesManager, 'Rahim Two V145');
        DB::table('users')->where('id', $two->id)
            ->update(['name' => ' rahim uddin ']);
        $first = $this->product('Mango Dup V145', 'mango-dup-v145');
        $second = $this->product('Papaya Dup V145', 'papaya-dup-v145');
        DB::table('products')->where('id', $second->id)
            ->update(['name' => ' mango dup v145']);

        $this->actingAs($viewer);
        $page = new SalesQuotes;
        $page->mount();
        $owners = array_column($page->owners, 'name', 'id');
        $this->assertStringEndsWith(' #'.$one->id, $owners[$one->id]);
        $this->assertStringEndsWith(' #'.$two->id, $owners[$two->id]);

        $tools = new SalesTools;
        $tools->mount();
        $options = array_column($tools->productOptions, 'name', 'id');
        $this->assertStringEndsWith(' #'.$first->id, $options[$first->id]);
        $this->assertStringEndsWith(' #'.$second->id, $options[$second->id]);
    }

    public function test_v145_price_note_null_created_at_duplicate_blocked(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Note V145');
        $product = $this->product('Mango Note V145', 'mango-note-v145');
        $note = PriceNote::create([
            'product_id' => $product->id, 'note' => 'Mango 1250',
            'created_by' => $sales->id,
        ]);
        DB::table('price_notes')->where('id', $note->id)
            ->update(['created_at' => null]);

        $this->actingAs($sales)->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Mango 1250',
        ])->assertSessionHas('sales_error',
            'This price note is already saved.');
        $this->assertSame(1, PriceNote::count());

        $this->post(route('price-notes.store'), [
            'product_id' => $product->id, 'note' => 'Mango 1300',
        ])->assertSessionHas('sales_status');
        $this->assertSame(2, PriceNote::count());
    }
}
