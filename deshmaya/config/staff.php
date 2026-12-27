<?php

return [
    'shared_password' => env('STAFF_SHARED_PASSWORD'),
    'passwords' => [
        'operation_manager' => env('STAFF_OPERATION_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'sales_manager' => env('STAFF_SALES_MANAGER_PASSWORD', env('STAFF_SHARED_PASSWORD')),
        'business_development' => env('STAFF_BUSINESS_DEVELOPMENT_PASSWORD', env('STAFF_SHARED_PASSWORD')),
    ],
];
