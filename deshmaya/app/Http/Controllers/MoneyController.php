<?php
namespace App\Http\Controllers;

use App\Support\DateInput;
use App\Models\Payment;
use App\Models\SalaryAdjustment;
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
            // V154: JSON true/1.0 integer rule e 1 hoye jeto.
            'user_id' => ['required', 'integer', \App\Support\TextGuard::integerValue(), \Illuminate\Validation\Rule::exists('users', 'id')->whereNull('deleted_at')], // V134: soft-deleted id raw 404 na
            'basic' => ['required', 'numeric', 'min:0', 'max:9999999999.99'],
            'allowances_total' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'overtime_rate_per_hour' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'deductions_total' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'mode' => ['nullable', 'in:fixed,attendance'],
            // V118: is_active/effective_from form thekei set hobe;
            // age inactive/future structure UI diye thik hoto na.
            'is_active' => ['nullable', 'boolean'],
            'effective_from' => ['nullable', DateInput::day()],
            // V139: ZWSP-only reason audit e faka thakto.
            'reason' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
            // V178: purono tab er stamp — service stale hole badha dibe.
            'expected_updated_at' => ['nullable', 'string', 'max:64'],
        ]);
        // V105: form er faka optional field null hoye asto, service
        // setake "clear" mone kore allowances/OT/deductions/mode
        // muche dito. Faka mane ager tai thakbe; 0 dile clear.
        foreach (['allowances_total', 'overtime_rate_per_hour', 'deductions_total', 'mode', 'effective_from', 'is_active'] as $optional) {
            if (($v[$optional] ?? null) === null) {
                unset($v[$optional]);
            }
        }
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
        // V118: inactive/future structure skip hole message ei bolo.
        $skipped = (int) $run->getAttribute('_skipped_structures');
        $message = 'Payroll generated for '.$v['month'].'.'
            .($skipped > 0
                ? ' '.$skipped.' structure(s) skipped (inactive or future effective date).'
                : '');

        return $this->ok($request, $message,
            ['run_id' => $run->id, 'total_net' => $run->total_net, 'status' => $run->status,
                'skipped_structures' => $skipped]);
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
            'reason' => ['required', 'string', 'max:500', \App\Support\TextGuard::visible()], // V127: ZWSP reason na
            '_idem' => ['nullable', 'string', 'max:64'],
        ]);
        // V118: manager check age — non-manager onner payslip
        // er net duplicate-OK diye jante parto. Tarpor token
        // sudhu ek-i actor/payslip/type/amount hole duplicate;
        // mismatch hole 422, service eo ek-i check ache.
        if (! $payroll->isManager($request->user())) {
            return $this->fail($request, 'Only Operation Manager controls salary.');
        }
        $existing = $this->idemAdjustment($v['_idem'] ?? null);
        if ($existing) {
            if ((int) $existing->created_by !== $request->user()->id
                || (int) $existing->payslip_id !== $payslip->id
                // V150: legacy ' Bonus ' type hubohu replay
                // keo different bolto (service er motoi).
                || \App\Support\TextGuard::statusKey((string) $existing->type)
                    !== \App\Support\TextGuard::statusKey($v['type'])
                || \App\Support\Money::minor($existing->amount)
                    !== \App\Support\Money::minor($v['amount'])) {
                return $this->fail($request,
                    'This form token was already used for a different adjustment. Refresh and try again.');
            }

            return $this->ok($request, 'Already saved. This adjustment was recorded once.',
                ['payslip_id' => $payslip->id, 'net' => $payslip->fresh()->net, 'duplicate' => true]);
        }
        try { $payroll->adjustPayslip($request->user(), $payslip, $v['type'], $v['amount'], $v['reason'], $v['_idem'] ?? null); }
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
            'user_id' => ['required', 'integer', \App\Support\TextGuard::integerValue(), \Illuminate\Validation\Rule::exists('users', 'id')->whereNull('deleted_at')], // V134: soft-deleted id raw 404 na
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'reason' => ['required', 'string', 'max:500', \App\Support\TextGuard::visible()], // V127: ZWSP reason na
            '_idem' => ['nullable', 'string', 'max:64'],
        ]);
        try { $a = $payroll->createAdvance($request->user(), User::findOrFail($v['user_id']), $v['amount'], $v['reason'], $v['_idem'] ?? null); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        // V109: duplicate token e service ager row-i ferot dey.
        $duplicate = ! empty($v['_idem']) && ! $a->wasRecentlyCreated;
        return $this->ok($request, $duplicate
            ? 'Already saved. This advance was recorded once.' : 'Advance recorded.',
            ['advance_id' => $a->id, 'duplicate' => $duplicate]);
    }

    /** OM79: advance cancel / manual adjust, reason required. */
    public function transitionAdvance(Request $request, SalaryAdvance $advance, PayrollService $payroll): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:cancel,adjust'],
            'amount' => ['nullable', 'numeric', 'min:0.01', 'max:9999999999.99'],
            'reason' => ['required', 'string', 'max:500', \App\Support\TextGuard::visible()], // V127: ZWSP reason na
            '_idem' => ['nullable', 'string', 'max:64'],
        ]);
        $duplicate = false;
        try {
            if ($v['action'] === 'cancel') {
                $payroll->cancelAdvance($request->user(), $advance, $v['reason']);
            } else {
                if (empty($v['amount'])) {
                    return $this->fail($request, 'Adjust needs an amount.');
                }
                // V120: double submit e service duplicate flag dey.
                $adjusted = $payroll->adjustAdvance($request->user(), $advance, $v['amount'], $v['reason'], $v['_idem'] ?? null);
                $duplicate = (bool) $adjusted->getAttribute('_duplicate_adjust');
            }
        } catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, $duplicate
            ? 'Already saved. This advance adjustment was recorded once.'
            : 'Advance '.$v['action'].' done.',
            ['advance_id' => $advance->id, 'status' => $advance->fresh()->status, 'duplicate' => $duplicate]);
    }

    public function storePayment(Request $request, PaymentService $payments): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'type' => ['required', 'in:buyer,supplier,expense,salary,other'],
            'direction' => ['required', 'in:in,out'],
            'party_name' => ['required', 'string', 'max:255', \App\Support\TextGuard::visible()],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            // V102: sudhu config currency (BDT) — onno currency
            // hole total e BDT hishebe jog hoye jeto.
            'currency' => ['nullable', 'string', 'size:3',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    // V153: array currency te (string) cast 500 dito.
                    if (! is_string($value)) {
                        $fail('Currency must be text.');

                        return;
                    }
                    $allowed = strtoupper((string) config('dashboard.payment.currency', 'BDT'));
                    if (strtoupper(trim((string) $value)) !== $allowed) {
                        $fail('Currency must be '.$allowed.'.');
                    }
                }],
            'method' => ['nullable', 'in:cash,bank,bkash,nagad,other'],
            // V139: ZWSP-only reference/note blank record hoto.
            'reference' => ['nullable', 'string', 'max:255', \App\Support\TextGuard::visible()],
            'due_at' => ['nullable', DateInput::day()],
            'note' => ['nullable', 'string', 'max:2000', \App\Support\TextGuard::visible()],
            '_idem' => ['nullable', 'string', 'max:64'],
        ]);
        $v['idem_key'] = $v['_idem'] ?? null;
        try { $p = $payments->create($request->user(), $v); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        $duplicate = ! empty($v['_idem']) && ! $p->wasRecentlyCreated;
        return $this->ok($request, $duplicate
            ? 'Already saved. This payment was recorded once.'
            : 'Payment prepared for Operation Manager.',
            ['payment_id' => $p->id, 'status' => $p->status, 'duplicate' => $duplicate]);
    }

    public function transitionPayment(Request $request, Payment $payment, PaymentService $payments): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'action' => ['required', 'in:approve,release,hold,refund,cancel'],
            'password' => ['nullable', 'string', 'max:1024'],
            // V139: approve/release eo ZWSP reason audit e faka.
            'reason' => ['nullable', 'string', 'max:500', \App\Support\TextGuard::visible()],
        ]);
        if (in_array($v['action'], ['release', 'refund'], true) && empty($v['password'])) {
            return $this->fail($request, 'Password confirmation is required.');
        }
        // V123: refund/cancel/hold reason chara audit e faka
        // thakto — pore keu bujhto na taka keno ferot/bondho/
        // atke gelo. Release/approve ager motoi.
        if (in_array($v['action'], ['refund', 'cancel', 'hold'], true)
            && \App\Support\TextGuard::invisibleOnly($v['reason'] ?? '')) {
            return $this->fail($request, 'A reason is required to '.$v['action'].' a payment.');
        }
        try { $payments->transition($request->user(), $payment, $v['action'], $v['password'] ?? null, $v['reason'] ?? null); }
        catch (\DomainException $e) { return $this->fail($request, $e->getMessage()); }
        return $this->ok($request, 'Payment '.$v['action'].' done.', ['payment_id' => $payment->id, 'status' => $payment->fresh()->status]);
    }

    /** V118: ei _idem token er adjustment row (thakle). */
    protected function idemAdjustment(?string $token): ?SalaryAdjustment
    {
        $token = trim((string) $token);
        if ($token === '') return null;
        try {
            return \Illuminate\Support\Facades\Schema::hasColumn('salary_adjustments', 'idem_key')
                ? SalaryAdjustment::where('idem_key', mb_substr($token, 0, 64))->first()
                : null;
        } catch (\Throwable $e) { return null; }
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        return back()->with('money_status', $message);
    }

    protected function fail(Request $request, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) return response()->json(['ok' => false, 'message' => $message], 422);
        // V125: manual withInput password session e rekhe dito.
        return back()->exceptInput('password')->with('money_error', $message);
    }
}
