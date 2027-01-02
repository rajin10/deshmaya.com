<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** System Health (Step 9, OM): safe checks, no secrets shown. */
class SystemHealth extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['system', 'system_health'];
    }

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
        // V124: storage name e faka file thakleo green chilo —
        // directory hishebe kaj korte hobe.
        // V146: directory thaklei green chilo — read-only
        // hole upload fail korto. Writable o lagbe.
        $storageOk = is_dir(public_path('storage'))
            && is_writable(storage_path('app/public'));
        $this->checks[] = ['label' => 'Storage link (public/storage)', 'ok' => $storageOk,
            'note' => $storageOk
                ? 'Linked and writable for uploaded identity/task files'
                : 'Missing or not writable — uploads will fail'];
        // V43: real checks, not just config names.
        $queue = (string) config('queue.default', 'sync');
        $queueOk = true; $queueNote = $queue;
        if ($queue === 'database') {
            try {
                $pending = Schema::hasTable('jobs') ? DB::table('jobs')->count() : null;
                $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null;
                // V117: failed job thakleo green chilo.
                $queueOk = $pending !== null && ($failed ?? 0) === 0;
                $queueNote = $queue.' · '.($pending ?? '—').' waiting · '.($failed ?? '—').' failed';
            } catch (\Throwable $e) { report($e); $queueOk = false; $queueNote = $queue.' · check failed'; }
        } elseif ($queue === 'sync') {
            $queueNote = 'sync · jobs run at once, no worker needed';
        } else {
            // V124: onno driver (redis/sqs) check na korei green
            // chilo — proman chara OK na.
            $queueOk = false;
            $queueNote = $queue.' · worker not checked here';
        }
        $this->checks[] = ['label' => 'Queue connection', 'ok' => $queueOk, 'note' => $queueNote];
        $cacheOk = false;
        try {
            $probe = 'dm-health-'.uniqid();
            Cache::put($probe, 'ok', 30);
            $cacheOk = Cache::get($probe) === 'ok';
            Cache::forget($probe);
        } catch (\Throwable $e) { report($e); }
        $this->checks[] = ['label' => 'Cache store', 'ok' => $cacheOk,
            'note' => (string) config('cache.default', 'file').($cacheOk ? ' · write/read ok' : ' · write/read failed')];
        // V117: production e debug ON thakleo green chilo.
        $this->checks[] = ['label' => 'App environment', 'ok' => app()->environment('production') && ! config('app.debug'),
            'note' => app()->environment().' · debug '.(config('app.debug') ? 'ON (turn off in production)' : 'off')];
        // V103: hardcoded green check bad — proman chara OK bola jabe na.
        // V146: production manei deploy ok na — failed/stale
        // deploy eo green dekhaito. Proman na thakle OK na.
        $this->checks[] = ['label' => 'Deploy workflow', 'ok' => false,
            'note' => 'Not verified here — check the latest GitHub Actions deploy run'];
    }
}
