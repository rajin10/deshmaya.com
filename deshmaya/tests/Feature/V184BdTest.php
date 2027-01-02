<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdPartner;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V184 BD/Quality: page-wide triple mask, tick/QC guard pool. */
class V184BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v184_bd_three_part_cross_section_hidden(): void
    {
        // Tin tukro: partner e 01712, follow-up e 345 ar 678.
        // Pair e konotai 9 digit hoy na, tin mile full number.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V184');
        BdPartner::create([
            'name' => '01712', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Good buyer V184', 'created_by' => $bd->id,
        ]);
        foreach (['345', '678'] as $i => $fragment) {
            QuoteRequest::create([
                'name' => 'Buyer V184 '.$i, 'company' => 'Imports V184',
                'email' => 'buyer184-'.$i.'@example.com',
                'country' => 'Malaysia',
                'product_name' => $fragment, 'quantity' => 100,
                'unit' => 'kg', 'status' => 'new',
                'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
            ]);
        }

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $json = json_encode([$page->partners, $page->followUps,
            $page->latest, $page->csvRows, $page->byProduct]);
        $this->assertStringNotContainsString('01712', $json);
        $this->assertStringNotContainsString('"345"', $json);
        $this->assertStringNotContainsString('"678"', $json);
        $this->assertSame('', $page->partners[0]['name_input']);
    }

    public function test_v184_quality_three_part_cross_section_hidden(): void
    {
        // Tin tukro: shipment e 01812, QA title e 345, QC te 678.
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V184');
        Shipment::create([
            'product' => '01812', 'product_name' => '01812',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);
        $task = Task::create([
            'title' => '345', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => 5,
        ]);
        QualityCheck::create([
            'product' => '678', 'decision' => 'pass',
            'checked_by' => $quality->id,
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $json = json_encode([$page->shipments, $page->qualityChecks,
            $page->qa, $page->qcShipmentOptions]);
        $this->assertStringNotContainsString('01812', $json);
        $this->assertStringNotContainsString('"345"', $json);
        $this->assertStringNotContainsString('"678"', $json);
        $this->assertSame('', $page->shipments[0]['product_input']);
    }

    public function test_v184_tick_and_qc_write_blocked_by_qa_fragment(): void
    {
        // QA title e 01712 — tick/QC note e 345678 save hole
        // Quality page e duita section mile full number hoto.
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Write V184');
        $task = Task::create([
            'title' => '01712', 'assigned_to' => $quality->id,
            'assigned_by' => $quality->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => 5,
        ]);
        $shipment = Shipment::create([
            'product' => 'Mango', 'product_name' => 'Mango',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'created_by' => $quality->id,
        ]);

        $this->actingAs($quality)
            ->post(route('export.shipments.check', $shipment->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => '345678',
            ])
            ->assertSessionHas('quality_error',
                'Do not put a phone number or email in a step note.');
        $this->assertSame(0, ShipmentCheck::count());

        $this->post(route('export.quality-checks.store'), [
            'product' => 'Mango', 'decision' => 'pass',
            'note' => '345678',
        ])->assertSessionHasErrors('note');
        $this->assertSame(0, QualityCheck::count());
    }
}
