<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\LikeSearch;
use App\Support\QueryParam;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Audit Log (Step 9, OM): append-only history, filterable. */
class AuditLogs extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['system', 'audit_log'];
    }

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
    /** V184: actor picker cap-100 er asol total. */
    public int $actorsTotal = 0;
    public string $actionFilter = '';
    public string $actorFilter = '';
    public string $dateFilter = '';
    public int $page = 1;
    public int $total = 0;
    public int $lastPage = 1;

    public function mount(): void
    {
        // Cap matches the filter input maxlength; a crafted long URL
        // must not reach the LIKE query or bounce back into the page.
        $this->actionFilter = mb_substr(\App\Support\TextGuard::unicodeTrim(QueryParam::string(request()->query('action'))), 0, 80);
        $this->actorFilter = \App\Support\TextGuard::unicodeTrim(QueryParam::string(request()->query('actor')));
        // V189: space-wala date link e filter hariye jeto.
        $requested = \App\Support\TextGuard::unicodeTrim(QueryParam::string(request()->query('date')));
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $requested, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        $this->dateFilter = $valid ? $requested : '';
        $this->page = max(1, QueryParam::int(request()->query('page'), 1));
        try {
            // V146: actor list audit_logs theke — role-null
            // admin filter hoto na, deleted actor o bad porto.
            $actorIds = AuditLog::query()->whereNotNull('actor_id')
                ->distinct()->pluck('actor_id');
            // V184: cap-100 chupchap chilo — 101st actor
            // picker e nai, keu janto na. Total blade e bolo.
            $this->actorsTotal = User::withTrashed()
                ->whereIn('id', $actorIds)->count();
            $this->actors = User::withTrashed()->whereIn('id', $actorIds)
                ->orderBy('name')->limit(100)->get(['id', 'name', 'deleted_at'])
                ->map(fn ($u) => ['id' => $u->id,
                    'name' => $u->name.($u->deleted_at ? ' (deleted)' : '')])->all();
            // V115: cap er baire actor filter hole select "All"
            // dekhato kintu query filter korto — actor ta list e dao.
            // V124: non-numeric/nai emon actor holeo eki obostha
            // (select All, list faka) — filter tai bad dao.
            if ($this->actorFilter !== '' && ! ctype_digit($this->actorFilter)) {
                $this->actorFilter = '';
            }
            if ($this->actorFilter !== ''
                && ! collect($this->actors)->contains('id', (int) $this->actorFilter)) {
                $actor = User::withTrashed()->find((int) $this->actorFilter,
                    ['id', 'name', 'deleted_at']);
                if ($actor) {
                    $this->actors[] = ['id' => $actor->id,
                        'name' => $actor->name.($actor->deleted_at ? ' (deleted)' : '')];
                } else {
                    $this->actorFilter = '';
                }
            }
            $q = AuditLog::query()->with('actor:id,name')->orderByDesc('id');
            if ($this->actionFilter !== '') LikeSearch::apply($q, 'action', $this->actionFilter);
            if ($this->actorFilter !== '') $q->where('actor_id', (int) $this->actorFilter);
            // V103: filter Dhaka din, display o Dhaka — UTC range e convert.
            if ($this->dateFilter !== '') {
                $day = \Illuminate\Support\Carbon::parse($this->dateFilter, 'Asia/Dhaka');
                $q->whereBetween('created_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()]);
            }
            $tz = config('dashboard.attendance.timezone', 'Asia/Dhaka');
            $this->total = (clone $q)->count();
            $this->lastPage = max(1, (int) ceil($this->total / 50));
            $this->page = min($this->page, $this->lastPage);
            $this->rows = $q->offset(($this->page - 1) * 50)->limit(50)->get()->map(fn (AuditLog $a) => [
                'id' => $a->id,
                'at' => $a->created_at?->setTimezone($tz)->format('d M Y, g:i A'),
                'actor' => $a->actor?->name ?? 'System', 'action' => $a->action,
                'subject' => $a->subject_type ? class_basename($a->subject_type).' #'.$a->subject_id : '—',
                'reason' => $a->reason, 'ip' => $a->ip,
            ])->all();
        } catch (\Throwable $e) { report($e); $this->rows = []; }
    }
}
