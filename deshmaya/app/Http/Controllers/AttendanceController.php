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
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->respond($request, $attendance,
            $attendance->checkIn($request->user(), $validated['note'] ?? null),
            'Checked in');
    }

    public function checkOut(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $attendance,
            $attendance->checkOut($request->user()),
            'Checked out');
    }

    public function startBreak(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $attendance,
            $attendance->startBreak($request->user()),
            'Break started');
    }

    public function endBreak(Request $request, AttendanceService $attendance): JsonResponse|RedirectResponse
    {
        return $this->respond($request, $attendance,
            $attendance->endBreak($request->user()),
            'Break ended');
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
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'check_in_at' => ['nullable', DateInput::moment()],
            'check_out_at' => ['nullable', DateInput::moment()],
            'status' => ['nullable', 'in:present,late,absent,leave,half_day'],
            'reason' => ['required', 'string', 'max:500'],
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
        $mergedIn = $changes['check_in_at'] ?? $session?->check_in_at;
        $mergedOut = $changes['check_out_at'] ?? $session?->check_out_at;
        if ($mergedIn && $mergedOut && $mergedOut->lte($mergedIn)) {
            return back()->withInput()->with('attendance_error', 'Check-out must be after check-in.');
        }
        $session ??= AttendanceSession::query()->create([
            'user_id' => $v['user_id'], 'work_date' => $v['work_date'],
            'status' => 'absent']);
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
