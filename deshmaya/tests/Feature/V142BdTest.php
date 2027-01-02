<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Staff\Pages\BdMarket;
use App\Models\Task;
use App\Models\User;
use App\Services\DailyUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** V142 BD: full payslip, clear assign labels, legacy daily casing. */
class V142BdTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v142_bd_full_payslip_page_and_market_link(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Payslip V142');

        $this->actingAs($bd)->get('/business-development/my-payslip')
            ->assertOk()->assertSee('My payslip');
        $this->get('/business-development/market')->assertOk()
            ->assertSee('/business-development/my-payslip', false)
            ->assertSee('Open full payslip');
    }

    public function test_v142_bd_assign_labels_disambiguate_masked_names(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Assign V142');
        $one = $this->staff(StaffRole::Social, 'buyer142@example.com');
        $two = $this->staff(StaffRole::Creative, 'other142@example.com');
        $viewer = $this->staff(StaffRole::Viewer, 'Viewer BD V142');

        $this->actingAs($bd);
        $page = new BdMarket;
        $page->mount();
        $people = array_column($page->people, 'name', 'id');
        $this->assertSame('Hidden #'.$one->id, $people[$one->id]);
        $this->assertSame('Hidden #'.$two->id, $people[$two->id]);
        $this->assertArrayNotHasKey($viewer->id, $people);
    }

    public function test_v142_daily_autofill_legacy_task_casing(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Daily V142');
        $done = Task::create([
            'title' => 'Legacy done V142', 'assigned_to' => $bd->id,
            'status' => 'approved', 'priority' => 'normal',
            'completed_at' => now('Asia/Dhaka')->setTime(12, 0)->setTimezone('UTC'),
        ]);
        $blocked = Task::create([
            'title' => 'Legacy blocked V142', 'assigned_to' => $bd->id,
            'status' => 'blocked', 'priority' => 'normal',
            'blocked_reason' => 'Waiting buyer',
        ]);
        DB::table('tasks')->where('id', $done->id)->update(['status' => 'Approved']);
        DB::table('tasks')->where('id', $blocked->id)->update(['status' => 'Blocked']);

        $fill = app(DailyUpdateService::class)->autoFill($bd);
        $this->assertStringContainsString('Legacy done V142', $fill['done']);
        $this->assertStringContainsString('Legacy blocked V142', $fill['blockers']);
    }

    public function test_v142_bd_inbox_invalid_role_safe(): void
    {
        $bd = $this->staff(StaffRole::BusinessDevelopment, 'BD Inbox V142');
        $legacy = $this->staff(StaffRole::Social, 'Legacy Inbox V142');
        DB::table('users')->where('id', $legacy->id)
            ->update(['role' => 'legacy_role']);

        $this->actingAs($bd)->get('/business-development/inbox')->assertOk()
            ->assertDontSee('Legacy Inbox V142');
    }
}
