<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\SalesQuotes;
use App\Models\BdTarget;
use App\Models\Category;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\ExportImportService;
use App\Support\TextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** V210: role/code punctuation, single-digit month, double-dot email. */
class V210DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v210_observer_semicolon_not_in_read_receipts(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Receipt V210');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Receipt V210');
        $watcher = $this->staff(StaffRole::Creative, 'Watcher Receipt V210');
        $service = app(ConversationService::class);
        $broadcast = $service->broadcast($om, 'all', null,
            'Packing list ready V210', 'Announcement');
        // Legacy observer row punctuation shoho — receipt
        // total e dhuke "keu pore nai" dekhaito.
        $broadcast->participantRows()
            ->where('user_id', $watcher->id)
            ->update(['role' => 'observer;']);

        $ids = $service->readReceipts($broadcast)
            ->map(fn ($r) => $r['user']->id)->all();
        $this->assertContains($worker->id, $ids);
        $this->assertNotContains($watcher->id, $ids);
    }

    public function test_v210_sales_owner_role_semicolon_in_owner_list(): void
    {
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Owner V210');
        $other = $this->staff(StaffRole::SalesManager, 'Other Owner V210');
        DB::table('users')->where('id', $other->id)
            ->update(['role' => 'sales_manager;']);

        $this->actingAs($sales);
        request()->query->replace([]);
        $page = new SalesQuotes;
        $page->mount();

        $this->assertContains($other->id,
            array_column($page->owners, 'id'));
    }

    public function test_v210_bd_target_single_digit_month_no_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Month V210');
        // Samner 12 month er moddhe 1-9 month nao.
        $month = collect(range(0, 12))
            ->map(fn ($i) => now('Asia/Dhaka')->startOfMonth()->addMonths($i))
            ->first(fn ($d) => (int) $d->format('n') <= 9)
            ->format('Y-m');
        $legacy = preg_replace('/-0(\d)$/', '-$1', $month);
        $this->assertSame($month, TextGuard::monthKey($legacy));

        $target = BdTarget::create([
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 10, 'created_by' => $bd->id,
        ]);
        DB::table('bd_targets')->where('id', $target->id)
            ->update(['month' => $legacy]);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->targets)->firstWhere('id', $target->id);
        $this->assertNotNull($row);
        $this->assertSame($month, $row['month']);

        $this->post(route('bd.targets.store'), [
            'country' => 'Malaysia', 'month' => $month,
            'target_enquiries' => 25,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdTarget::count());
        $this->assertSame(25, $target->fresh()->target_enquiries);
        $this->assertSame($month, $target->fresh()->month);
    }

    public function test_v210_quote_legacy_email_double_dot_no_duplicate(): void
    {
        Mail::fake();
        $category = Category::create([
            'name' => 'Fruit V210', 'slug' => 'fruit-v210']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Mango V210',
            'slug' => 'mango-v210', 'is_active' => true]);
        $payload = [
            'name' => 'Import Buyer V210',
            'email' => 'buyer210@example.com',
            'country' => 'Canada',
            'product_id' => $product->id,
            'quantity' => '10', 'unit' => 'kg',
        ];

        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());

        DB::table('quote_requests')
            ->update(['email' => 'buyer210@example.com..']);
        $this->post(route('request-quote.submit'), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QuoteRequest::count());
    }

    public function test_v210_import_employee_code_punctuation_taken(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Import V210');
        $existing = $this->staff(StaffRole::SalesManager, 'Existing Code V210');
        DB::table('users')->where('id', $existing->id)
            ->update(['employee_code' => 'DM-210;']);

        $result = app(ExportImportService::class)->importDryRun(
            $om, 'employees', [[
                'name' => 'New Person V210',
                'email' => 'new210@example.com',
                'role' => StaffRole::Social->value,
                'employee_code' => 'DM-210',
                'designation' => 'Helper', 'phone' => '',
            ]]);

        $this->assertSame(0, $result['ok']);
        $this->assertStringContainsString('employee_code',
            implode(' ', $result['errors']));
    }

    public function test_v210_import_file_code_and_email_variants_caught(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager File V210');
        $result = app(ExportImportService::class)->importDryRun(
            $om, 'employees', [
                [
                    'name' => 'First File V210',
                    'email' => 'first210@example.com',
                    'role' => StaffRole::Social->value,
                    'employee_code' => 'DM-211',
                    'designation' => 'Helper', 'phone' => '',
                ],
                [
                    'name' => 'Second File V210',
                    'email' => 'second210@example.com',
                    'role' => StaffRole::Social->value,
                    'employee_code' => 'DM-211;',
                    'designation' => 'Helper', 'phone' => '',
                ],
                [
                    'name' => 'Third File V210',
                    'email' => 'first210@example.com.',
                    'role' => StaffRole::Creative->value,
                    'employee_code' => 'DM-213',
                    'designation' => 'Helper', 'phone' => '',
                ],
            ]);

        $this->assertSame(1, $result['ok']);
        $this->assertCount(2, $result['errors']);
    }

    public function test_v210_mention_employee_code_punctuation(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Mention V210');
        $worker = $this->staff(StaffRole::SalesManager, 'Worker Mention V210');
        DB::table('users')->where('id', $worker->id)
            ->update(['employee_code' => 'DM-212;']);

        $service = app(ConversationService::class);
        $thread = $service->directBetween($om, $worker);
        $message = $service->send($om, $thread,
            '@DM-212 please check the packing list');

        $this->assertTrue($message->mentions()
            ->where('users.id', $worker->id)->exists());
    }
}
