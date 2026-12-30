<?php

namespace Tests\Unit;

use App\Enums\StaffRole;
use PHPUnit\Framework\TestCase;

class StaffRoleTest extends TestCase
{
    public function test_catalogue_has_all_ten_roles_with_unique_values(): void
    {
        $values = array_map(fn (StaffRole $role) => $role->value, StaffRole::cases());

        $this->assertSame([
            'operation_manager',
            'sales_manager',
            'business_development',
            'content_lead',
            'creative',
            'social',
            'accounts',
            'quality_export',
            'viewer',
            'team_member',
        ], $values);
    }

    public function test_every_role_has_label_color_badge_and_scope(): void
    {
        foreach (StaffRole::cases() as $role) {
            $this->assertNotSame('', $role->label());
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $role->color());
            $this->assertNotSame('', $role->badge());
            $this->assertContains($role->scope(), ['self', 'team', 'department', 'all_system', 'read_only']);
        }
    }

    public function test_only_operation_manager_holds_release_level_sensitive_flags(): void
    {
        foreach (StaffRole::cases() as $role) {
            foreach (['payment', 'salary', 'delete', 'export', 'user_management'] as $flag) {
                $this->assertSame(
                    $role === StaffRole::OperationManager,
                    $role->hasSensitiveFlag($flag),
                    "{$role->value} / {$flag}"
                );
            }
        }

        $this->assertTrue(StaffRole::Accounts->hasSensitiveFlag('salary_prepare'));
        $this->assertTrue(StaffRole::QualityExport->hasSensitiveFlag('quality_hold'));
    }

    public function test_panel_mapping_keeps_existing_panels_and_shares_core_for_new_roles(): void
    {
        $this->assertSame('operation-manager', StaffRole::OperationManager->panelId());
        $this->assertSame('sales-manager', StaffRole::SalesManager->panelId());
        $this->assertSame('business-development', StaffRole::BusinessDevelopment->panelId());

                $this->assertSame('quality-export', StaffRole::QualityExport->panelId());
        $this->assertSame('team', StaffRole::TeamMember->panelId());

        foreach ([StaffRole::ContentLead, StaffRole::Creative, StaffRole::Social, StaffRole::Accounts, StaffRole::Viewer] as $role) {
            $this->assertSame('operation-manager', $role->panelId());
        }
    }
}
