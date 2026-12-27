<?php

namespace App\Filament\Operations\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Models\AuditLog;
use App\Models\User;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Audit Log (Step 9, OM): append-only history, filterable. */
class AuditLogs extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static string|\UnitEnum|null $navigationGroup = 'System';
    protected static ?string $navigationLabel = 'Audit Log';
    protected static ?string $title = 'Audit Log';
    protected static ?int $navigationSort = 3;
    protected static ?string $slug = 'audit-log';
    protected string $view = 'filament.operations.pages.audit-log';

    public static function canAccess(): bool
    {
        $user = Auth::user();
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public array $rows = [];
    public array $actors = [];
    public string $actionFilter = '';
    public string $actorFilter = '';
    public string $dateFilter = '';

    public function mount(): void
    {
        $this->actionFilter = trim((string) request()->query('action', ''));
        $this->actorFilter = trim((string) request()->query('actor', ''));
        $this->dateFilter = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) request()->query('date', ''))
            ? (string) request()->query('date') : '';
        try {
            $this->actors = User::query()->whereNotNull('role')->orderBy('name')->limit(100)
                ->get(['id', 'name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all();
            $q = AuditLog::query()->with('actor:id,name')->orderByDesc('id');
            if ($this->actionFilter !== '') $q->where('action', 'like', '%'.$this->actionFilter.'%');
            if ($this->actorFilter !== '') $q->where('actor_id', (int) $this->actorFilter);
            if ($this->dateFilter !== '') $q->whereDate('created_at', $this->dateFilter);
            $tz = config('dashboard.attendance.timezone', 'Asia/Dhaka');
            $this->rows = $q->limit(200)->get()->map(fn (AuditLog $a) => [
                'id' => $a->id,
                'at' => $a->created_at?->setTimezone($tz)->format('d M Y, g:i A'),
                'actor' => $a->actor?->name ?? 'System', 'action' => $a->action,
                'subject' => $a->subject_type ? class_basename($a->subject_type).' #'.$a->subject_id : '—',
                'reason' => $a->reason, 'ip' => $a->ip,
            ])->all();
        } catch (\Throwable $e) { report($e); $this->rows = []; }
    }
}
