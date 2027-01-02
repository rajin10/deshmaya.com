<?php

namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\ApprovalRequest;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Services\ApprovalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Approval endpoints (Step 7): generic OM queue + leave/overtime.
 * Decision rules and domain sync live in ApprovalService.
 */
class ApprovalController extends Controller
{
    public function store(Request $request, ApprovalService $approvals): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:price,publish,payment,salary,leave,overtime,delete,role,other'],
            'title' => ['required', 'string', 'max:255', \App\Support\TextGuard::visible()],
            // V88: payload cap — nested/huge array DB bloat + slow page
            // korto. Normal payload choto scalar note ei hoy.
            'payload' => ['nullable', 'array', 'max:50'],
            'payload.*' => ['nullable', function ($attribute, $value, $fail) {
                if (! is_scalar($value) || (is_string($value) && mb_strlen($value) > 2000)) {
                    $fail('Payload values must be short plain values.');
                }
            }],
            // V139: ZWSP-only details/reason/note blank record hoto.
            'details' => ['nullable', 'string', 'max:5000', \App\Support\TextGuard::visible()],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
        ]);

        // V94: generic form diye leave/overtime banale payload e
        // onno karo leave_request_id bosiye tar record hijack hoto.
        // Leave/overtime er nijer form ache, ekhane badha.
        if (in_array($validated['type'], ['leave', 'overtime'], true)) {
            return $this->fail($request,
                'Leave and overtime have their own form.', 422);
        }

        // V129: payload[amount]/[details] diye validated cap
        // bypass kore OM queue te vul figure dekha jeto.
        $payload = array_diff_key($validated['payload'] ?? [],
            array_flip(['amount', 'details', 'reason',
                'leave_request_id', 'overtime_request_id']));
        if (filled($validated['details'] ?? null)) {
            $payload['details'] = $validated['details'];
        }
        if (isset($validated['amount'])) {
            $payload['amount'] = $validated['amount'];
        }

        try {
            $approval = $approvals->request($request->user(),
                $validated['type'], $validated['title'], $payload);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Approval request sent to the Operation Manager.',
            ['approval_id' => $approval->id, 'status' => $approval->status]);
    }

    public function decide(Request $request, ApprovalRequest $approval, ApprovalService $approvals): JsonResponse|RedirectResponse
    {
        if (! $approvals->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can decide approvals.', 403);
        }

        $validated = $this->decisionData($request);

        try {
            $approval = $approvals->decide($request->user(), $approval,
                $validated['decision'], $validated['decision_note'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Approval '.ucfirst($approval->status).'.',
            ['approval_id' => $approval->id, 'status' => $approval->status]);
    }

    public function storeLeave(Request $request, ApprovalService $approvals): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', 'string', 'in:casual,sick,earned,unpaid,other'],
            'from_date' => ['required', DateInput::day()],
            'to_date' => ['nullable', DateInput::day(), 'after_or_equal:from_date'],
            'reason' => ['nullable', 'string', 'max:2000', \App\Support\TextGuard::visible()],
        ]);

        try {
            $leave = $approvals->requestLeave($request->user(), $validated);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Leave request sent for approval.',
            ['leave_request_id' => $leave->id, 'status' => $leave->status]);
    }

    public function decideLeave(Request $request, LeaveRequest $leaveRequest, ApprovalService $approvals): JsonResponse|RedirectResponse
    {
        if (! $approvals->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can decide leave.', 403);
        }

        $validated = $this->decisionData($request);

        try {
            $leave = $approvals->decideLeave($request->user(), $leaveRequest,
                $validated['decision'], $validated['decision_note'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Leave '.ucfirst($leave->status).'.',
            ['leave_request_id' => $leave->id, 'status' => $leave->status]);
    }

    public function storeOvertime(Request $request, ApprovalService $approvals): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'work_date' => ['required', DateInput::day()],
            // V154: JSON true/1.0 integer rule e 1 hoye jeto.
            'minutes' => ['required', 'integer', \App\Support\TextGuard::integerValue(), 'min:1', 'max:1440'],
            'reason' => ['nullable', 'string', 'max:2000', \App\Support\TextGuard::visible()],
        ]);

        try {
            $overtime = $approvals->requestOvertime($request->user(), $validated);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Overtime request sent for approval.',
            ['overtime_request_id' => $overtime->id, 'status' => $overtime->status]);
    }

    public function decideOvertime(Request $request, OvertimeRequest $overtimeRequest, ApprovalService $approvals): JsonResponse|RedirectResponse
    {
        if (! $approvals->isManager($request->user())) {
            return $this->fail($request, 'Only the Operation Manager can decide overtime.', 403);
        }

        $validated = $this->decisionData($request);

        try {
            $overtime = $approvals->decideOvertime($request->user(), $overtimeRequest,
                $validated['decision'], $validated['decision_note'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 422);
        }

        return $this->ok($request, 'Overtime '.ucfirst($overtime->status).'.',
            ['overtime_request_id' => $overtime->id, 'status' => $overtime->status]);
    }

    protected function decisionData(Request $request): array
    {
        return $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'decision_note' => ['nullable', 'string', 'max:2000', \App\Support\TextGuard::visible()],
        ]);
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        }

        return back()->with('approval_status', $message);
    }

    protected function fail(Request $request, string $message, int $code): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->isMethod('GET')) {
            return response()->json(['ok' => false, 'message' => $message], $code);
        }

        return back()->withInput()->with('approval_error', $message);
    }
}
