<?php

return [
    'shared_password' => env('STAFF_SHARED_PASSWORD'),
    // Initial passwords for NEW staff accounts only. StaffUsersSeeder is
    // create-only: it never overwrites an existing account's password
    // or active state, so changing these later cannot reset a login.
    'passwords' => [
        'operation_manager' => env('STAFF_OPERATION_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'sales_manager' => env('STAFF_SALES_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'business_development' => env('STAFF_BUSINESS_DEVELOPMENT_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'quality_export' => env('STAFF_QUALITY_EXPORT_PASSWORD'),
        'team_member' => env('STAFF_TEAM_MEMBER_PASSWORD'),
    ],
];
