<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Models\AuditLog;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ExportImportService;
use App\Support\StaleStamp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V175 OM: CSV import OM identity, dashboard options stamp, SOP toggle lock. */
class V175OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v175_import_cannot_change_other_om_identity(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Importer V175');
        $otherOm = $this->staff(StaffRole::OperationManager, 'Other OM V175');
        $otherOm->forceFill([
            'employee_code' => 'DM-OM175', 'designation' => 'Manager',
            'phone' => '01711111111',
        ])->save();
        $row = [[
            'name' => 'Changed Name', 'email' => $otherOm->email,
            'role' => 'operation_manager', 'employee_code' => 'DM-NEW175',
            'designation' => 'Changed Boss', 'phone' => '01722222222',
        ]];

        // Onno OM er identity CSV diye bodlabe na, note ashbe.
        $result = app(ExportImportService::class)
            ->importConfirm($om, 'employees', $row);
        $fresh = $otherOm->fresh();
        $this->assertSame('Other OM V175', $fresh->name);
        $this->assertSame('DM-OM175', $fresh->employee_code);
        $this->assertSame('Manager', $fresh->designation);
        $this->assertSame('01711111111', $fresh->phone);
        $this->assertStringContainsString(
            'Operation Manager details not changed by import',
            implode(' ', $result['notes']));

        // Nijer row import hole identity bodlabe.
        $selfRow = [[
            'name' => 'Importer Renamed V175', 'email' => $om->email,
            'role' => 'operation_manager', 'employee_code' => '',
            'designation' => '', 'phone' => '',
        ]];
        app(ExportImportService::class)
            ->importConfirm($om, 'employees', $selfRow);
        $this->assertSame('Importer Renamed V175', $om->fresh()->name);

        // Admin actor OM identity import diye bodlate parbe.
        $admin = $this->staff(StaffRole::OperationManager, 'Admin V175');
        $admin->forceFill(['is_admin' => true])->save();
        app(ExportImportService::class)
            ->importConfirm($admin, 'employees', $row);
        $this->assertSame('Changed Name', $otherOm->fresh()->name);
        $this->assertSame('DM-NEW175', $otherOm->fresh()->employee_code);

        // Sadharon employee identity OM import e ager motoi bodlabe.
        $worker = $this->staff(StaffRole::Creative, 'Worker V175');
        app(ExportImportService::class)->importConfirm($om, 'employees', [[
            'name' => 'Worker Renamed V175', 'email' => $worker->email,
            'role' => 'creative', 'employee_code' => '',
            'designation' => '', 'phone' => '',
        ]]);
        $this->assertSame('Worker Renamed V175', $worker->fresh()->name);
    }

    public function test_v175_dashboard_options_stale_stamp_rejected(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Options V175');
        $worker = $this->staff(StaffRole::Creative, 'Worker Options V175');
        $stamp = StaleStamp::make($worker->fresh(),
            StaleStamp::DASHBOARD_OPTIONS);

        // Onno OM age save kore fello (stamp chara purono form).
        $this->actingAs($om)->post(
            route('dashboard-options.update', $worker->id),
            ['sidebar' => ['money' => []]])
            ->assertSessionHas('control_status');
        $this->assertSame([],
            $worker->fresh()->dashboard_options['sidebar']['money']);

        // Stale tab er save + reset duitai atkabe.
        $this->post(route('dashboard-options.update', $worker->id), [
            'sidebar' => ['money' => ['payments']],
            'expected_updated_at' => $stamp,
        ])->assertSessionHas('control_error');
        $this->assertSame([],
            $worker->fresh()->dashboard_options['sidebar']['money']);
        $this->post(route('dashboard-options.update', $worker->id), [
            'reset' => 1, 'expected_updated_at' => $stamp,
        ])->assertSessionHas('control_error');
        $this->assertSame([],
            $worker->fresh()->dashboard_options['sidebar']['money']);

        // Fresh stamp diye save cholbe, duplicate item ekbar-i thakbe.
        $freshStamp = StaleStamp::make($worker->fresh(),
            StaleStamp::DASHBOARD_OPTIONS);
        $this->post(route('dashboard-options.update', $worker->id), [
            'sidebar' => ['money' => ['payments', 'payments']],
            'expected_updated_at' => $freshStamp,
        ])->assertSessionHas('control_status');
        $this->assertSame(['payments'],
            $worker->fresh()->dashboard_options['sidebar']['money']);
    }

    public function test_v175_sop_toggle_desired_double_submit_one_audit(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Toggle V175');
        $template = TaskTemplate::create([
            'name' => 'SOP Toggle V175', 'checklist' => [],
            'assets' => [], 'is_active' => true,
        ]);

        $this->actingAs($om)->post(
            route('sop.templates.toggle', $template->id),
            ['is_active' => '0'])->assertSessionHas('control_status');
        $this->post(route('sop.templates.toggle', $template->id),
            ['is_active' => '0'])->assertSessionHas('control_status');
        $this->assertFalse((bool) $template->fresh()->is_active);
        $this->assertSame(1, AuditLog::where(
            'action', 'sop_template.toggled')->count());

        // Desired na pathale fresh state theke flip hobe.
        $this->post(route('sop.templates.toggle', $template->id))
            ->assertSessionHas('control_status');
        $this->assertTrue((bool) $template->fresh()->is_active);
        $this->assertSame(2, AuditLog::where(
            'action', 'sop_template.toggled')->count());
    }
}
