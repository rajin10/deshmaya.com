<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\SalaryStructure;
use App\Models\User;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V178 OM: salary structure stale tab, visible control text. */
class V178OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v178_salary_structure_stale_tab_blocked(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Salary V178');
        $worker = $this->staff(StaffRole::Creative, 'Worker Salary V178');

        $this->actingAs($om)->post(route('salary.structures.store'), [
            'user_id' => $worker->id, 'basic' => '50000',
        ])->assertSessionHas('money_status');
        $structure = SalaryStructure::where('user_id', $worker->id)
            ->firstOrFail();
        $oldStamp = StaleStamp::make($structure->fresh(),
            StaleStamp::SALARY_STRUCTURE);

        // Onno tab e change — fresh stamp diye cholbe.
        $this->post(route('salary.structures.store'), [
            'user_id' => $worker->id, 'basic' => '60000',
            'expected_updated_at' => $oldStamp,
        ])->assertSessionHas('money_status')
            ->assertSessionMissing('money_error');
        $this->assertSame('60000.00',
            (string) $structure->fresh()->basic);

        // Purono tab er stamp diye save badha, value thakbe.
        $this->post(route('salary.structures.store'), [
            'user_id' => $worker->id, 'basic' => '55000',
            'expected_updated_at' => $oldStamp,
        ])->assertSessionHas('money_error');
        $this->assertSame('60000.00',
            (string) $structure->fresh()->basic);

        // Stamp chara purono form ager motoi cholbe.
        $this->post(route('salary.structures.store'), [
            'user_id' => $worker->id, 'basic' => '61000',
        ])->assertSessionHas('money_status');
        $this->assertSame('61000.00',
            (string) $structure->fresh()->basic);
    }

    public function test_v178_salary_page_no_visible_control_text(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/salary-payroll.blade.php'));
        $this->assertStringNotContainsString('100% control', $blade);
        $this->assertStringContainsString('expected_updated_at', $blade);
    }
}
