<?php

namespace App\Enums;

/**
 * Desh Maya staff role catalogue (dashboard build, Step 1).
 *
 * One person = one primary role card. Extra duties are extra permissions
 * on the same card, never a second login. Operation Manager is the only
 * role with full (100%) control, including payment and salary.
 */
enum StaffRole: string
{
    case OperationManager = 'operation_manager';
    case SalesManager = 'sales_manager';
    case BusinessDevelopment = 'business_development';
    case ContentLead = 'content_lead';
    case Creative = 'creative';
    case Social = 'social';
    case Accounts = 'accounts';
    case QualityExport = 'quality_export';
    case Viewer = 'viewer';
    case TeamMember = 'team_member';

    public function label(): string
    {
        return match ($this) {
            self::OperationManager => 'Operation Manager',
            self::SalesManager => 'Sales Manager',
            self::BusinessDevelopment => 'Business Development',
            self::ContentLead => 'Content & Brand Lead',
            self::Creative => 'Creative Designer & Video',
            self::Social => 'Social & Community',
            self::Accounts => 'Accounts & Finance',
            self::QualityExport => 'Quality & Export Ops',
            self::Viewer => 'Viewer / Auditor',
            self::TeamMember => 'Team Member',
        };
    }

    /** Role colour used for the avatar ring, badge and role card. */
    public function color(): string
    {
        return match ($this) {
            self::OperationManager => '#145a32',
            self::SalesManager => '#0f766e',
            self::BusinessDevelopment => '#d97706',
            self::ContentLead => '#7c3aed',
            self::Creative => '#db2777',
            self::Social => '#0284c7',
            self::Accounts => '#475569',
            self::QualityExport => '#65a30d',
            self::Viewer => '#6b7280',
            self::TeamMember => '#1d6fe0',
        };
    }

    /** Short badge shown on the avatar / role card. */
    public function badge(): string
    {
        return match ($this) {
            self::OperationManager => '100%',
            self::SalesManager => 'SALES',
            self::BusinessDevelopment => 'BD',
            self::ContentLead => 'CONTENT',
            self::Creative => 'CREATIVE',
            self::Social => 'SOCIAL',
            self::Accounts => 'ACCOUNTS',
            self::QualityExport => 'QUALITY',
            self::Viewer => 'VIEWER',
            self::TeamMember => 'TEAM',
        };
    }

    /**
     * Control scope: self / team / department / all_system / read_only.
     * Only Operation Manager holds all_system.
     */
    public function scope(): string
    {
        return match ($this) {
            self::OperationManager => 'all_system',
            self::SalesManager => 'team',
            self::Accounts, self::QualityExport => 'department',
            self::Viewer => 'read_only',
            default => 'self',
        };
    }

    /**
     * Sensitive control flags. Release-level flags (payment, salary,
     * delete, export, user_management) belong to Operation Manager only;
     * Accounts may prepare money records, Quality may hold a shipment.
     *
     * @return list<string>
     */
    public function sensitiveFlags(): array
    {
        return match ($this) {
            self::OperationManager => ['payment', 'salary', 'delete', 'export', 'user_management'],
            self::Accounts => ['payment_prepare', 'salary_prepare'],
            self::QualityExport => ['quality_hold'],
            default => [],
        };
    }

    public function hasSensitiveFlag(string $flag): bool
    {
        return in_array($flag, $this->sensitiveFlags(), true);
    }

    public function isOperationManager(): bool
    {
        return $this === self::OperationManager;
    }

    public function panelId(): string
    {
        // Shared-core decision (Step 1): Sales, Business Development and Quality & Export keep
        // their dedicated panels; every other staff role works inside the
        // operation-manager panel for now, seeing only its own permitted
        // sidebar items (see config/dashboard.php). Dedicated panels can
        // be split out later without changing role values.
        return match ($this) {
            self::SalesManager => 'sales-manager',
            self::BusinessDevelopment => 'business-development',
            self::QualityExport => 'quality-export',
            self::TeamMember => 'team',
            default => 'operation-manager',
        };
    }
}
