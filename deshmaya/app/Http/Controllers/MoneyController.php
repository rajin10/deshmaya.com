<?php
namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\Payment;
use App\Models\SalaryAdvance;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\PayrollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Money endpoints (Step 8): salary/payroll + payments, OM 100% control. */
class MoneyController extends Controller
{
    public function saveStructure(Request $request, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'basic' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'allowances_total' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'overtime_rate_per_hour' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'deductions_total' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'mode' => ['nullable', 'in:fixed,attendance'],
            'effective_from' => ['nullable', DateInput::day()],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        try {
            $s = $payroll->saveStructure($request->user(), User::findOrFail($v['user_id']), $v);
        } catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Salary structure saved.', ['structure_id' => $s->id]);
    }

    public function generatePayroll(Request $request, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate(['month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        try { $run = $payroll->generateRun($request->user(), $v['month']); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Payroll generated for '.$v['month'].'.',
            ['run_id' => $run->id, 'total_net' => $run->total_net, 'status' => $run->status]);
    }

    public function approvePayroll(Request $request, PayrollRun $run, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        try { $payroll->approveRun($request->user(), $run); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Payroll approved.', ['run_id' => $run->id, 'status' => 'approved']);
    }

    public function releasePayroll(Request $request, PayrollRun $run, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate(['password' => ['required', 'string', 'max:1024']]);
        try { $payroll->releaseRun($request->user(), $run, $v['password']); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Salary released.', ['run_id' => $run->id, 'status' => 'released']);
    }

    public function adjustPayslip(Request $request, Payslip $payslip, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'type' => ['required', 'in:bonus,deduction,commission'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        try { $payroll->adjustPayslip($request->user(), $payslip, $v['type'], $v['amount'], $v['reason']); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Payslip adjusted.', ['payslip_id' => $payslip->id, 'net' => $payslip->fresh()->net]);
    }

    public function holdPayslip(Request $request, Payslip $payslip, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate(['hold' => ['nullable', 'boolean']]);
        try { $payroll->holdPayslip($request->user(), $payslip, (bool) ($v['hold'] ?? true)); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Payslip updated.', ['payslip_id' => $payslip->id, 'status' => $payslip->fresh()->status]);
    }

    public function storeAdvance(Request $request, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        try { $a = $payroll->createAdvance($request->user(), User::findOrFail($v['user_id']), $v['amount'], $v['reason']); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Advance recorded.', ['advance_id' => $a->id]);
    }

    /** OM79: advance cancel / manual adjust, reason required. */
    public function transitionAdvance(Request $request, SalaryAdvance $advance, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:cancel,adjust'],
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        try {
            if ($v['action'] === 'cancel') {
                $payroll->cancelAdvance($request->user(), $advance, $v['reason']);
            } else {
                if (empty($v['amount'])) {
                    return $this->fail($request, 'Adjust needs an amount.');
                }
                $payroll->adjustAdvance($request->user(), $advance, $v['amount'], $v['reason']);
            }
        } catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Advance '.$v['action'].' done.', ['advance_id' => $advance->id, 'status' => $advance->fresh()->status]);
    }

    public function storePayment(Request $request, PaymentService $payments): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'type' => ['required', 'in:buyer,supplier,expense,salary,other'],
            'direction' => ['required', 'in:in,out'],
            'party_name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            // V102: sudhu config currency (BDT) — onno currency
            // hole total e BDT hishebe jog hoye jeto.
            'currency' => ['nullable', 'string', 'size:3',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $allowed = strtoupper((string) config('dashboard.payment.currency', 'BDT'));
                    if (strtoupper(trim((string) $value)) !== $allowed) {
                        $fail('Currency must be '.$allowed.'.');
                    }
                }],
            'method' => ['nullable', 'in:cash,bank,bkash,nagad,other'],
            'reference' => ['nullable', 'string', 'max:255'],
            'due_at' => ['nullable', DateInput::day()],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        try { $p = $payments->create($request->user(), $v); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Payment prepared for Operation Manager.', ['payment_id' => $p->id, 'status' => $p->status]);
    }

    public function transitionPayment(Request $request, Payment $payment, PaymentService $payments): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:approve,release,hold,refund,cancel'],
            'password' => ['nullable', 'string', 'max:1024'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        if (in_array($v['action'], ['release', 'refund'], true) && empty($v['password'])) {
            return $this->fail($request, 'Password confirmation is required.');
        }
        try { $payments->transition($request->user(), $payment, $v['action'], $v['password'] ?? null, $v['reason'] ?? null); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Payment '.$v['action'].' done.', ['payment_id' => $payment->id, 'status' => $payment->fresh()->status]);
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        return back()->with('money_status', $message);
    }

    protected function fail(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) return response()->json(['ok' => false, 'message' => $message], 422);
        return back()->withInput()->with('money_error', $message);
    }
}
