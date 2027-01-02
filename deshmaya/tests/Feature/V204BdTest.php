<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\BdNote;
use App\Models\QualityCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V204 BD: people label nameKey count, note type 'market,' SQL. */
class V204BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v204_people_label_hyphen_twin_gets_id(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Label V204');
        $a = $this->staff(StaffRole::SalesManager, 'Abdul-Hakim V204');
        $b = $this->staff(StaffRole::SalesManager, 'Abdul Hakim V204');

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $names = array_column($page->people, 'name', 'id');
        $this->assertSame('Abdul-Hakim V204 #'.$a->id, $names[$a->id] ?? null);
        $this->assertSame('Abdul Hakim V204 #'.$b->id, $names[$b->id] ?? null);
    }

    public function test_v204_note_type_trailing_comma_everywhere(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Comma V204');
        $note = BdNote::create([
            'type' => 'market', 'title' => 'Market Comma V204',
            'body' => 'Body V204', 'country' => 'Malaysia',
            'status' => 'open', 'created_by' => $bd->id,
        ]);
        DB::table('bd_notes')->where('id', $note->id)
            ->update(['type' => 'market,']);

        $this->actingAs($bd);
        request()->query->replace([]);
        $page = new BdMarket;
        $page->mount();
        $this->assertSame(1, $page->noteTotals['market'] ?? null);
        $this->assertContains($note->id,
            array_column($page->notesByType['market'] ?? [], 'id'));
        $this->assertArrayNotHasKey('_other', $page->notesByType);
    }

    public function test_v204_qc_decision_trailing_comma_duplicate(): void
    {
        $quality = $this->staff(StaffRole::QualityExport, 'Quality V204');
        $check = QualityCheck::create([
            'product' => 'Mango V204', 'grade' => 'A',
            'note' => 'Good V204', 'decision' => 'pass',
            'score' => 5, 'checked_by' => $quality->id,
        ]);
        DB::table('quality_checks')->where('id', $check->id)
            ->update(['decision' => 'pass,']);

        // 'pass,' twin thakle hubhu check abar save hobe na.
        $this->actingAs($quality)->post(
            route('export.quality-checks.store'), [
                'product' => 'Mango V204', 'grade' => 'A',
                'note' => 'Good V204', 'decision' => 'pass',
                'score' => 5,
            ])->assertSessionHas('quality_error',
                'This quality check is already saved.');
        $this->assertSame(1, QualityCheck::count());
    }
}
