<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdPartner;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\ShipmentCheck;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V163 BD/Quality: invisible optional, QC CRLF twin, QA order, tick lock. */
class V163BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v163_invisible_only_optional_text_rejected_not_dropped(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Invisible');
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Invisible');

        // Padded real text still trims and saves (trimValidated).
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => '  Acme Foods  ', 'country' => ' Malaysia ',
            'contact_note' => ' Real note ',
        ])->assertSessionHas('bd_status', 'Partner saved.');
        $partner = BdPartner::first();
        $this->assertSame('Acme Foods', $partner->name);
        $this->assertSame('Malaysia', $partner->country);
        $this->assertSame('Real note', $partner->contact_note);

        // Invisible-only note on re-add: rejected, old note kept.
        $this->actingAs($bd)->post(route('bd.partners.store'), [
            'name' => 'Acme Foods', 'country' => 'Malaysia',
            'contact_note' => "\u{00A0}\u{200B}",
        ])->assertSessionHasErrors('contact_note');
        $this->assertSame('Real note', $partner->fresh()->contact_note);

        // Invisible-only shipment destination on create: rejected.
        $this->actingAs($quality)->post(route('export.shipments.store'), [
            'product' => 'Mango', 'destination' => "\u{00A0}\u{200B}",
            'status' => 'planned',
            'eta' => now('Asia/Dhaka')->addDays(3)->toDateString(),
        ])->assertSessionHasErrors('destination');
        $this->assertSame(0, Shipment::count());
    }

    public function test_v163_qc_derived_product_rejects_crlf_twins(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality CRLF');

        // Both twins malformed: fix-first error, no QC row.
        $bad = Shipment::create(['product_name' => "Mango\r\nInjected",
            'product' => "Papaya\nSplit", 'destination' => 'Malaysia',
            'status' => 'planned', 'created_by' => $quality->id]);
        $this->actingAs($quality)
            ->post(route('export.quality-checks.store'), [
                'shipment_id' => $bad->id, 'decision' => 'pass',
            ])->assertSessionHasErrors('product');
        $this->assertSame(0, QualityCheck::count());

        // CRLF twin skipped; clean twin derived, trimmed.
        $good = Shipment::create(['product_name' => "Mango\r\nInjected",
            'product' => '  Mango  ', 'destination' => 'Malaysia',
            'status' => 'planned', 'created_by' => $quality->id]);
        $this->actingAs($quality)
            ->post(route('export.quality-checks.store'), [
                'shipment_id' => $good->id, 'decision' => 'pass',
            ])->assertSessionHas('quality_status');
        $this->assertSame('Mango', QualityCheck::first()->product);
    }

    public function test_v163_qa_queue_oldest_proof_first_null_submitted_by_created(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Queue');
        $worker = $this->staff(StaffRole::Social, 'Worker Queue');
        $make = function (string $title, $submittedAt, $createdAt) use ($om, $worker) {
            $task = Task::create(['title' => $title,
                'assigned_to' => $worker->id, 'assigned_by' => $om->id,
                'status' => 'submitted', 'priority' => 'normal',
                'submitted_at' => $submittedAt]);
            $task->forceFill(['created_at' => $createdAt])->save();

            return $task;
        };

        $newerProof = $make('V163 newer proof',
            now()->subDay(), now()->subDays(3));
        // Legacy row: no submitted_at, created 2 days ago — its
        // proof is older than the 1-day submitted one, so first.
        $legacy = $make('V163 legacy proof', null, now()->subDays(2));
        // Same COALESCE time as $newerProof: id tie-break.
        $tie = $make('V163 tie proof', now()->subDay(), now()->subDays(4));

        $ids = app(QualityService::class)->queue()->pluck('id')->all();
        $this->assertSame([$legacy->id, $newerProof->id, $tie->id], $ids);
    }

    public function test_v163_tick_note_split_contact_still_blocked_sequentially(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Tick Lock');
        $first = Shipment::create(['product' => 'Mango',
            'destination' => 'Malaysia', 'status' => 'planned',
            'created_by' => $quality->id]);
        $second = Shipment::create(['product' => 'Papaya',
            'destination' => 'Singapore', 'status' => 'planned',
            'created_by' => $quality->id]);

        $this->actingAs($quality)
            ->post(route('export.shipments.check', $first->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => '01712', 'is_done' => true,
            ])->assertSessionHas('quality_status', 'Grading done.');

        // Second half on another shipment joins into a phone.
        $this->actingAs($quality)
            ->post(route('export.shipments.check', $second->id), [
                'kind' => 'step', 'item_key' => 'grading',
                'note' => '345678', 'is_done' => true,
            ])->assertSessionHas('quality_error');
        $this->assertSame(0, ShipmentCheck::query()
            ->where('shipment_id', $second->id)->count());
    }
}
