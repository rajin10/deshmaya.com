<?php

return [
    'shared_password' => env('STAFF_SHARED_PASSWORD'),
    // One-time temporary OM login (hash only). Remove after first login + password change.
    'temporary_operation_manager_password_hash' => '$2y$12$2hjRXoXzLe0CmSqKzQiQ9u0MkpQeIsBs.ncJtTVNuD1QnIWog0h/W',
    'passwords' => [
        'operation_manager' => env('STAFF_OPERATION_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'sales_manager' => env('STAFF_SALES_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'business_development' => env('STAFF_BUSINESS_DEVELOPMENT_PASSWORD', env('STAFF_SHARED_PASSWORD')),
    ],
];
