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
        if ($request->user()->role === null && ! $request->user()->is_admin) {
            return $this->fail($request,
                'Your role was removed. Ask Operation Manager.');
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
        if ($today && strtolower(trim((string) $today->status)) === 'leave'
            && ! $today->check_in_at) {
            return $this->fail($request,
                'Approved leave today. Ask Operation Manager if you need to work.');
        }
        if ($today?->check_out_at) {
            return $this->fail($request,
                'Already checked out today. Ask Operation Manager to correct attendance if needed.');
        }

        return $this->respond($request, $attendance,
            $attendance->checkIn($request->user(), $validated['note'] ?? null),
            'Checked in');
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
        if ($request->user()->role === null && ! $request->user()->is_admin) {
            return $this->fail($request,
                'Your role was removed. Ask Operation Manager.');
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

        return $this->respond($request, $attendance,
            $attendance->startBreak($request->user()),
            'Break started');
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
        $v = $request->validate([
            // V139: soft-deleted id te correction row banto,
            // success message e naam faka thakto.
            'user_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->whereNull('deleted_at')],
            // V121: date_format e year bound chilo na — 0999
            // work_date eo correction row banto. DateInput
            // day() real date + 2000-2037 duitai check kore.
            'work_date' => ['required', DateInput::day()],
            'check_in_at' => ['nullable', DateInput::moment()],
            'check_out_at' => ['nullable', DateInput::moment()],
            'status' => ['nullable', 'in:present,late,absent,leave,half_day'],
            'reason' => ['required', 'string', 'max:500', \App\Support\TextGuard::visible()],
        ]);
        // V93: future date e correction dile future present row
        // banto, payroll month e dhukte parto.
        if ($v['work_date'] > now($attendance->timezone())->toDateString()) {
            return back()->withInput()->with('attendance_error',
                'Work date cannot be in the future.');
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
            return back()->withInput()->with('attendance_error',
                'Give at least one change: check-in, check-out or status.');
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
                return back()->withInput()->with('attendance_error',
                    'Check-in/out date must match the work date.');
            }
            if ($moment->gt(now($tz))) {
                return back()->withInput()->with('attendance_error',
                    'Check-in/out cannot be in the future.');
            }
        }
        // Reject hobe emon correction e notun row banano jabe na:
        // existing time er sathe merged check agei kore nao.
        $session = AttendanceSession::query()
            ->where('user_id', $v['user_id'])
            ->whereDate('work_date', $v['work_date'])->first();
        // V128: explicit clear (null) ?? diye purono time e
        // fire jeto — clear+move valid edit reject hoto.
        $mergedIn = array_key_exists('check_in_at', $changes)
            ? $changes['check_in_at'] : $session?->check_in_at;
        $mergedOut = array_key_exists('check_out_at', $changes)
            ? $changes['check_out_at'] : $session?->check_out_at;
        if ($mergedIn && $mergedOut && $mergedOut->lte($mergedIn)) {
            return back()->withInput()->with('attendance_error', 'Check-out must be after check-in.');
        }
        // V131: duita tab ekshathe correction dile unique hit
        // kore 500 hoto — firstOrCreate + refetch.
        if (! $session) {
            try {
                $session = AttendanceSession::query()->firstOrCreate(
                    ['user_id' => $v['user_id'], 'work_date' => $v['work_date']],
                    ['status' => 'absent']);
            } catch (\Illuminate\Database\QueryException $e) {
                $session = AttendanceSession::query()
                    ->where('user_id', $v['user_id'])
                    ->whereDate('work_date', $v['work_date'])->first();
                if (! $session) {
                    throw $e;
                }
            }
        }
        $corrected = $attendance->correct($session, $actor, $changes, $v['reason']);
        if (! $corrected) {
            return back()->withInput()->with('attendance_error', 'Correction failed. Check times and reason.');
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
