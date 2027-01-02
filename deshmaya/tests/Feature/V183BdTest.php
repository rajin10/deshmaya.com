<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdPartner;
use App\Models\QaReview;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V183 BD/Quality: page-wide split mask, QA write pool, follow-up show more. */
class V183BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v183_cross_section_split_hidden_bd_and_quality(): void
    {
        // BD: ek tukro partner e, arek tukro follow-up e.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V183');
        BdPartner::create([
            'name' => '01712', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Good buyer V183', 'created_by' => $bd->id,
        ]);
        QuoteRequest::create([
            'name' => 'Buyer V183', 'company' => 'Imports V183',
            'email' => 'buyer183@example.com', 'country' => 'Malaysia',
            'product_name' => '345678', 'quantity' => 100,
            'unit' => 'kg', 'status' => 'new',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $json = json_encode([$page->partners, $page->followUps,
            $page->latest, $page->csvRows]);
        $this->assertStringNotContainsString('01712', $json);
        $this->assertStringNotContainsString('345678', $json);
        $this->assertSame('', $page->partners[0]['name_input']);

        // Quality: ek tukro shipment e, arek tukro QA task e.
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V183');
        Shipment::create([
            'product' => '01812', 'product_name' => '01812',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);
        $task = Task::create([
            'title' => '987654', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => 5,
        ]);

        $this->actingAs($quality);
        $qualityPage = new QualityExportOps;
        $qualityPage->mount();
        $qualityJson = json_encode([$qualityPage->shipments,
            $qualityPage->qa, $qualityPage->qcShipmentOptions]);
        $this->assertStringNotContainsString('01812', $qualityJson);
        $this->assertStringNotContainsString('987654', $qualityJson);
        $this->assertSame('', $qualityPage->shipments[0]['product_input']);
    }

    public function test_v183_shipment_write_blocked_by_qa_fragment(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Write V183');
        $task = Task::create([
            'title' => '01712', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => 5,
        ]);

        $this->actingAs($quality)
            ->post(route('export.shipments.store'), [
                'product' => '345678', 'destination' => 'Malaysia',
                'origin' => 'Dhaka', 'status' => 'planned',
            ])
            ->assertSessionHas('quality_error',
                'Do not add phone or email in shipment details.');
        $this->assertSame(0, Shipment::count());
    }

    public function test_v183_follow_up_show_more(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Follow V183');
        for ($i = 1; $i <= 16; $i++) {
            QuoteRequest::create([
                'name' => 'Buyer V183 '.$i, 'company' => 'Imports V183',
                'email' => 'buyer183-'.$i.'@example.com',
                'country' => 'Malaysia',
                'product_name' => 'Mango V183 '.$i, 'quantity' => 100,
                'unit' => 'kg', 'status' => 'new',
                'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
            ]);
        }

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $this->assertCount(15, $page->followUps);
        $this->assertSame(16, $page->followUpsTotal);

        request()->query->set('followups', 'all');
        $all = new BdMarket;
        $all->mount();
        $this->assertTrue($all->showAllFollowUps);
        $this->assertCount(16, $all->followUps);

        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            'aria-label="Show more follow-ups"', $blade);
        $this->assertStringContainsString(
            'name="followups" value="all"', $blade);
    }
}
