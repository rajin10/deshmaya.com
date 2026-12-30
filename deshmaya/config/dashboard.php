<?php

/*
|--------------------------------------------------------------------------
| Desh Maya dashboard configuration (build Step 1 — foundation)
|--------------------------------------------------------------------------
|
| Sidebar tree, per-role default visibility, Operation Manager identity
| branding defaults and presence heartbeat. Operation Manager can override
| visibility per role/user at runtime (users.dashboard_options); this file
| is the default layer only.
|
*/

return [

    // Presence heartbeat: passive "who is active" signal every N minutes.
    // Login / check-in / break / task-timer updates are always instant.
    'heartbeat_minutes' => 5,
    'presence' => [
        'online_within_minutes' => 11,   // one missed beat tolerated
        'idle_after_minutes' => 15,      // heartbeat arriving, no activity
        'offline_after_minutes' => 15,   // no heartbeat
    ],

    /*
     * Attendance rules (Step 4). DEFAULTS ONLY — shift time, weekly off,
     * late grace and update cut-off are NOT yet locked by Fahad; change
     * here (or later via Settings) without touching logic.
     * Presence (heartbeat) is separate from attendance (check-in/hours).
     */
    'attendance' => [
        'timezone' => 'Asia/Dhaka',
        'shift_start' => '09:00',
        'shift_end' => '18:00',
        'late_grace_minutes' => 15,
        'standard_minutes' => 480,        // standard worked minutes/day (overtime beyond)
        'weekly_off' => ['Friday'],
        'daily_update_cutoff' => '21:00',
    ],

    /*
     * Salary + payment (Step 8). DEFAULTS ONLY — fixed vs attendance
     * deduction mode, working days and payment limits are NOT yet
     * locked by Fahad. OM 100% control; Accounts prepares only.
     */
    'salary' => [
        'mode' => 'fixed',               // fixed | attendance
        'currency' => 'BDT',
        'working_days' => 26,
        'absent_day_fraction' => 1.0,    // attendance mode only
        'late_day_fraction' => 0.0,      // attendance mode only
        'unpaid_leave_deduct' => true,
    ],
    'payment' => [
        'currency' => 'BDT',
        // Per-role prepare limit (BDT); OM unlimited. null = no limit.
        'limits' => [
            'accounts' => 50000,
            'sales_manager' => 0,
            'business_development' => 0,
            'content_lead' => 0,
            'creative' => 0,
            'social' => 0,
            'quality_export' => 0,
            'viewer' => 0,
            'team_member' => 0,
        ],
    ],

    // Operation Manager identity medallion (fixed round place, centre top
    // of the main view). Runtime source is Settings -> Identity Branding
    // (site-settings 'identity' group); these are the fallbacks.
    'identity' => [
        'media_type' => 'photo',         // photo | video | gif
        'media_path' => null,
        'fallback_photo' => null,
        'ring_color' => '#145a32',
        'glass' => [
            'background' => 'rgba(4, 63, 41, 0.46)',
            'blur_px' => 18,
            'opacity' => 0.46,
        ],
        // Perfect sizing by area; shrinks on scroll, stays fixed.
        'sizes' => [
            'desktop' => 96,
            'laptop' => 80,
            'tablet' => 68,
            'mobile' => 56,
            'scrolled' => 44,
        ],
    ],

    // Sidebar order: daily work at the top, system at the bottom.
    // OM76: items are the real Operation Manager pages only (26).
    // Badges show actionable counts only.
    'sidebar' => [
        'command' => [
            'label' => 'Command',
            'items' => [
                'overview' => ['label' => 'Overview', 'icon' => 'heroicon-o-squares-2x2'],
                'action_centre' => ['label' => 'Action Centre', 'icon' => 'heroicon-o-bolt', 'badge' => 'action_centre'],
                'work_intake' => ['label' => 'Work Intake', 'icon' => 'heroicon-o-inbox-arrow-down', 'badge' => 'work_intake'],
                'approvals' => ['label' => 'Approvals', 'icon' => 'heroicon-o-check-badge', 'badge' => 'approvals'],
            ],
        ],
        'people' => [
            'label' => 'People',
            'items' => [
                'employees' => ['label' => 'Employees', 'icon' => 'heroicon-o-users'],
                'attendance' => ['label' => 'Attendance', 'icon' => 'heroicon-o-clock'],
                'roles_control' => ['label' => 'Roles & Control', 'icon' => 'heroicon-o-identification'],
                'dashboard_options' => ['label' => 'Dashboard Options', 'icon' => 'heroicon-o-adjustments-horizontal'],
            ],
        ],
        'work' => [
            'label' => 'Work',
            'items' => [
                'my_tasks' => ['label' => 'My Tasks', 'icon' => 'heroicon-o-clipboard-document-list'],
                'assign_board' => ['label' => 'Assign Board', 'icon' => 'heroicon-o-view-columns'],
                'daily_updates' => ['label' => 'Daily Updates', 'icon' => 'heroicon-o-pencil-square'],
                'quality_review' => ['label' => 'Quality Review', 'icon' => 'heroicon-o-shield-check', 'badge' => 'quality_review'],
                'sop_assets' => ['label' => 'SOP & Asset Library', 'icon' => 'heroicon-o-folder-open'],
            ],
        ],
        'conversation' => [
            'label' => 'Conversation',
            'items' => [
                'inbox' => ['label' => 'Inbox', 'icon' => 'heroicon-o-chat-bubble-left-right', 'badge' => 'unread_messages'],
                'team_channel' => ['label' => 'Team Channel', 'icon' => 'heroicon-o-chat-bubble-bottom-center-text'],
                'broadcast' => ['label' => 'Broadcast', 'icon' => 'heroicon-o-megaphone'],
                'announcements' => ['label' => 'Announcements', 'icon' => 'heroicon-o-speaker-wave'],
            ],
        ],
        'business' => [
            'label' => 'Business',
            'items' => [
                'business_overview' => ['label' => 'Business Overview', 'icon' => 'heroicon-o-globe-alt'],
            ],
        ],
        'money' => [
            'label' => 'Money',
            'items' => [
                'payments' => ['label' => 'Payments', 'icon' => 'heroicon-o-banknotes', 'badge' => 'payments_due'],
                'salary_payroll' => ['label' => 'Salary & Payroll', 'icon' => 'heroicon-o-wallet'],
                'advances' => ['label' => 'Advances', 'icon' => 'heroicon-o-arrow-uturn-left'],
            ],
        ],
        'reports' => [
            'label' => 'Reports',
            'items' => [
                'reports' => ['label' => 'Reports', 'icon' => 'heroicon-o-presentation-chart-line'],
                'export_import' => ['label' => 'Export / Import', 'icon' => 'heroicon-o-arrow-down-tray'],
            ],
        ],
        'system' => [
            'label' => 'System',
            'items' => [
                'identity_branding' => ['label' => 'Identity Branding', 'icon' => 'heroicon-o-identification'],
                'audit_log' => ['label' => 'Audit Log', 'icon' => 'heroicon-o-list-bullet'],
                'system_health' => ['label' => 'System Health', 'icon' => 'heroicon-o-heart'],
            ],
        ],
    ],

    /*
     * Default sidebar visibility per role ('*' = whole group).
     * Operation Manager sees everything. Other roles see their own work,
     * conversation, attendance, own payslip entry (salary_payroll shows
     * own payslip only) and their role module. OM can override per user.
     * Overview + Action Centre always show (ControlsSidebarVisibility).
     */
    'defaults' => [
        'operation_manager' => [
            'sidebar' => [
                'command' => '*', 'people' => '*', 'work' => '*',
                'conversation' => '*', 'business' => '*', 'money' => '*',
                'reports' => '*', 'system' => '*',
            ],
        ],
        'sales_manager' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates', 'sop_assets'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'business' => ['business_overview'],
                'money' => ['salary_payroll'],
                'reports' => ['reports'],
            ],
        ],
        'business_development' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates', 'sop_assets'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'business' => ['business_overview'],
                'money' => ['salary_payroll'],
                'reports' => ['reports'],
            ],
        ],
        'content_lead' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates', 'sop_assets'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'business' => ['business_overview'],
                'money' => ['salary_payroll'],
                'reports' => ['reports'],
            ],
        ],
        'creative' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates', 'sop_assets'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'business' => ['business_overview'],
                'money' => ['salary_payroll'],
                'reports' => ['reports'],
            ],
        ],
        'social' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates', 'sop_assets'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'business' => ['business_overview'],
                'money' => ['salary_payroll'],
                'reports' => ['reports'],
            ],
        ],
        'accounts' => [
            'sidebar' => [
                'command' => ['overview', 'approvals'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates', 'sop_assets'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'business' => ['business_overview'],
                'money' => ['payments', 'salary_payroll', 'advances'],
                'reports' => ['reports', 'export_import'],
            ],
        ],
        'quality_export' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates', 'quality_review', 'sop_assets'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'business' => ['business_overview'],
                'money' => ['salary_payroll'],
                'reports' => ['reports'],
            ],
        ],
        'viewer' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'reports' => ['reports'],
            ],
        ],
        'team_member' => [
            'sidebar' => [
                'command' => ['overview'],
                'people' => ['attendance'],
                'work' => ['my_tasks', 'daily_updates'],
                'conversation' => ['inbox', 'team_channel', 'announcements'],
                'money' => ['salary_payroll'],
            ],
        ],
    ],
];
