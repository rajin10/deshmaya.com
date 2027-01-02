<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\BdNote;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V197 BD/Quality: note/task title nameKey, QC NBSP twin, destination chart NBSP, note type 'market.'. */
class V197BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function note(User $bd, array $extra = []): BdNote
    {
        return BdNote::create(array_merge([
            'type' => 'market', 'title' => 'Note V197',
            'body' => 'Body V197', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ], $extra));
    }

    public function test_v197_note_title_punctuation_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V197');
        $this->note($bd, ['title' => 'Kuala-Lumpur Market V197']);

        // Hyphen/dot variant ek-i note — duplicate save hobe na.
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Kuala Lumpur Market V197.',
            'body' => 'Body V197', 'country' => 'Malaysia',
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());

        // Reopen eo punctuation twin duplicate atkabe.
        $done = $this->note($bd, ['type' => 'fair',
            'title' => 'Penang Fair V197', 'status' => 'done']);
        $this->note($bd, ['type' => 'fair',
            'title' => 'Penang-Fair V197']);
        $this->post(route('bd.notes.status', $done->id), [
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame('done', $done->fresh()->status);

        // Edit: sudhu title punctuation bodol identity-i, twin
        // thakleo cholbe; body twin er moto korle duplicate.
        $first = $this->note($bd, ['type' => 'visit',
            'title' => 'Johor Visit V197', 'body' => 'First body V197']);
        $second = $this->note($bd, ['type' => 'visit',
            'title' => 'Johor-Visit V197', 'body' => 'Second body V197']);
        $this->post(route('bd.notes.update', $second->id), [
            'title' => 'Johor Visit V197.',
            'body' => 'Second body V197', 'country' => 'Malaysia',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.notes.update', $second->id), [
            'title' => 'Johor Visit V197.',
            'body' => 'First body V197', 'country' => 'Malaysia',
        ])->assertSessionHas('bd_error');
        $this->assertSame('Second body V197', $second->fresh()->body);
        $this->assertNotNull($first->fresh());
    }

    public function test_v197_task_title_punctuation_duplicate(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Task V197');
        $due = now('Asia/Dhaka')->addDay()->toDateString();
        $this->actingAs($bd)->post(route('bd.tasks.store'), [
            'title' => 'Call Kuala-Lumpur Buyer V197',
            'assigned_to' => $bd->id, 'due_at' => $due,
        ])->assertSessionHas('bd_status');
        $this->assertSame(1, Task::count());

        // Hyphen/dot variant ek-i open task — abar bante parbe na.
        $this->post(route('bd.tasks.store'), [
            'title' => 'Call Kuala Lumpur Buyer V197.',
            'assigned_to' => $bd->id, 'due_at' => $due,
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, Task::count());
    }

    public function test_v197_qc_history_nbsp_shipment_twin_fallback(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality QC V197');
        $shipment = Shipment::create([
            'product' => 'Mango QC V197',
            'product_name' => 'Mango QC V197',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
            'created_by' => $quality->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)->update([
            'product_name' => "\u{00A0}", 'destination' => "\u{00A0}",
        ]);
        QualityCheck::create([
            'shipment_id' => $shipment->id, 'product' => 'Mango QC V197',
            'grade' => 'A', 'note' => 'Good V197', 'decision' => 'pass',
            'score' => 5, 'checked_by' => $quality->id,
        ]);

        // NBSP twin product/country lukabe na QC history te.
        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $label = $page->qualityChecks[0]['shipment_label'] ?? '';
        $this->assertStringContainsString('Mango QC V197', $label);
        $this->assertStringContainsString('Malaysia', $label);
        $this->assertStringNotContainsString('—', $label);
    }

    public function test_v197_destination_chart_nbsp_merges_malaysia(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Chart V197');
        foreach (['Malaysia', 'Malaysia'] as $i => $destination) {
            $shipment = Shipment::create([
                'product' => 'Mango Chart V197',
                'product_name' => 'Mango Chart V197',
                'destination' => $destination, 'country' => 'Malaysia',
                'origin' => 'Dhaka', 'status' => 'planned',
                'eta' => now('Asia/Dhaka')->addDay()->toDateString(),
                'created_by' => $quality->id,
            ]);
            if ($i === 0) {
                DB::table('shipments')->where('id', $shipment->id)
                    ->update(['destination' => "\u{00A0}",
                        'product_name' => "\u{00A0}"]);
            }
        }

        // NBSP destination Malaysia bar ei jog hobe, '—' bar na.
        $this->actingAs($quality);
        request()->query->replace([]);
        $page = new QualityExportOps;
        $page->mount();
        $rows = $page->charts['destinations']['rows'] ?? [];
        $this->assertCount(1, $rows);
        $this->assertSame('Malaysia', $rows[0]['label'] ?? null);
        $this->assertSame(2, $rows[0]['total'] ?? null);
    }

    public function test_v197_note_type_trailing_dot_everywhere(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Type V197');
        $note = $this->note($bd, ['title' => 'Market Dot V197']);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['type' => 'market.']);

        // 'market.' Market section ei, Other e na.
        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(1, $page->noteTotals['market'] ?? null);
        $this->assertContains($note->id,
            array_column($page->notesByType['market'] ?? [], 'id'));
        $this->assertArrayNotHasKey('_other', $page->notesByType);

        // Store duplicate eo 'market.' twin dhora porbe.
        $this->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'Market Dot V197',
            'body' => 'Body V197', 'country' => 'Malaysia',
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());

        // Reopen: 'fair.' done note er open twin thakle atkabe.
        $done = $this->note($bd, ['type' => 'fair',
            'title' => 'Fair Dot V197', 'status' => 'done']);
        DB::table('bd_notes')->where('id', $done->id)
            ->update(['type' => 'fair.']);
        $this->note($bd, ['type' => 'fair', 'title' => 'Fair Dot V197']);
        $this->post(route('bd.notes.status', $done->id), [
            'status' => 'open',
        ])->assertSessionHas('bd_error');
        $this->assertSame('done', $done->fresh()->status);

        // Edit duplicate: 'price.' note twin er body nile atkabe.
        $priced = $this->note($bd, ['type' => 'price',
            'title' => 'Price Dot V197', 'body' => 'Own body V197']);
        DB::table('bd_notes')->where('id', $priced->id)
            ->update(['type' => 'price.']);
        $this->note($bd, ['type' => 'price',
            'title' => 'Price Dot V197', 'body' => 'Twin body V197']);
        $this->post(route('bd.notes.update', $priced->id), [
            'title' => 'Price Dot V197', 'body' => 'Twin body V197',
            'country' => 'Malaysia', 'type' => 'price.',
        ])->assertSessionHas('bd_error');
        $this->assertSame('Own body V197', $priced->fresh()->body);
    }
}
