<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\AuditLog;
use App\Models\BdPartner;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V158 BD/Quality: nested id, unknown task, partner note, draft expiry, QC re-pass, closed assign, open count. */
class V158BdTest extends TestCase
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
            'name' => 'Buyer', 'company' => 'Buyer Co',
            'email' => 'buyer158@example.com',
            'country' => 'United Kingdom', 'product_name' => 'Mango',
            'status' => 'new',
        ], $extra));
    }

    protected function shipment(array $extra = []): Shipment
    {
        return Shipment::create(array_merge([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
        ], $extra));
    }

    protected function task(User $owner, string $title, string $status): Task
    {
        return Task::create([
            'title' => $title, 'assigned_to' => $owner->id,
            'assigned_by' => $owner->id, 'status' => $status,
            'priority' => 'normal',
        ]);
    }

    public function test_v158_nested_array_ids_rejected_not_500(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Bail');
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Bail');
        $quote = $this->quote();

        $this->actingAs($bd)->postJson(
            route('bd.quotes.assign', $quote), ['assigned_to' => [[1]]])
            ->assertStatus(422);
        $this->postJson(route('bd.tasks.store'), [
            'title' => 'Bail task check', 'assigned_to' => [[1]],
        ])->assertStatus(422);
        $this->actingAs($quality)->postJson(
            route('export.quality-checks.store'), [
                'shipment_id' => [[1]], 'product' => 'Mango',
                'decision' => 'pass',
            ])->assertStatus(422);
        $this->assertSame(0, Task::count());
        $this->assertSame(0, QualityCheck::count());
    }

    public function test_v158_bd_task_duplicate_unknown_status(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Task Dup');
        // Null status schema-te bosano jay na (NOT NULL) —
        // unknown/blank diyei open guard check.
        $this->task($bd, 'Mystery fair check', 'mystery');
        $this->task($bd, 'Blank fair check', '');
        $this->task($bd, 'Done fair check', 'approved');

        foreach (['Mystery fair check', 'Blank fair check'] as $title) {
            $this->actingAs($bd)->post(route('bd.tasks.store'), [
                'title' => $title,
            ])->assertSessionHas('bd_error',
                'This open task is already saved for this person.');
        }
        $this->assertSame(3, Task::count());

        // Approved hole ek-i title abar deya jabe.
        $this->post(route('bd.tasks.store'), [
            'title' => 'Done fair check',
        ])->assertSessionHas('bd_status');
        $this->assertSame(4, Task::count());
    }

    public function test_v158_partner_readd_updates_note_for_owner_and_om(): void
    {
        $owner = $this->staff(StaffRole::BusinessDevelopment, 'BD Owner');
        $other = $this->staff(StaffRole::BusinessDevelopment, 'BD Other');
        $om = $this->staff(StaffRole::OperationManager, 'OM Partner');
        $partner = BdPartner::create([
            'name' => 'Acme Import', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'lead',
            'contact_note' => 'Old note here', 'created_by' => $owner->id,
        ]);
        $payload = ['name' => 'Acme Import', 'country' => 'Malaysia',
            'type' => 'importer'];

        // Onno BD onner note bodlate parbe na.
        $this->actingAs($other)->post(route('bd.partners.store'),
            $payload + ['contact_note' => 'Other note here'])
            ->assertSessionHas('bd_error', 'This partner is already saved.');
        $this->assertSame('Old note here', $partner->fresh()->contact_note);

        // Owner re-add e notun note save + audit hobe, duplicate na.
        $this->actingAs($owner)->post(route('bd.partners.store'),
            $payload + ['contact_note' => 'New note here'])
            ->assertSessionHas('bd_status', 'Partner note updated.');
        $this->assertSame(1, BdPartner::count());
        $this->assertSame('New note here', $partner->fresh()->contact_note);
        $audit = AuditLog::where('action', 'bd.partner_note_updated')
            ->latest('id')->firstOrFail();
        $this->assertSame('Old note here', $audit->before['contact_note']);
        $this->assertSame('New note here', $audit->after['contact_note']);

        // Hubohu note abar dile ager duplicate error-i.
        $this->post(route('bd.partners.store'),
            $payload + ['contact_note' => 'New note here'])
            ->assertSessionHas('bd_error', 'This partner is already saved.');

        // OM-o note update korte parbe.
        $this->actingAs($om)->post(route('bd.partners.store'),
            $payload + ['contact_note' => 'Manager note here'])
            ->assertSessionHas('bd_status', 'Partner note updated.');
        $this->assertSame('Manager note here',
            $partner->fresh()->contact_note);
    }

    public function test_v158_draft_save_touches_all_draft_expiry(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        // Ek field save hole sob draft key-r -at refresh hobe.
        $this->assertStringContainsString(
            "localStorage.setItem(key+'-at',dmNow)", $blade);
        $this->assertStringContainsString(
            'if(key===k||localStorage.getItem(key)!==null)', $blade);
        $this->assertStringNotContainsString(
            "localStorage.setItem(k+'-at'", $blade);
    }

    public function test_v158_qc_identical_pass_after_hold_release(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Repass');
        $shipment = $this->shipment();
        $pass = ['shipment_id' => $shipment->id, 'product' => 'Mango',
            'decision' => 'pass', 'grade' => 'Grade A', 'score' => 5];

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), $pass)
            ->assertSessionHas('quality_status');
        // Hubohu double-submit ekhono badha.
        $this->post(route('export.quality-checks.store'), $pass)
            ->assertSessionHas('quality_error',
                'This quality check is already saved.');
        $this->assertSame(1, QualityCheck::count());

        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id, 'product' => 'Mango',
            'decision' => 'hold', 'note' => 'Wet cartons',
        ])->assertSessionHas('quality_status');
        $this->assertSame('held', $shipment->fresh()->status);

        // Release er pore hubohu pass abar cholbe (majhe hold).
        $shipment->forceFill(['status' => 'packing'])->save();
        $this->post(route('export.quality-checks.store'), $pass)
            ->assertSessionHas('quality_status');
        $this->assertSame(3, QualityCheck::count());

        // Notun pass-tai ekhon sesh — double-submit abar badha.
        $this->post(route('export.quality-checks.store'), $pass)
            ->assertSessionHas('quality_error');
        $this->assertSame(3, QualityCheck::count());
    }

    public function test_v158_closed_quote_owner_hidden_followup_works(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Closed');
        $om = $this->staff(StaffRole::OperationManager, 'OM Closed');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Closed');
        $quote = $this->quote(['status' => 'closed',
            'assigned_to' => $sales->id, 'buyer_type' => 'importer']);

        $this->actingAs($om);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->latest)->firstWhere('id', $quote->id);
        $this->assertTrue($row['is_closed']);
        $this->assertTrue($row['can_edit']);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $row = collect($page->latest)->firstWhere('id', $quote->id);
        $this->assertTrue($row['is_closed']);
        $this->assertFalse($row['can_edit']);

        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            'Closed — reopen in Sales to reassign', $blade);
        $this->assertStringContainsString(
            "@if (\$row['is_closed'] ?? false)", $blade);

        // Owner select chara submit e follow-up/buyer type
        // bodlabe, owner ek-i thakbe.
        $followUp = now('Asia/Dhaka')->addDays(3)->toDateString();
        $this->actingAs($om)->post(route('bd.quotes.assign', $quote), [
            'follow_up_at' => $followUp, 'buyer_type' => 'wholesaler',
        ])->assertSessionHas('bd_status');
        $fresh = $quote->fresh();
        $this->assertSame($sales->id, $fresh->assigned_to);
        $this->assertSame($followUp, $fresh->follow_up_at?->toDateString());
        $this->assertSame('wholesaler', $fresh->buyer_type);
    }

    public function test_v158_my_open_tasks_include_unknown_status(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Open');
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Open');
        $statuses = ['new', 'mystery', '', 'submitted', 'qa_review',
            'approved', 'cancelled'];
        foreach ($statuses as $i => $status) {
            $this->task($quality, 'Quality open '.$i, $status);
        }

        // Open = new + mystery + blank; submitted/qa_review
        // review-te, approved/cancelled sesh.
        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $this->assertSame(3, $page->pulse['my_open']);
        $this->assertSame(2, $page->pulse['qa_waiting']);
        $other = collect($page->charts['tasks']['rows'])
            ->firstWhere('label', 'Other');
        $this->assertSame(2, $other['total']);

        foreach ($statuses as $i => $status) {
            $this->task($bd, 'BD open '.$i, $status);
        }
        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $open = collect($page->scorecard)
            ->firstWhere('label', 'My open tasks');
        $this->assertSame(3, $open['value']);
    }
}
