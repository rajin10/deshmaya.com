<?php

namespace App\Enums;

enum StaffRole: string
{
    case OperationManager = 'operation_manager';
    case SalesManager = 'sales_manager';
    case BusinessDevelopment = 'business_development';

    public function panelId(): string
    {
        return match ($this) {
            self::OperationManager => 'operation-manager',
            self::SalesManager => 'sales-manager',
            self::BusinessDevelopment => 'business-development',
        };
    }
}
