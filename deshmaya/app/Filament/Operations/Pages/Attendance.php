<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Models\AttendanceSession;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\QueryParam;
use Carbon\Carbon;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Attendance (dashboard Step 4) under the People sidebar group.
 * Operation Manager / admin: whole team for the selected date plus
 * this-month summary per person. Other staff: own history only.
 * Shift rules are config defaults, not yet locked by Fahad.
 */
class Attendance extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['people', 'attendance'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|\UnitEnum|null $navigationGroup = 'People';

    protected static ?string $navigationLabel = 'Attendance';

    protected static ?string $title = 'Attendance';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'attendance';

    protected string $view = 'filament.operations.pages.attendance';

    public bool $isManager = false;

    public bool $available = false;

    public string $selectedDate = '';

    public string $monthLabel = '';

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    // V185: team/summary cap-200 silent chilo — 201st person
    // duita list thekei hariye jeto, correction o hoto na.
    public int $teamTotal = 0;

    /** @var array<int, array<string, mixed>> */
    public array $monthSummary = [];

    /** @var array<int, array<string, mixed>> */
    public array $ownHistory = [];

    public array $ownToday = [];

    public function mount(AttendanceService $attendance): void
    {
        $user = Auth::user();
        $this->isManager = (bool) $user && ($user->isOperationManager() || $user->is_admin);
        $this->available = $attendance->available();

        // V189: space-wala date link e filter hariye jeto.
        $requested = \App\Support\TextGuard::unicodeTrim(QueryParam::string(request()->query('date')));
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $requested, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        // V125: future date e team "not checked in" + dead
        // Correct form dekhato. Ajker date e clamp.
        $this->selectedDate = $valid
            ? min($requested, $attendance->workDate())
            : $attendance->workDate();

        $monthStart = Carbon::parse($this->selectedDate)->startOfMonth();
        $monthEnd = Carbon::parse($this->selectedDate)->endOfMonth();
        // V189: cholti month er summary/history month-end porjonto
        // jeto — future-dated session agei present/worked e
        // dhukto. Ajke cap; past month bodlay na.
        $today = Carbon::parse($attendance->workDate());
        if ($monthEnd->gt($today)) {
            $monthEnd = $today;
        }
        $this->monthLabel = $monthStart->format('F Y');

        if ($user && $this->available) {
            // Moddho-rater pore ager din er khola session thakle
            // setai dekhabe (Check-out / End break), na hole
            // session orphan hoye Check-in now dekhaito.
            $session = $attendance->openSessionFor($user);
            $openPrior = (bool) $session?->isCheckedIn()
                && $session->work_date?->toDateString() !== $attendance->workDate();
            $this->ownToday = [
                'checked_in' => (bool) ($session?->isCheckedIn()),
                'checked_out' => (bool) ($session?->check_out_at),
                // V100: stored UTC; Dhaka 9 AM showed as 03:00 AM.
                'in_at' => $session?->check_in_at?->copy()->setTimezone('Asia/Dhaka')->format('h:i A'),
                'out_at' => $session?->check_out_at?->copy()->setTimezone('Asia/Dhaka')->format('h:i A'),
                'on_break' => (bool) $session?->openBreak(),
                'open_prior' => $openPrior,
                'open_since_label' => $openPrior
                    ? $session->work_date?->format('d M Y') : null,
            ];
        }

        if (! $this->available || ! $user) {
            return;
        }

        if ($this->isManager) {
            $this->rows = $this->teamRows($attendance);
            $this->monthSummary = $this->summaryRows(
                $attendance, $monthStart->toDateString(), $monthEnd->toDateString());
        } else {
            $this->ownHistory = $this->historyRows($user, $monthStart, $monthEnd);
            $this->monthSummary = $this->summaryRows(
                $attendance, $monthStart->toDateString(), $monthEnd->toDateString(), $user);
        }
    }

    /** Team rows for the selected date (today uses live hours). */
    protected function teamRows(AttendanceService $attendance): array
    {
        $isToday = $this->selectedDate === $attendance->workDate();

        try {
            // V147: role-null admin team row teo thakbe.
            // V185: ek-i set er total — summary o ek-i cap.
            $this->teamTotal = User::query()
                ->where(fn ($q) => $q->where('is_admin', true)
                    ->orWhereNotNull('role'))->count();
            $users = User::query()->where(fn ($q) => $q->where('is_admin', true)->orWhereNotNull('role'))->orderBy('name')->limit(200) // V115: 51st staff row/correction hariye jeto
                ->get(['id', 'name', 'role', 'designation', 'is_active', 'is_admin']);
            $sessions = AttendanceSession::query()
                ->whereDate('work_date', $this->selectedDate)
                ->with(['breaks', 'intervals'])->get()->keyBy('user_id');
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        return $users->map(function (User $member) use ($attendance, $sessions, $isToday): array {
            $session = $sessions->get($member->id);
            $worked = $isToday
                ? $attendance->liveWorkedMinutes($session)
                : (int) ($session?->worked_minutes ?? 0);

            return [
                'user_id' => $member->id,
                'session_id' => $session?->id,
                // V161: stale correction form real check-out muchto.
                // V162: row na thakle 'none' sentinel — faka
                // stamp e pore check-in holeo stale absent
                // form real check-in muche dito.
                'stamp' => $session ? \App\Support\StaleStamp::make(
                    $session, \App\Support\StaleStamp::ATTENDANCE) : 'none',
                'check_in_value' => $session?->check_in_at?->copy()->setTimezone($attendance->timezone())->format('Y-m-d\TH:i'),
                'check_out_value' => $session?->check_out_at?->copy()->setTimezone($attendance->timezone())->format('Y-m-d\TH:i'),
                'name' => $member->name,
                'designation' => $member->designationLabel(),
                'status' => $session ? \App\Support\TextGuard::statusKey((string) $session->status) : 'not_checked_in',
                'check_in' => $session && $session->intervals->count() > 1
                    ? $this->timeLabel($session->check_in_at, $attendance).' · '.$session->intervals->count().' sessions ('.$session->intervals->map(fn ($i) => $this->timeLabel($i->check_in_at, $attendance).'–'.$this->timeLabel($i->check_out_at, $attendance))->implode(', ').')'
                    : $this->timeLabel($session?->check_in_at, $attendance),
                'check_out' => $this->timeLabel($session?->check_out_at, $attendance),
                'late_minutes' => (int) ($session?->late_minutes ?? 0),
                'worked' => AttendanceSession::hoursLabel($worked),
                'break' => AttendanceSession::hoursLabel((int) ($session?->break_minutes ?? 0)),
                'overtime' => AttendanceSession::hoursLabel((int) ($session?->overtime_minutes ?? 0)),
                'note' => $session?->note,
            ];
        })->all();
    }

    protected function summaryRows(AttendanceService $attendance, string $from, string $to, ?User $only = null): array
    {
        try {
            $users = $only ? collect([$only]) : User::query()
                ->where(fn ($q) => $q->where('is_admin', true)->orWhereNotNull('role'))->orderBy('name')->limit(200) // V115: 51st staff row/correction hariye jeto
                ->get(['id', 'name', 'role', 'designation', 'is_admin']);
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        return $users->map(function (User $member) use ($attendance, $from, $to): array {
            $totals = $attendance->hoursFor($member, $from, $to);

            return [
                'name' => $member->name,
                'present_days' => $totals['present_days'],
                'late_days' => $totals['late_days'],
                'leave_days' => $totals['leave_days'],
                'worked' => AttendanceSession::hoursLabel($totals['worked_minutes']),
                'overtime' => AttendanceSession::hoursLabel($totals['overtime_minutes']),
            ];
        })->all();
    }

    protected function historyRows(User $user, Carbon $from, Carbon $to): array
    {
        try {
            return AttendanceSession::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString())
                ->orderByDesc('work_date')
                ->get()
                ->map(fn (AttendanceSession $session): array => [
                    'date' => $session->work_date?->format('d M Y'),
                    'status' => \App\Support\TextGuard::statusKey((string) $session->status),
                    'check_in' => $this->timeLabel($session->check_in_at, app(AttendanceService::class)),
                    'check_out' => $this->timeLabel($session->check_out_at, app(AttendanceService::class)),
                    'late_minutes' => (int) $session->late_minutes,
                    'worked' => AttendanceSession::hoursLabel((int) $session->worked_minutes),
                    'overtime' => AttendanceSession::hoursLabel((int) $session->overtime_minutes),
                ])->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    protected function timeLabel(?Carbon $at, AttendanceService $attendance): string
    {
        return $at
            ? $at->copy()->setTimezone($attendance->timezone())->format('g:i A')
            : '—';
    }
}
