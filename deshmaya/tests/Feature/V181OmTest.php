<?php

namespace Tests\Feature;

use App\Enums\StaffRole;
use App\Filament\Operations\Pages\SopAssets;
use App\Models\TaskTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** V181 OM: SOP edit old gate, payment note field, templates cap notice. */
class V181OmTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(StaffRole $role, string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill(['role' => $role, 'is_active' => true])->save();

        return $user;
    }

    public function test_v181_sop_edit_old_gate(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/sop-assets.blade.php'));
        $this->assertStringContainsString(
            "old('_form') === 'sop-edit-'.\$t['id']", $blade);
        $this->assertStringContainsString(
            'name="_form" value="sop-edit-{{ $t[\'id\'] }}"', $blade);
        $this->assertStringContainsString(
            'name="_form" value="sop-create"', $blade);
        $this->assertStringContainsString(
            "old('_form') === 'sop-create'", $blade);
        // Edit values: old() sudhu nijer form hole, na hole DB value.
        $this->assertStringContainsString(
            "\$dmOldSopEdit ? old('name') : \$t['name']", $blade);
        $this->assertStringContainsString(
            "\$dmOldSopEdit ? old('brief') : \$t['brief']", $blade);
        $this->assertStringContainsString(
            "\$dmOldSopEdit ? old('checklist') : implode", $blade);
        $this->assertStringContainsString(
            "\$dmOldSopEdit ? old('assets') : implode", $blade);
        // Create old() gated — edit error create form e firbe na.
        $this->assertStringContainsString(
            "\$dmOldSopCreate ? old('name') : ''", $blade);
        $this->assertStringContainsString(
            "\$dmOldSopCreate && old('role') === \$value", $blade);
        // Error form khola thakbe.
        $this->assertStringContainsString(
            '<details @if($dmOldSopEdit) open @endif>', $blade);
    }

    public function test_v181_payment_note_field_and_labels(): void
    {
        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/payments.blade.php'));
        $this->assertStringContainsString('name="note"', $blade);
        $this->assertStringContainsString('maxlength="2000"', $blade);
        $this->assertStringContainsString(
            "\$dmOldCreate ? old('note') : ''", $blade);
        // List method label: bkash -> bKash (ucfirst e Bkash hoto).
        $this->assertStringContainsString(
            "['bank' => 'Bank', 'bkash' => 'bKash', 'nagad' => 'Nagad', "
            ."'cash' => 'Cash', 'other' => 'Other'][\$row['method']] "
            ."?? ucfirst(\$row['method'])", $blade);
        $this->assertStringContainsString(
            "ucfirst(\$row['status'])", $blade);
    }

    public function test_v181_sop_templates_total_cap_notice(): void
    {
        $om = $this->staff(StaffRole::OperationManager, 'OM Sop V181');
        for ($i = 1; $i <= 101; $i++) {
            TaskTemplate::create([
                'name' => sprintf('Template V181 %03d', $i),
                'is_active' => true,
            ]);
        }
        // Inactive: OM total e thakbe, non-manager er tay na.
        TaskTemplate::create([
            'name' => 'Template V181 inactive', 'is_active' => false,
        ]);

        $this->actingAs($om);
        $page = new SopAssets;
        $page->mount();
        $this->assertSame(102, $page->templatesTotal);
        $this->assertCount(100, $page->templates);

        $worker = $this->staff(StaffRole::Social, 'Worker Sop V181');
        $this->actingAs($worker);
        $workerPage = new SopAssets;
        $workerPage->mount();
        $this->assertSame(101, $workerPage->templatesTotal);
        $this->assertCount(100, $workerPage->templates);

        $blade = file_get_contents(resource_path(
            'views/filament/operations/pages/sop-assets.blade.php'));
        $this->assertStringContainsString(
            'Showing {{ count($templates) }} of {{ $templatesTotal }} templates',
            $blade);
    }
}
