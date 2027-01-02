<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\AttendanceSession;
use App\Models\User;
use Carbon\Carbon;
use App\Services\AttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Authenticated attendance endpoints (dashboard Step 4).
 * JSON for fetch callers, redirect-back for Blade forms.
 * Check-in/out/break also touch presence instantly (service layer).
 */
class AttendanceController extends Controller
{
    public function checkIn(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            // V139: ZWSP-only note blank record hoto.
            'note' => ['nullable', 'string', 'max:255', \App\Support\TextGuard::visible()],
        ]);
        // V139: role sorano user check-in korte parbe na
        // (daily/task V137/V138 guard er motoi). Check-out /
        // end-break khola session bondho korte cholbe.
        if ($request->user()->staffRole() === null && ! $request->user()->is_admin) {
            return $this->fail($request,
                'Your role was removed. Ask Operation Manager.');
        }
        // V155: Viewer read-only — middleware chara poth eo
        // check-in hobe na (admin exempt, V144 pattern).
        if ($request->user()->isReadOnlyViewer()) {
            return $this->fail($request, 'Viewer account is read-only.');
        }

        // V123: check-out er pore abar check-in dile service
        // purono session-i ferot dito, tobuo "Checked in"
        // success asto. Ager din er khola session eo ek-i
        // mithya success. Dui khetrei honest fail; ekhon
        // checked-in thakle idempotent success thakbe.
        $open = $attendance->openSessionFor($request->user());
        if ($open?->isCheckedIn()
            && $open->work_date?->toDateString() !== $attendance->workDate()) {
            return $this->fail($request,
                'Check out the open session from '
                .$open->work_date->format('d M Y').' first.');
        }
        // V125: 7 diner beshi purono khola session openSessionFor
        // dekhe na — notun check-in hole purono ta orphan hoto.
        $staleOpen = AttendanceSession::query()
            ->where('user_id', $request->user()->id)
            ->whereNotNull('check_in_at')->whereNull('check_out_at')
            ->whereDate('work_date', '<', $attendance->workDate())
            ->orderBy('work_date')->first();
        if ($staleOpen) {
            return $this->fail($request,
                'An old session from '.$staleOpen->work_date->format('d M Y')
                .' is still open. Ask Operation Manager to correct it first.');
        }
        $today = $attendance->todayFor($request->user());
        // V129: approved leave din e check-in dile leave row
        // present/late hoye leave report theke hariye jeto.
        if ($today && \App\Support\TextGuard::statusKey((string) $today->status) === 'leave'
            && ! $today->check_in_at) {
            return $this->fail($request,
                'Approved leave today. Ask Operation Manager if you need to work.');
        }
        // V158: check-in chara stale check_out_at (legacy/
        // correction row) thakle sara din check-in atke jeto.
        // Block sudhu asol check-in+check-out duitai thakle.
        // Repeat check-in same day allowed (attendance intervals).

        try {
            return $this->respond($request, $attendance,
                $attendance->checkIn($request->user(), $validated['note'] ?? null),
                'Checked in');
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage()); // V160
        }
    }

    public function checkOut(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        // V115: stale tab e check-out er poreo "Checked out"
        // success asto; age thekei out hole setai bolo.
        $open = $attendance->openSessionFor($request->user());
        // V125: 24 ghontar beshi purono check-in ekhon check-out
        // korle diner por din worked/overtime boshto.
        if ($open?->isCheckedIn() && $open->check_in_at
            && $open->check_in_at->lt(now()->subHours(24))) {
            return $this->fail($request,
                'This session started over 24 hours ago. Ask Operation Manager to correct attendance.');
        }
        $message = $open?->check_out_at ? 'Already checked out' : 'Checked out';

        return $this->respond($request, $attendance,
            $attendance->checkOut($request->user()),
            $message);
    }

    public function startBreak(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        // V139: role sorano user notun break o start na.
        if ($request->user()->staffRole() === null && ! $request->user()->is_admin) {
            return $this->fail($request,
                'Your role was removed. Ask Operation Manager.');
        }
        // V155: Viewer notun break o start na (end-break khola,
        // nijer session bondho korte parbe — V152).
        if ($request->user()->isReadOnlyViewer()) {
            return $this->fail($request, 'Viewer account is read-only.');
        }
        // V115: check-out er pore break start e false
        // "Break started" asto, kichui hoto na.
        $open = $attendance->openSessionFor($request->user());
        if (! $open?->isCheckedIn()) {
            return $this->fail($request, 'Check in first, then start break.');
        }
        // V131: check-out e 24h stale guard chilo, break start e
        // chilo na — Friday session e Monday break boshto.
        if ($open->check_in_at && $open->check_in_at->lt(now()->subHours(24))) {
            return $this->fail($request,
                'This session started over 24 hours ago. Ask Operation Manager to correct attendance.');
        }
        if ($open->openBreak()) {
            return $this->fail($request, 'Break already running.');
        }

        try {
            return $this->respond($request, $attendance,
                $attendance->startBreak($request->user()),
                'Break started');
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage()); // V160
        }
    }

    public function endBreak(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        $open = $attendance->openSessionFor($request->user());
        if (! $open?->openBreak()) {
            return $this->fail($request, 'No break running.');
        }
        // V131: checked-out session e open break thakle service
        // end korto na, kintu "Break ended" success asto.
        if (! $open->isCheckedIn()) {
            return $this->fail($request,
                'This break is on a checked-out session. Ask Operation Manager to correct attendance.');
        }
        // V137: check-out/start-break e 24h stale guard chilo,
        // end-break e chilo na — purono session e break end
        // kore bishal break minute boshto.
        if ($open->check_in_at && $open->check_in_at->lt(now()->subHours(24))) {
            return $this->fail($request,
                'This session started over 24 hours ago. Ask Operation Manager to correct attendance.');
        }

        return $this->respond($request, $attendance,
            $attendance->endBreak($request->user()),
            'Break ended');
    }

    protected function fail(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => false, 'message' => $message], 422);
        }

        return back()->with('attendance_error', $message);
    }

    /** OM86: manager correction with reason (audit in service). */
    public function correct(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        $actor = $request->user();
        if (! $actor || ! ($actor->isOperationManager() || $actor->is_admin)) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => 'Correction is Operation Manager only.'], 403);
            }

            return back()->with('attendance_error', 'Correction is Operation Manager only.');
        }
        // V176: JSON caller domain reject e 302 HTML peto —
        // fetch setake success mone korto. Blade form e
        // withInput shoho ager motoi fire jabe.
        $reject = fn (string $message) => $request->expectsJson()
            ? response()->json(['ok' => false, 'message' => $message], 422)
            : back()->withInput()->with('attendance_error', $message);
        $v = $request->validate([
            // V139: soft-deleted id te correction row banto,
            // success message e naam faka thakto.
            // V154: JSON true/1.0 integer rule e 1 hoye jeto.
            'user_id' => ['required', 'integer', \App\Support\TextGuard::integerValue(), \Illuminate\Validation\Rule::exists('users', 'id')->whereNull('deleted_at')],
            // V121: date_format e year bound chilo na — 0999
            // work_date eo correction row banto. DateInput
            // day() real date + 2000-2037 duitai check kore.
            'work_date' => ['required', DateInput::day()],
            'check_in_at' => ['nullable', DateInput::moment()],
            'check_out_at' => ['nullable', DateInput::moment()],
            'status' => ['nullable', 'in:present,late,absent,leave,half_day'],
            'reason' => ['required', 'string', 'max:500', \App\Support\TextGuard::visible()],
            'expected_updated_at' => ['nullable', 'string', 'max:60'],
        ]);
        // V93: future date e correction dile future present row
        // banto, payroll month e dhukte parto.
        if ($v['work_date'] > now($attendance->timezone())->toDateString()) {
            return $reject('Work date cannot be in the future.');
        }
        // V162: non-admin OM nijer attendance nije correct
        // na (service eo guard ache) — row bananor agei
        // atkai, khali absent row jeno na thake. Onno
        // active admin/OM na thakle allow (deadlock na).
        if ((int) $v['user_id'] === (int) $actor->id
            && ! $actor->is_admin
            && User::query()->where('id', '!=', $actor->id)
                ->where(fn ($q) => $q->where('is_active', true)
                    ->orWhereNull('is_active'))
                ->where(fn ($q) => $q->where('is_admin', true)
                    // V190: legacy-role OM o approver.
                    ->orWhere(fn ($om) => $om->withNormalizedRoles(
                        [\App\Enums\StaffRole::OperationManager])))
                ->exists()) {
            return $reject('You cannot correct your own attendance. Another Operation Manager or admin must correct it.');
        }
        $tz = $attendance->timezone();
        $changes = [];
        foreach (['check_in_at', 'check_out_at'] as $field) {
            if (! empty($v[$field])) {
                $changes[$field] = Carbon::parse($v[$field], $tz);
            } elseif (array_key_exists($field, $v)) {
                // V126: form e existing time prefill thake, tai
                // faka mane bhul time muche fela (clear).
                $changes[$field] = null;
            }
        }
        if (! empty($v['status'])) {
            $changes['status'] = $v['status'];
        }
        // V102: kono change field chara correction dile khali
        // absent row banto. Age change lagbe, row pore.
        if ($changes === []) {
            return $reject('Give at least one change: check-in, check-out or status.');
        }
        // V102: time er date work_date er sathe milte hobe
        // (check-out porer din hote pare), future time na.
        $nextDay = Carbon::parse($v['work_date'], $tz)->addDay()->toDateString();
        foreach ($changes as $field => $moment) {
            if (! $moment instanceof Carbon) {
                continue;
            }
            $allowed = $field === 'check_out_at'
                ? [$v['work_date'], $nextDay] : [$v['work_date']];
            if (! in_array($moment->toDateString(), $allowed, true)) {
                return $reject('Check-in/out date must match the work date.');
            }
            if ($moment->gt(now($tz))) {
                return $reject('Check-in/out cannot be in the future.');
            }
        }
        // Reject hobe emon correction e notun row banano jabe na:
        // existing time er sathe merged check agei kore nao.
        $session = AttendanceSession::query()
            ->where('user_id', $v['user_id'])
            ->whereDate('work_date', $v['work_date'])->first();
        // V162: form kholar somoy row chilo na ('none'
        // stamp), ekhon row ache mane majhe check-in
        // hoyeche — stale absent form diye seta muchbe na.
        if (($v['expected_updated_at'] ?? null) === 'none' && $session) {
            return $reject('Attendance just changed. Refresh the page, then correct again.');
        }
        // V128: explicit clear (null) ?? diye purono time e
        // fire jeto — clear+move valid edit reject hoto.
        // V153: blade faka check-in/out pathay; row na thakle
        // null clear mane change na — khali absent row banto.
        // Existing time na thakle clear bad, kichu na thakle error.
        foreach (['check_in_at', 'check_out_at'] as $field) {
            if (array_key_exists($field, $changes)
                && $changes[$field] === null
                && ! $session?->{$field}) {
                unset($changes[$field]);
            }
        }
        if ($changes === []) {
            return $reject('Give at least one change: check-in, check-out or status.');
        }
        // V193: form minute precision pathay — existing
        // time er second muche late present hoye jeto.
        // Hubhu oi minute ele exact existing time-i thakbe.
        foreach (['check_in_at', 'check_out_at'] as $field) {
            $existing = $session?->{$field};
            if ($existing && ($changes[$field] ?? null) instanceof Carbon
                && $changes[$field]->second === 0) {
                $existingLocal = $existing->copy()->setTimezone($tz);
                if ($existingLocal->second !== 0
                    && $changes[$field]->format('Y-m-d H:i')
                        === $existingLocal->format('Y-m-d H:i')) {
                    $changes[$field] = $existingLocal;
                }
            }
        }
        $mergedIn = array_key_exists('check_in_at', $changes)
            ? $changes['check_in_at'] : $session?->check_in_at;
        $mergedOut = array_key_exists('check_out_at', $changes)
            ? $changes['check_out_at'] : $session?->check_out_at;
        if ($mergedIn && $mergedOut && $mergedOut->lte($mergedIn)) {
            return $reject('Check-out must be after check-in.');
        }
        // V144: row na thakle firstOrCreate absent row baniye
        // service reject korto — khali absent row theke jeto.
        // Merged status/time diye agei atkai, row pore.
        $mergedStatus = \App\Support\TextGuard::statusKey((string) (
            $changes['status'] ?? $session?->status ?? 'absent'));
        if (in_array($mergedStatus, ['absent', 'leave'], true)
            && ($mergedIn || $mergedOut)) {
            return $reject('Absent/leave cannot have check-in/out time. Clear the time or fix the status.');
        }
        // V131: duita tab ekshathe correction dile unique hit
        // kore 500 hoto — firstOrCreate + refetch.
        $createdSession = false;
        if (! $session) {
            try {
                $session = AttendanceSession::query()->firstOrCreate(
                    ['user_id' => $v['user_id'], 'work_date' => $v['work_date']],
                    ['status' => 'absent']);
                $createdSession = $session->wasRecentlyCreated;
            } catch (\Illuminate\Database\QueryException $e) {
                $session = AttendanceSession::query()
                    ->where('user_id', $v['user_id'])
                    ->whereDate('work_date', $v['work_date'])->first();
                if (! $session) {
                    throw $e;
                }
            }
        }
        // V162: 'none' + ekhono row nai = normal create,
        // stamp service e pathano jabe na (stale bolto).
        $corrected = $attendance->correct($session, $actor, $changes, $v['reason'],
            ($v['expected_updated_at'] ?? null) === 'none'
                ? null : ($v['expected_updated_at'] ?? null));
        if (! $corrected) {
            // V168: reject howa correction er jonno banano
            // khali absent row theke jeto — report/count
            // noshto. Nijer banano faka row-i muchbo.
            // V177: service in-memory model bodle throw kore
            // (released payroll/span cap) — mutated model
            // dekhle cleanup miss, phantom absent theke jeto.
            // DB row fresh korei check.
            $freshSession = $createdSession && $session
                ? $session->fresh() : null;
            if ($freshSession
                && \App\Support\TextGuard::statusKey((string) $freshSession->status) === 'absent'
                && ! $freshSession->check_in_at
                && ! $freshSession->check_out_at) {
                $freshSession->delete();
            }

            return $reject($attendance->lastCorrectionError
                    ?: 'Correction failed. Check times and reason.');
        }
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Attendance corrected.', 'session_id' => $corrected->id]);
        }

        return back()->with('attendance_status', 'Attendance corrected for '.User::find($v['user_id'])?->name.'.');
    }

    protected function respond(
        Request $request,
        AttendanceService $attendance,
        ?AttendanceSession $session,
        string $message,
    ): JsonResponse|RedirectResponse {
        if (! $attendance->available()) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => 'Attendance is starting'], 503);
            }

            return back()->with('attendance_error', 'Attendance is starting');
        }

        if (! $session?->check_in_at) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => 'Check in first'], 422);
            }

            return back()->with('attendance_error', 'Check in first');
        }

        $payload = [
            'ok' => true,
            'message' => $message,
            'work_date' => $session->work_date?->toDateString(),
            'status' => $session->status,
            'check_in_at' => $session->check_in_at?->toIso8601String(),
            'check_out_at' => $session->check_out_at?->toIso8601String(),
            'checked_in' => $session->isCheckedIn(),
            'on_break' => (bool) $session->openBreak(),
            'late_minutes' => (int) $session->late_minutes,
            'worked_minutes' => $attendance->liveWorkedMinutes($session),
            'break_minutes' => (int) $session->break_minutes,
            'overtime_minutes' => (int) $session->overtime_minutes,
            'hours_today' => AttendanceSession::hoursLabel($attendance->liveWorkedMinutes($session)),
        ];

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return back()->with('attendance_status', $message.' · '.$payload['hours_today'].' today');
    }
}
