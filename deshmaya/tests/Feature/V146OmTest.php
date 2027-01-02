<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\AuditLogs;
use App\Filament\Operations\Pages\BusinessOverview;
use App\Filament\Operations\Pages\DashboardOptions;
use App\Filament\Operations\Pages\SopAssets;
use App\Filament\Operations\Pages\SystemHealth;
use App\Filament\Operations\Pages\WorkIntake;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\Product;
use App\Models\QuoteRequest;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V146 OM: SOP nested, intake picker, audit actor, announcement, overview, options, health. */
class V146OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v146_sop_nested_template_lines_are_strings_masked(): void
    {
        $social = $this->staff(StaffRole::Social, 'Social Sop V146');
        TaskTemplate::create([
            'name' => 'Nested V146', 'is_active' => true,
            'checklist' => [['title' => 'Call 01712345678'], 'Plain step', ['url' => 'x']],
            'assets' => [['note' => 'Mail buyer@example.com']],
        ]);

        $this->actingAs($social);
        $page = new SopAssets;
        $page->mount();
        $row = collect($page->templates)->firstWhere('name', 'Nested V146');
        $this->assertNotNull($row);
        foreach ([...$row['checklist'], ...$row['assets']] as $line) {
            $this->assertIsString($line);
        }
        $this->assertStringNotContainsString('01712345678', implode(' ', $row['checklist']));
        $this->assertStringNotContainsString('buyer@example.com', implode(' ', $row['assets']));
    }

    public function test_v146_work_intake_picker_matches_assignable(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Intake V146');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer Intake V146');
        $worker = $this->staff(StaffRole::Social, 'Worker Intake V146');
        $invalid = $this->staff(StaffRole::Creative, 'Invalid Intake V146');
        DB::table('users')->where('id', $invalid->id)->update(['role' => 'legacy_x']);
        $admin = User::factory()->create(['name' => 'Admin Intake V146']);
        $admin->forceFill(['role' => null, 'is_admin' => true, 'is_active' => true])->save();

        $this->actingAs($om);
        $page = new WorkIntake;
        $page->mount(app(TaskService::class));
        $ids = array_column($page->people, 'id');
        $this->assertContains($worker->id, $ids);
        $this->assertContains($admin->id, $ids);
        $this->assertNotContains($viewer->id, $ids);
        $this->assertNotContains($invalid->id, $ids);
    }

    public function test_v146_audit_log_admin_and_deleted_actor(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Audit V146');
        $worker = $this->staff(StaffRole::Social, 'Worker Audit V146');
        $admin = User::factory()->create(['name' => 'Admin Audit V146']);
        $admin->forceFill(['role' => null, 'is_admin' => true, 'is_active' => true])->save();
        AuditLog::create(['actor_id' => $admin->id, 'action' => 'admin.did']);
        AuditLog::create(['actor_id' => $worker->id, 'action' => 'worker.did']);
        $worker->delete();

        $this->actingAs($om);
        request()->query->set('actor', (string) $worker->id);
        $page = new AuditLogs;
        $page->mount();
        request()->query->remove('actor');
        $names = array_column($page->actors, 'name');
        $this->assertContains('Admin Audit V146', $names);
        $this->assertContains('Worker Audit V146 (deleted)', $names);
        $this->assertSame((string) $worker->id, $page->actorFilter);
        $this->assertSame('Worker Audit V146', $page->rows[0]['actor']);
    }

    public function test_v146_legacy_broadcast_announcement_visible(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Ann V146');
        $worker = $this->staff(StaffRole::Social, 'Worker Ann V146');
        $conversation = Conversation::create(['type' => 'broadcast', 'created_by' => $om->id]);
        foreach ([$om, $worker] as $person) {
            ConversationParticipant::create([
                'conversation_id' => $conversation->id, 'user_id' => $person->id,
                'role' => 'member',
            ]);
        }
        $message = Message::create([
            'conversation_id' => $conversation->id, 'sender_id' => $om->id,
            'body' => 'Pinned V146', 'is_pinned' => true,
        ]);
        DB::table('conversations')->where('id', $conversation->id)
            ->update(['type' => ' Broadcast ']);

        $ids = app(ConversationService::class)->announcements($worker)->pluck('id');
        $this->assertContains($message->id, $ids->all());
    }

    public function test_v146_business_overview_counts_match_intake(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Overview V146');
        $quote = QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Fresh V146',
            'email' => 'buyer146@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new',
        ]);
        DB::table('quote_requests')->where('id', $quote->id)->update(['status' => ' New ']);
        $future = QuoteRequest::create([
            'name' => 'Buyer', 'company' => 'Future V146',
            'email' => 'future146@example.com', 'country' => 'United Kingdom',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new',
        ]);
        DB::table('quote_requests')->where('id', $future->id)
            ->update(['created_at' => now()->addDay()]);
        $category = Category::create(['name' => 'Fruit', 'slug' => 'fruit-v146', 'is_active' => true]);
        Product::create([
            'category_id' => $category->id, 'name' => 'Inactive V146',
            'slug' => 'inactive-v146', 'is_active' => false, 'sku' => null,
        ]);
        Product::create([
            'category_id' => $category->id, 'name' => 'Active V146',
            'slug' => 'active-v146', 'is_active' => true, 'sku' => 'SKU146',
            'packaging_options' => ['Box'], 'season_months' => [1],
            'supplier_guide_title' => 'Guide',
        ]);

        $this->actingAs($om);
        $page = new BusinessOverview;
        $page->mount();
        $this->assertSame('1 new — organise in Work Intake', $page->cards[0]['note']);
        $this->assertSame([0, 0, 0, 0], array_column($page->gaps, 'value'));
    }

    public function test_v146_dashboard_options_om_target_rejected_reset_ok(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Options V146');
        $otherOm = $this->staff(StaffRole::OperationManager, 'Other Manager V146');
        $worker = $this->staff(StaffRole::Social, 'Worker Options V146');

        $this->actingAs($om)->post(route('dashboard-options.update', $otherOm), [
            'sidebar' => ['money' => []],
        ])->assertSessionHas('control_error');
        $this->assertEmpty($otherOm->fresh()->dashboard_options);

        $this->post(route('dashboard-options.update', $otherOm), ['reset' => 1])
            ->assertSessionHas('control_status');
        $this->post(route('dashboard-options.update', $worker), [
            'sidebar' => ['money' => []],
        ])->assertSessionHas('control_status');

        $page = new DashboardOptions;
        $page->mount();
        $ids = array_column($page->users, 'id');
        $this->assertContains($worker->id, $ids);
        $this->assertNotContains($otherOm->id, $ids);
    }

    public function test_v146_system_health_deploy_not_false_green(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'Manager Health V146');
        $this->actingAs($om);
        $page = new SystemHealth;
        $page->mount();
        $deploy = collect($page->checks)->firstWhere('label', 'Deploy workflow');
        $this->assertFalse($deploy['ok']);
        $storage = collect($page->checks)
            ->firstWhere('label', 'Storage link (public/storage)');
        $this->assertSame(
            is_dir(public_path('storage')) && is_writable(storage_path('app/public')),
            $storage['ok']);
    }
}
