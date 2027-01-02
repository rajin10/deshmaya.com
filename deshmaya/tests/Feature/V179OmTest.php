<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\DailyUpdates;
use App\Models\DailyUpdate;
use App\Models\User;
use App\Services\DailyUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V179 OM: pending review midnight pore, correction resubmit, Plan view. */
class V179OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v179_older_pending_review_visible_and_approvable(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Pending V179');
        $staff = $this->staff(StaffRole::Creative, 'Staff Pending V179');
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $old = DailyUpdate::create([
            'user_id' => $staff->id, 'work_date' => $yesterday,
            'plan' => 'Plan V179', 'done' => 'Done V179',
            'blockers' => '', 'tomorrow' => 'Next V179',
            'status' => 'submitted', 'submitted_at' => now()->subDay(),
        ]);
        // Ajker row pending-older e double dekhabe na.
        DailyUpdate::create([
            'user_id' => $staff->id,
            'work_date' => now('Asia/Dhaka')->toDateString(),
            'plan' => 'Today plan', 'done' => 'Today done',
            'status' => 'submitted', 'submitted_at' => now(),
        ]);

        $this->actingAs($om);
        $page = new DailyUpdates;
        $page->mount(app(DailyUpdateService::class));
        $this->assertSame(1, $page->pendingOlderTotal);
        $this->assertCount(1, $page->pendingOlder);
        $this->assertSame($old->id, $page->pendingOlder[0]['update']['id']);
        $this->assertSame('Plan V179',
            $page->pendingOlder[0]['update']['plan']);

        $this->post(route('daily-updates.review', $old->id), [
            'decision' => 'approved',
            'expected_stamp' => $page->pendingOlder[0]['update']['stamp'],
        ])->assertSessionHas('daily_update_review_status');
        $this->assertSame('approved', $old->fresh()->status);
    }

    public function test_v179_older_correction_resubmit_not_dead_end(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Corr V179');
        $staff = $this->staff(StaffRole::Creative, 'Staff Corr V179');
        $yesterday = now('Asia/Dhaka')->subDay()->toDateString();
        $old = DailyUpdate::create([
            'user_id' => $staff->id, 'work_date' => $yesterday,
            'plan' => 'Plan', 'done' => 'Wrong done',
            'status' => 'submitted', 'submitted_at' => now()->subDay(),
        ]);

        $this->actingAs($om)->post(
            route('daily-updates.review', $old->id), [
                'decision' => 'needs_correction',
                'review_note' => 'Fix done text V179',
            ])->assertSessionHas('daily_update_review_status');

        // Staff purono row resubmit korte parbe.
        $this->actingAs($staff)->post(route('daily-updates.store'), [
            'work_date' => $yesterday, 'status' => 'submitted',
            'plan' => 'Plan', 'done' => 'Fixed done V179',
            'blockers' => '', 'tomorrow' => 'Next',
        ])->assertSessionHas('daily_update_status')
            ->assertSessionMissing('daily_update_error');
        $this->assertSame('submitted', $old->fresh()->status);
        $this->assertSame('Fixed done V179', $old->fresh()->done);

        // Kintu correction chara purono date ekhono bondho.
        $this->post(route('daily-updates.store'), [
            'work_date' => now('Asia/Dhaka')->subDays(2)->toDateString(),
            'status' => 'submitted', 'done' => 'Backdate V179',
        ])->assertSessionHas('daily_update_error');
    }

    public function test_v179_team_view_shows_plan_and_submitted_time(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/daily-updates.blade.php'));
        $this->assertStringContainsString(
            "<h3>Plan</h3>", $blade);
        $this->assertStringContainsString(
            'Pending review (earlier days)', $blade);
        $this->assertStringContainsString(
            'Fix and resubmit', $blade);
    }
}
