<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\BdNote;
use App\Models\QualityCheck;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V153 BD/Quality: old input expiry, spelled split, QC product pool, long-field fragment, delivered form, draft rule. */
class V153BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v153_old_input_not_reflashed_forever(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Old V153');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            '_form' => 'note', 'type' => 'market',
            'title' => 'UniqueOldTitleV153', 'body' => ['x'],
        ])->assertRedirect();
        $this->get('/business-development/market')
            ->assertOk()->assertSee('UniqueOldTitleV153');
        $this->get('/business-development/market')
            ->assertOk()->assertDontSee('UniqueOldTitleV153');
    }

    public function test_v153_spelled_digit_split_rejected(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Spell V153');
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => 'zero one seven one two',
        ])->assertSessionHas('bd_status');
        $this->post(route('bd.notes.store'), [
            'type' => 'market',
            'title' => 'three four five six seven eight',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());

        // Spelled country target diye count oracle o bondho.
        $this->post(route('bd.targets.store'), [
            'country' => 'zero one seven one two',
            'month' => now('Asia/Dhaka')->format('Y-m'),
            'target_enquiries' => 5,
        ])->assertSessionHas('bd_error');
    }

    public function test_v153_qc_product_fragment_cross_checked(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Pool V153');
        QualityCheck::create(['product' => 'Mango 01712',
            'decision' => 'pass', 'checked_by' => $quality->id]);
        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Chilli', 'decision' => 'pass',
                'note' => '345678',
            ])->assertSessionHasErrors('note');
        $this->assertSame(1, QualityCheck::count());
    }

    public function test_v153_long_body_fragment_cross_checked(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Long V153');
        BdNote::create([
            'type' => 'market', 'title' => 'Fair note V153',
            'body' => str_repeat('Mango fair update from the market. ', 3)
                .'01712',
            'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(route('bd.notes.store'), [
            'type' => 'market', 'title' => '345678',
        ])->assertSessionHas('bd_error');
        $this->assertSame(1, BdNote::count());
    }

    public function test_v153_delivered_shipment_has_no_edit_form(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality Del V153');
        Shipment::create([
            'product' => 'DeliveredMangoV153',
            'product_name' => 'DeliveredMangoV153',
            'destination' => 'Malaysia', 'country' => 'Malaysia',
            'origin' => 'Dhaka', 'status' => 'delivered',
            'created_by' => $quality->id,
        ]);
        $this->actingAs($quality)->get('/quality-export/quality-export-ops')
            ->assertOk()
            ->assertSee('Delivered — ask OM for correction.')
            ->assertDontSee('Save shipment');
    }

    public function test_v153_draft_rule_is_phone_run_not_digit_count(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/staff/pages/bd-market.blade.php'));
        $this->assertStringContainsString(
            // V156: separator aro (|•·—–_:;*).
            '(?:\\p{Nd}[\\s\\-().\\/|•·—–_:;*]*){8,}\\p{Nd}', $blade);
        $this->assertStringNotContainsString(
            "parts.join('').match", $blade);
    }
}
