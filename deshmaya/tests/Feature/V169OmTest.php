<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\PayrollRun;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V169 OM: report money minor-unit, SOP template edit/toggle. */
class V169OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v169_report_payroll_total_exact_minor(): void
    {
        $month = now('Asia/Dhaka')->format('Y-m');
        $prev = now('Asia/Dhaka')->subMonth()->format('Y-m');
        PayrollRun::create(['month' => $month, 'status' => 'released',
            'total_net' => '9999999999.99']);
        PayrollRun::create(['month' => $prev, 'status' => 'released',
            'total_net' => '0.01']);
        $report = app(ReportService::class)->payroll(
            Carbon::parse($prev.'-01', 'Asia/Dhaka'),
            Carbon::parse($month.'-01', 'Asia/Dhaka')->endOfMonth());
        $this->assertSame('10000000000.00', $report['released_total']);
        $this->assertSame('0.00', $report['draft_total']);
    }

    public function test_v169_sop_template_edit_and_toggle(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM SOP V169');
        $sales = $this->staff(StaffRole::SalesManager, 'Sales SOP V169');
        $template = TaskTemplate::create([
            'name' => 'Old SOP V169', 'brief' => 'Old brief',
            'checklist' => ['One'], 'assets' => [], 'is_active' => true,
        ]);
        $this->actingAs($om)->post(
            route('sop.templates.update', $template->id), [
                'name' => 'New SOP V169', 'brief' => 'New brief',
                'checklist' => "First\nSecond", 'assets' => 'Logo file',
            ])->assertSessionHas('control_status');
        $this->assertSame('New SOP V169', $template->fresh()->name);
        $this->assertSame(['First', 'Second'],
            $template->fresh()->checklist);

        // Off korle picker theke jabe, abar on hobe.
        $this->post(route('sop.templates.toggle', $template->id))
            ->assertSessionHas('control_status');
        $this->assertFalse((bool) $template->fresh()->is_active);
        $this->post(route('sop.templates.toggle', $template->id))
            ->assertSessionHas('control_status');
        $this->assertTrue((bool) $template->fresh()->is_active);

        // Sales toggle/edit parbe na.
        $this->actingAs($sales)->post(
            route('sop.templates.toggle', $template->id))
            ->assertSessionHas('control_error');
        $this->assertTrue((bool) $template->fresh()->is_active);
    }
}
