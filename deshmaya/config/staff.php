<?php

return [
    'shared_password' => env('STAFF_SHARED_PASSWORD'),
    // One-time temporary OM login (hash only, production only). Remove after first login + password change.
    'temporary_operation_manager_password_hash' => '$2y$12$b8E14lZaw0IRlhqzHKzFV.vyvKYapu9qH10EZjkkgEQilDsxXOv0W',
    // One-time temporary Quality & Export login (hash only, production only). Remove after first login + password change.
    'temporary_quality_export_password_hash' => '$2y$12$jcM7CazWOmNDYQQpAE18PeViPQ5YYzDgnAHd1XDuRbnHf4Or9Kxqe',
    // One-time temporary Team Member login (hash only, production only). Remove after first login + password change.
    'temporary_team_member_password_hash' => '$2y$12$jode836uZDdR3bEZt8OT5u8oK5pNcyd5o2IPr5SmyvY1NuH2kD452',
    'passwords' => [
        'operation_manager' => env('STAFF_OPERATION_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'sales_manager' => env('STAFF_SALES_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'business_development' => env('STAFF_BUSINESS_DEVELOPMENT_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'quality_export' => env('STAFF_QUALITY_EXPORT_PASSWORD'),
        'team_member' => env('STAFF_TEAM_MEMBER_PASSWORD'),
    ],
];
