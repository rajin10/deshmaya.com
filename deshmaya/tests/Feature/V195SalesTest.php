<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Filament\Staff\Pages\SalesTools;
use App\Models\QuoteRequest;
use App\Models\SalesTarget;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V195 Sales: punctuation status SQL, search separator, China/Russia phone, shipment NBSP twin, padded target month. */
class V195SalesTest extends TestCase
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
            'name' => 'Buyer V195', 'company' => 'Buyer Co V195',
            'email' => 'buyer195-'.uniqid().'@example.com',
            'country' => 'Malaysia', 'product_name' => 'Mango',
            'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
        ], $extra));
    }

    public function test_v195_closed_dot_quote_counted_and_not_searchable(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Dot V195');
        $quote = $this->quote([
            'company' => 'Secret Dot Co V195',
            'email' => 'secretdot195@example.com',
            'status' => 'closed',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['status' => 'closed.']);

        // 'closed.' SQL eo closed — count e asbe, follow-up
        // e na, secret email search e onno Sales pabe na.
        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();
        $this->assertSame(1, $page->counts['closed'] ?? 0);
        $this->assertSame(0, $page->followUpTotal);

        request()->query->replace(['q' => 'secretdot195']);
        $searchPage = new SalesQuotes;
        $searchPage->mount();
        $this->assertNotContains('Secret Dot Co V195',
            array_column($searchPage->quotes, 'company'));
    }

    public function test_v195_search_separator_variant_matches(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Sep V195');
        $this->quote([
            'company' => 'Fresh-Foods Ltd V195',
            'product_name' => 'Pointed-Gourd',
            'country' => 'United-Kingdom',
            'assigned_to' => $sales->id,
        ]);

        // Space diye search e hyphen stored milbe.
        $this->actingAs($sales);
        foreach (['Fresh Foods', 'pointed gourd', 'United Kingdom'] as $q) {
            request()->query->replace(['q' => $q]);
            $page = new SalesQuotes;
            $page->mount();
            $this->assertContains('Fresh-Foods Ltd V195',
                array_column($page->quotes, 'company'),
                "Search '{$q}' milbe");
        }
    }

    public function test_v195_china_russia_local_whatsapp(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Phone V195');
        $this->quote([
            'company' => 'China Co V195', 'country' => 'China',
            'phone' => '13912345678', 'assigned_to' => $sales->id,
        ]);
        $this->quote([
            'company' => 'Russia Co V195', 'country' => 'Russia',
            'phone' => '89161234567', 'assigned_to' => $sales->id,
        ]);

        // Bare local number vul desher WhatsApp hobe na.
        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();
        $china = collect($page->quotes)
            ->firstWhere('company', 'China Co V195');
        $russia = collect($page->quotes)
            ->firstWhere('company', 'Russia Co V195');
        $this->assertSame('8613912345678', $china['whatsapp'] ?? null);
        $this->assertSame('79161234567', $russia['whatsapp'] ?? null);
    }

    public function test_v195_shipment_nbsp_twin_duplicate_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Ship V195');
        $eta = now('Asia/Dhaka')->addDays(7)->toDateString();
        $shipment = Shipment::create([
            'product' => 'Green Chilli', 'product_name' => 'Green Chilli',
            'country' => 'Malaysia', 'destination' => 'Malaysia',
            'status' => 'planned', 'eta' => $eta,
            'note' => 'Lot A V195', 'created_by' => $om->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)->update([
            'product' => "\u{00A0}", 'country' => "\u{00A0}",
        ]);

        // NBSP twin real product/country lukabe na —
        // duplicate consignment atke jabe.
        $this->actingAs($om)->post(route('shipments.store'), [
            'product' => 'Green Chilli', 'country' => 'Malaysia',
            'status' => 'planned', 'eta' => $eta, 'note' => 'Lot A V195',
        ])->assertSessionHas('sales_error',
            'This shipment is already saved.');
        $this->assertSame(1, Shipment::count());
    }

    public function test_v195_padded_sales_target_month_no_duplicate(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Target V195');
        $month = now('Asia/Dhaka')->format('Y-m');
        $target = SalesTarget::create([
            'user_id' => $sales->id, 'month' => $month,
            'target_quotes' => 10,
        ]);
        DB::table('sales_targets')->where('id', $target->id)
            ->update(['month' => "\u{00A0}".$month]);

        // Padded month page e dekhabe, save e duplicate na.
        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesTools;
        $page->mount();
        $this->assertSame(10, $page->target['target_quotes'] ?? 0);

        $this->post(route('sales-target.store'),
            ['target_quotes' => 25, 'month' => $month])
            ->assertSessionHas('sales_status');
        $this->assertSame(1, SalesTarget::count());
        $this->assertSame(25, $target->fresh()->target_quotes);
        $this->assertSame($month, $target->fresh()->month);
    }
}
