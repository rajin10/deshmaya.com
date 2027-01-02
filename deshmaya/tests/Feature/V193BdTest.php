<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdPartner;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\Task;
use App\Models\User;
use App\Services\QualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V193 BD/Quality: partner nameKey edit/reopen, QC product nameKey, legacy shipment date, newline status. */
class V193BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    protected function partner(User $bd, string $name, string $status = 'lead'): BdPartner
    {
        return BdPartner::create([
            'name' => $name, 'country' => 'United Kingdom',
            'type' => 'importer', 'status' => $status,
            'created_by' => $bd->id,
        ]);
    }

    public function test_v193_partner_edit_punctuation_duplicate_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Edit V193');
        $this->partner($bd, 'Fresh Foods Ltd');
        $other = $this->partner($bd, 'Other Co V193');

        $this->actingAs($bd)->post(
            route('bd.partners.update', $other->id), [
                'name' => 'Fresh Foods Ltd.',
                'country' => 'United Kingdom', 'type' => 'importer',
            ])->assertSessionHas('bd_error',
                'This partner is already saved.');
        $this->assertSame('Other Co V193', $other->fresh()->name);
    }

    public function test_v193_partner_reopen_punctuation_duplicate_blocked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Reopen V193');
        $this->partner($bd, 'Fresh Foods Ltd');
        $closed = $this->partner($bd, 'Fresh Foods Ltd.', 'closed');

        $this->actingAs($bd)->post(
            route('bd.partners.status', $closed->id), [
                'status' => 'lead',
            ])->assertSessionHas('bd_error',
                'This partner is already saved.');
        $this->assertSame('closed', $closed->fresh()->status);
    }

    public function test_v193_qc_product_hyphen_variant_matches_and_dedupes(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V193');
        $shipment = Shipment::create([
            'product' => 'Green Chilli', 'product_name' => 'Green Chilli',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'packing',
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'created_by' => $quality->id,
        ]);

        // Linked shipment er product hyphen variant e reject hobe na.
        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'shipment_id' => $shipment->id,
                'product' => 'Green-Chilli', 'decision' => 'pass',
                'grade' => 'A', 'score' => 5, 'note' => 'Good V193',
            ])->assertSessionMissing('quality_error')
            ->assertSessionHasNoErrors();
        $this->assertSame(1, QualityCheck::count());

        // Ek-i check hyphen variant e duplicate bypass hobe na.
        $this->post(route('export.quality-checks.store'), [
            'shipment_id' => $shipment->id,
            'product' => 'Green Chilli', 'decision' => 'pass',
            'grade' => 'A', 'score' => 5, 'note' => 'Good V193',
        ]);
        $this->assertSame(1, QualityCheck::count());
    }

    public function test_v193_legacy_status_shipment_future_departure_blocked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Ship V193');
        $shipment = Shipment::create([
            'product' => 'Legacy V193', 'product_name' => 'Legacy V193',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'planned',
            'departure_date' => now('Asia/Dhaka')->subDay()->toDateString(),
            'eta' => now('Asia/Dhaka')->addDays(7)->toDateString(),
            'created_by' => $quality->id,
        ]);
        DB::table('shipments')->where('id', $shipment->id)
            ->update(['status' => 'dispatched']);

        $this->actingAs($quality)->post(
            route('export.shipments.update', $shipment->id), [
                'departure_date' => now('Asia/Dhaka')
                    ->addDay()->toDateString(),
            ])->assertSessionHasErrors('departure_date');
        $this->assertSame(now('Asia/Dhaka')->subDay()->toDateString(),
            $shipment->fresh()->departure_date?->format('Y-m-d'));
    }

    public function test_v193_newline_status_in_qa_queue(): void
    {
        $worker = $this->staff(StaffRole::Social, 'Worker QA V193');
        $task = Task::create([
            'title' => 'QA newline V193', 'assigned_to' => $worker->id,
            'assigned_by' => $worker->id, 'status' => 'submitted',
        ]);
        DB::table('tasks')->where('id', $task->id)
            ->update(['status' => "submitted\n"]);

        $this->assertSame(1, app(QualityService::class)->queueCount());
    }
}
