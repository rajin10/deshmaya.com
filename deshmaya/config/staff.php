<?php

return [
    'shared_password' => env('STAFF_SHARED_PASSWORD'),
    // One-time temporary OM login (hash only, production only). Remove after first login + password change.
    'temporary_operation_manager_password_hash' => '$2y$12$b8E14lZaw0IRlhqzHKzFV.vyvKYapu9qH10EZjkkgEQilDsxXOv0W',
    // One-time temporary Quality & Export login (hash only, production only). Remove after first login + password change.
    'temporary_quality_export_password_hash' => '$2y$12$odBoqrUXvy676SVMifAtEefP6Kkz7mnzEeP7XpdpZqRXGbpTPsQF6',
    'passwords' => [
        'operation_manager' => env('STAFF_OPERATION_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'sales_manager' => env('STAFF_SALES_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'business_development' => env('STAFF_BUSINESS_DEVELOPMENT_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'quality_export' => env('STAFF_QUALITY_EXPORT_PASSWORD'),
    ],
];
