<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\IdentityBranding;
use App\Models\AuditLog;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** V176 OM: SOP invisible lines, identity contact, no-op audit, correction JSON reject. */
class V176OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v176_sop_template_invisible_lines_dropped(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM SOP V176');

        $this->actingAs($om)->post(route('sop.templates.store'), [
            'name' => 'SOP Lines V176',
            'checklist' => "Step one\n\u{200B}\nStep two",
            'assets' => "\u{200B}\nAsset note",
        ])->assertSessionHas('control_status');

        $template = TaskTemplate::where('name', 'SOP Lines V176')
            ->firstOrFail();
        $this->assertSame(['Step one', 'Step two'], $template->checklist);
        $this->assertSame(['Asset note'], $template->assets);

        // Edit eo invisible line blank row hobe na.
        $this->post(route('sop.templates.update', $template->id), [
            'name' => 'SOP Lines V176',
            'checklist' => "Only step\n\u{200D}",
            'assets' => "\u{200B}",
        ])->assertSessionHas('control_status');
        $this->assertSame(['Only step'], $template->fresh()->checklist);
        $this->assertSame([], $template->fresh()->assets);
    }

    public function test_v176_identity_name_designation_contact_rejected(): void
    {
        $attempt = function (array $data, string $key): void {
            $page = new IdentityBranding;
            $page->data = $data + [
                'om_media_type' => 'photo', 'om_media_path' => '',
            ];
            try {
                $page->save(app(SettingService::class));
                $this->fail('Contact-ola identity save hoye gelo');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        };

        // Name e phone, designation e email — duitai badha.
        $attempt(['om_name' => 'Manager 01712345678',
            'om_designation' => 'Operation Manager'], 'data.om_name');
        $attempt(['om_name' => 'Manager',
            'om_designation' => 'boss@example.com'], 'data.om_designation');
        // Bhag kore bosaleo jora dile phone — badha.
        $attempt(['om_name' => 'Manager 01712',
            'om_designation' => '345678'], 'data.om_name');

        $this->assertSame(0, AuditLog::where(
            'action', 'identity_branding.updated')->count());
    }

    public function test_v176_noop_employee_and_dashboard_save_no_audit(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Noop V176');
        $worker = $this->staff(StaffRole::Creative, 'Worker Noop V176');
        $worker->forceFill([
            'designation' => 'Designer', 'employee_code' => 'DM-176',
            'phone' => '01711111111',
        ])->save();
        $same = [
            'role' => 'creative', 'designation' => 'Designer',
            'employee_code' => 'DM-176', 'phone' => '01711111111',
            'is_active' => '1',
        ];

        // Hubohu ek-i save duibar — audit ektao na.
        $this->actingAs($om)->post(
            route('employees.update', $worker->id), $same)
            ->assertSessionHas('control_status');
        $this->post(route('employees.update', $worker->id), $same)
            ->assertSessionHas('control_status');
        $this->assertSame(0, AuditLog::where(
            'action', 'employee.updated')->count());

        // Asol change e audit ekta-i.
        $this->post(route('employees.update', $worker->id),
            array_merge($same, ['designation' => 'Senior Designer']))
            ->assertSessionHas('control_status');
        $this->assertSame('Senior Designer', $worker->fresh()->designation);
        $this->assertSame(1, AuditLog::where(
            'action', 'employee.updated')->count());

        // Dashboard options: prothom save audit, ek-i re-save na,
        // reset asol change, dwitiyo reset no-op.
        $this->post(route('dashboard-options.update', $worker->id),
            ['sidebar' => ['money' => []]])
            ->assertSessionHas('control_status');
        $this->post(route('dashboard-options.update', $worker->id),
            ['sidebar' => ['money' => []]])
            ->assertSessionHas('control_status');
        $this->assertSame(1, AuditLog::where(
            'action', 'dashboard_options.updated')->count());
        $this->post(route('dashboard-options.update', $worker->id),
            ['reset' => 1])->assertSessionHas('control_status');
        $this->post(route('dashboard-options.update', $worker->id),
            ['reset' => 1])->assertSessionHas('control_status');
        $this->assertSame(2, AuditLog::where(
            'action', 'dashboard_options.updated')->count());
    }

    public function test_v176_attendance_correction_json_reject_is_422(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Correct V176');
        $worker = $this->staff(StaffRole::Creative, 'Worker Correct V176');
        $tomorrow = now('Asia/Dhaka')->addDay()->toDateString();
        $today = now('Asia/Dhaka')->toDateString();

        // JSON caller future-date reject e 302 HTML na, 422 JSON.
        $this->actingAs($om)->postJson(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $tomorrow,
            'status' => 'present', 'reason' => 'Fix V176',
        ])->assertStatus(422)
            ->assertJson(['ok' => false])
            ->assertJsonFragment(
                ['message' => 'Work date cannot be in the future.']);

        // Change chara correction o JSON 422.
        $this->postJson(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $today,
            'reason' => 'Fix V176',
        ])->assertStatus(422)->assertJson(['ok' => false]);

        // Blade form e ager motoi redirect + session error.
        $this->post(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $tomorrow,
            'status' => 'present', 'reason' => 'Fix V176',
        ])->assertSessionHas('attendance_error');

        // Sothik JSON correction success JSON-i ferot.
        $this->postJson(route('attendance.correct'), [
            'user_id' => $worker->id, 'work_date' => $today,
            'status' => 'present', 'reason' => 'Fix V176',
        ])->assertOk()->assertJson(['ok' => true]);
    }
}
