<?php

namespace App\Filament\Operations\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Schema;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** System Health (Step 9, OM): safe checks, no secrets shown. */
class SystemHealth extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|\UnitEnum|null $navigationGroup = 'System';
    protected static ?string $navigationLabel = 'System Health';
    protected static ?string $title = 'System Health';
    protected static ?int $navigationSort = 5;
    protected static ?string $slug = 'system-health';
    protected string $view = 'filament.operations.pages.system-health';

    public static function canAccess(): bool
    {
        $user = Auth::user();
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public array $checks = [];

    public function mount(): void
    {
        $tables = ['users', 'audit_logs', 'user_presences', 'attendance_sessions',
            'work_intake_items', 'tasks', 'conversations', 'messages', 'daily_updates',
            'qa_reviews', 'approval_requests', 'salary_structures', 'payroll_runs',
            'payslips', 'payments', 'products', 'quote_requests', 'settings'];
        foreach ($tables as $table) {
            try { $ok = Schema::hasTable($table); }
            catch (\Throwable $e) { report($e); $ok = false; }
            $this->checks[] = ['label' => 'Table: '.$table, 'ok' => $ok,
                'note' => $ok ? 'Present' : 'Missing — migration has not run yet'];
        }
        $this->checks[] = ['label' => 'Storage link (public/storage)', 'ok' => file_exists(public_path('storage')),
            'note' => 'Created by deploy script; needed for uploaded identity/task files'];
        $this->checks[] = ['label' => 'Queue connection', 'ok' => true,
            'note' => (string) config('queue.default', 'sync')];
        $this->checks[] = ['label' => 'Cache store', 'ok' => true,
            'note' => (string) config('cache.default', 'file')];
        $this->checks[] = ['label' => 'App environment', 'ok' => app()->environment('production'),
            'note' => app()->environment().' · debug '.(config('app.debug') ? 'ON (turn off in production)' : 'off')];
        $this->checks[] = ['label' => 'Deploy workflow', 'ok' => true,
            'note' => 'Push to main runs tests, then production deploy + homepage health check'];
    }
}
