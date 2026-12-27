<?php

namespace App\Http\Controllers;

use App\Models\AttendanceSession;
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
