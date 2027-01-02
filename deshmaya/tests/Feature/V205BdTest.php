<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\QualityCheck;
use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V205 BD/Quality: buyer_type punctuation, note market;, QC pass;. */
class V205BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v205_buyer_type_punctuation_filter_and_option(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD V205');
        $quote = QuoteRequest::create([
            'name' => 'Buyer V205', 'company' => 'Importer Co V205',
            'email' => 'importer205@example.com', 'country' => 'Malaysia',
            'product_name' => 'Mango', 'quantity' => 5, 'unit' => 'kg',
            'status' => 'new', 'buyer_type' => 'importer',
        ]);
        DB::table('quote_requests')->where('id', $quote->id)
            ->update(['buyer_type' => 'Importer.']);

        $this->actingAs($bd);
        request()->query->replace(['buyer_type' => 'importer']);
        $page = new BdMarket;
        $page->mount();
        $this->assertContains('importer', $page->buyerTypes);
        $this->assertContains($quote->id, array_column($page->latest, 'id'));
    }

    public function test_v205_note_type_semicolon_everywhere(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Note V205');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Market V205',
            'body' => 'Body V205', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['type' => 'market;']);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(1, $page->noteTotals['market'] ?? null);
        $this->assertContains($note->id,
            array_column($page->notesByType['market'] ?? [], 'id'));
    }

    public function test_v205_qc_decision_semicolon_duplicate(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V205');
        $check = QualityCheck::create([
            'product' => 'Mango V205', 'grade' => 'A',
            'note' => 'Good V205', 'decision' => 'pass',
            'score' => 5, 'checked_by' => $quality->id,
        ]);
        DB::table('quality_checks')->where('id', $check->id)
            ->update(['decision' => 'pass;']);

        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Mango V205', 'grade' => 'A',
                'note' => 'Good V205', 'decision' => 'pass',
                'score' => 5,
            ])->assertSessionHas('quality_error',
                'This quality check is already saved.');
        $this->assertSame(1, QualityCheck::count());
    }
}
