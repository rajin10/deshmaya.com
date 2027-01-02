<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Filament\Staff\Pages\QualityExportOps;
use App\Models\AuditLog;
use App\Models\BdNote;
use App\Models\BdPartner;
use App\Models\BdTarget;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/** V170 BD: audit mask, Hidden prefill, show-more cap. */
class V170BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v170_edit_audit_masks_legacy_contact(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Audit V170');
        $note = BdNote::create([
            'type' => 'meeting', 'title' => 'Visit V170',
            'body' => 'Call 01712345678 today', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        $this->actingAs($bd)->post(route('bd.notes.update', $note->id), [
            'title' => 'Visit V170', 'body' => 'Call trade desk',
            'country' => 'UK',
            'expected_updated_at' => $note->updated_at->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $log = AuditLog::where('action', 'bd.note_updated')
            ->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('01712345678',
            (string) json_encode($log->before));
        $this->assertStringContainsString('Hidden',
            (string) json_encode($log->before));

        $partner = BdPartner::create([
            'name' => 'Acme V170', 'country' => 'UK', 'type' => 'importer',
            'status' => 'talking',
            'contact_note' => 'Mail buyer170@example.com',
            'created_by' => $bd->id,
        ]);
        $this->post(route('bd.partners.update', $partner->id), [
            'name' => 'Acme V170', 'country' => 'UK', 'type' => 'importer',
            'contact_note' => 'Mail trade desk',
            'expected_updated_at' => $partner->updated_at
                ->toDateTimeString(),
        ])->assertSessionHas('bd_status');
        $log = AuditLog::where('action', 'bd.partner_updated')
            ->latest('id')->firstOrFail();
        $this->assertStringNotContainsString('buyer170@example.com',
            (string) json_encode($log->before));
    }

    public function test_v170_hidden_word_prefill_kept(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Hidden V170');
        BdNote::create([
            'type' => 'meeting', 'title' => 'Port V170',
            'body' => 'Hidden charges at port', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        BdNote::create([
            'type' => 'meeting', 'title' => 'Call V170',
            'body' => 'Call 01712345678', 'country' => 'UK',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        BdPartner::create([
            'name' => 'Acme V170', 'country' => 'UK', 'type' => 'importer',
            'status' => 'talking', 'contact_note' => 'Hidden fee discussed',
            'created_by' => $bd->id,
        ]);

        Auth::login($bd);
        $page = new BdMarket;
        $page->mount();
        $notes = collect($page->notesByType['meeting'] ?? []);
        $this->assertSame('Hidden charges at port',
            $notes->firstWhere('title', 'Port V170')['body_input']);
        // Asol contact prefill e asbe na.
        $this->assertSame('',
            $notes->firstWhere('title', 'Call V170')['body_input']);
        $this->assertSame('Hidden fee discussed',
            $page->partners[0]['note_input']);
    }

    public function test_v170_targets_and_shipments_show_more(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Cap V170');
        $month = now('Asia/Dhaka')->format('Y-m');
        for ($i = 1; $i <= 35; $i++) {
            BdTarget::create([
                'country' => "Country {$i} V170", 'month' => $month,
                'target_enquiries' => 5, 'created_by' => $bd->id,
            ]);
        }
        Auth::login($bd);
        request()->query->set('targets', 'all');
        $page = new BdMarket;
        $page->mount();
        $this->assertCount(35, $page->targets);

        $quality = $this->staff(StaffRole::QualityExport, 'Quality Cap V170');
        for ($i = 1; $i <= 105; $i++) {
            Shipment::create([
                'product' => "Mango {$i} V170",
                'product_name' => "Mango {$i} V170",
                'destination' => 'UK', 'country' => 'UK',
                'status' => 'planned', 'created_by' => $quality->id,
            ]);
        }
        Auth::login($quality);
        request()->query->set('shipments', 'all');
        $qualityPage = new QualityExportOps;
        $qualityPage->mount();
        $this->assertCount(105, $qualityPage->shipments);
    }
}
