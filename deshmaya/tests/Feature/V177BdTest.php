<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\QualityReview;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdPartner;
use App\Models\QaReview;
use App\Models\QuoteRequest;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V177 BD/Quality: exact-type twin, latest/follow-up
 *  cross split, Viewer rework, departed owner text. */
class V177BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v177_partner_readd_prefers_exact_type_twin(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Twin V177');
        // Faka-type twin age (choto id) — age re-add e etai
        // type fill hoye exact duplicate banto.
        $blank = BdPartner::create([
            'name' => 'Acme V177', 'country' => 'UK', 'type' => '',
            'status' => 'talking', 'contact_note' => 'Blank note V177',
            'created_by' => $bd->id,
        ]);
        $importer = BdPartner::create([
            'name' => 'Acme V177', 'country' => 'UK',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Old note V177', 'created_by' => $bd->id,
        ]);

        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme V177', 'country' => 'UK',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'New note V177',
        ])->assertSessionMissing('errors')
            ->assertSessionHas('bd_status', 'Partner note updated.');

        // Exact-type twin update, faka twin e haat na,
        // second importer o bane ni.
        $this->assertSame('New note V177', $importer->fresh()->contact_note);
        $this->assertSame('', trim((string) $blank->fresh()->type));
        $this->assertSame('Blank note V177', $blank->fresh()->contact_note);
        $this->assertSame(1, BdPartner::where('type', 'importer')->count());
        $this->assertSame(2, BdPartner::count());
    }

    public function test_v177_latest_followup_cross_split_hidden(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Split V177');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales Split V177');
        $followUp = now('Asia/Dhaka')->addDay()->toDateString();
        foreach ([
            ['01712', 'Mango', 'buyer177a@example.com'],
            ['Malaysia', '345678', 'buyer177b@example.com'],
        ] as [$country, $product, $email]) {
            QuoteRequest::create([
                'name' => 'Buyer V177', 'company' => 'Imports V177',
                'email' => $email, 'country' => $country,
                'product_name' => $product, 'quantity' => 100,
                'unit' => 'kg', 'status' => 'new',
                'assigned_to' => $sales->id,
                'follow_up_at' => $followUp,
            ]);
        }

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();

        // Dui tukro alada row e — latest, CSV, follow-up
        // kono jaygay-i berobe na.
        foreach ([$page->latest, $page->csvRows, $page->followUps] as $rows) {
            $json = json_encode($rows);
            $this->assertStringNotContainsString('01712', $json);
            $this->assertStringNotContainsString('345678', $json);
        }
        $this->assertStringContainsString(
            'Hidden', json_encode($page->latest));
    }

    public function test_v177_qa_rework_to_viewer_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM QA V177');
        $worker = $this->staff(StaffRole::Social, 'Worker QA V177');
        $task = Task::create([
            'title' => 'QA task V177', 'assigned_to' => $worker->id,
            'assigned_by' => $om->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        // Assignee ekhon Viewer — read-only, rework dead end.
        $worker->forceFill(['role' => StaffRole::Viewer])->save();

        $this->actingAs($om);
        $page = new QualityReview;
        $page->mount(app(QualityService::class));
        $this->assertTrue($page->queue[0]['assignee_inactive']);

        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'rework', 'defect_reason' => 'Fix packing V177',
        ])->assertSessionHas('quality_error',
            'Owner inactive. Reassign the task first, then send rework.');
        $this->assertSame('submitted', $task->fresh()->status);
        $this->assertSame(0, QaReview::count());

        // Approve ekhono cholbe.
        $this->post(route('tasks.qa-review', $task->id), [
            'decision' => 'approved',
        ])->assertSessionHas('quality_status');
        $this->assertSame(1, QaReview::count());
    }

    public function test_v177_departed_owner_reassign_text(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Owner V177');
        $departed = $this->staff(StaffRole::SalesManager, 'Departed V177');
        $departed->forceFill(['is_active' => false])->save();
        $base = [
            'name' => 'Buyer V177', 'company' => 'Imports V177',
            'country' => 'United Kingdom', 'quantity' => 100,
            'unit' => 'kg', 'assigned_to' => $departed->id,
        ];
        QuoteRequest::create([...$base,
            'email' => 'buyer177c@example.com',
            'product_name' => 'Okra V177', 'status' => 'new',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
        // Closed row te suffix na — reopen text-i thakbe.
        QuoteRequest::create([...$base,
            'email' => 'buyer177d@example.com',
            'product_name' => 'Brinjal V177', 'status' => 'closed',
        ]);

        $response = $this->actingAs($bd)
            ->get('/business-development/market')->assertOk()
            ->assertSee('owner changed — reassign here')
            ->assertDontSee('ask OM')
            ->assertDontSee('owner inactive');
        // Open row follow-up + latest e, closed row te na.
        $this->assertSame(2, substr_count(
            $response->getContent(), 'owner changed — reassign here'));
    }
}
