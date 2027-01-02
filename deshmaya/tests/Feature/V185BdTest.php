<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\QaReview;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V185 BD/Quality: repeated triple mask, BD write pool names. */
class V185BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function followUp(string $product, int $i): void
    {
        QuoteRequest::create([
            'name' => 'Buyer V185 '.$i, 'company' => 'Imports V185',
            'email' => 'buyer185-'.$i.'@example.com',
            'country' => 'Malaysia', 'product_name' => $product,
            'quantity' => 100, 'unit' => 'kg', 'status' => 'new',
            'follow_up_at' => now('Asia/Dhaka')->addDay()->toDateString(),
        ]);
    }

    public function test_v185_bd_repeated_fragment_triple_hidden(): void
    {
        // Partner e 01712, dui follow-up ei 345 — distinct
        // triple e repeat combo chilo na.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V185');
        BdPartner::create([
            'name' => '01712', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Good buyer V185', 'created_by' => $bd->id,
        ]);
        $this->followUp('345', 1);
        $this->followUp('345', 2);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $json = json_encode([$page->partners, $page->followUps,
            $page->latest, $page->csvRows, $page->byProduct]);
        $this->assertStringNotContainsString('01712', $json);
        $this->assertStringNotContainsString('"345"', $json);
        $this->assertSame('', $page->partners[0]['name_input']);
    }

    public function test_v185_quality_repeated_fragment_triple_hidden(): void
    {
        // Shipment e 01812, QA title ar QC product duitatei 345.
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V185');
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
            'product' => '345', 'decision' => 'pass',
            'checked_by' => $quality->id,
        ]);

        $this->actingAs($quality);
        $page = new QualityExportOps;
        $page->mount();
        $json = json_encode([$page->shipments, $page->qualityChecks,
            $page->qa, $page->qcShipmentOptions]);
        $this->assertStringNotContainsString('01812', $json);
        $this->assertStringNotContainsString('"345"', $json);
        $this->assertSame('', $page->shipments[0]['product_input']);
    }

    public function test_v185_bd_write_blocked_by_qa_reviewer_name(): void
    {
        // QA reviewer er naam 01712 — BD note e 345678 save
        // hole duita mile full number hoto.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Write');
        $quality = $this->staff(StaffRole::QualityExport, '01712');
        $task = Task::create([
            'title' => 'Check mango', 'assigned_to' => $quality->id,
            'assigned_by' => $bd->id, 'status' => 'submitted',
            'priority' => 'normal',
        ]);
        QaReview::create([
            'task_id' => $task->id, 'reviewer_id' => $quality->id,
            'decision' => 'approved', 'score' => 5,
        ]);

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(0, BdNote::count());

        // Naam thik hole ek-i note save hobe (control).
        $quality->forceFill(['name' => 'Arko'])->save();
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v185_bd_write_repeated_fragment_triple_blocked(): void
    {
        // Dui note ei 345 — notun 01712 pair e mile na,
        // triple e mile. Pool dedupe e repeat hariye jeto.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Repeat V185');
        foreach ([1, 2] as $i) {
            BdNote::create([
                'type' => 'market', 'title' => '345',
                'country' => 'Malaysia', 'status' => 'open',
                'created_by' => $bd->id,
            ]);
        }

        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '01712',
            'country' => 'Malaysia', 'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(2, BdNote::count());
    }

    public function test_v185_legit_repeat_not_over_masked(): void
    {
        // Anchor chara sadharon repeat ('500') lukabe na.
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Legit V185');
        BdPartner::create([
            'name' => 'Mango Partner V185', 'country' => 'Malaysia',
            'type' => 'importer', 'status' => 'talking',
            'contact_note' => 'Good buyer V185', 'created_by' => $bd->id,
        ]);
        $this->followUp('500', 1);
        $this->followUp('500', 2);

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $products = array_column($page->followUps, 'product');
        $this->assertContains('500', $products);
        $this->assertSame('Mango Partner V185',
            $page->partners[0]['name']);
    }
}
