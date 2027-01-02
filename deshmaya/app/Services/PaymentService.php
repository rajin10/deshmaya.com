<?php
namespace App\Services;

use App\Enums\StaffRole;
use App\Models\Payment;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Payments (Step 8). Accounts/OM create (prepare); only Operation
 * Manager approves, releases, holds, refunds — release/refund need
 * password re-auth. Every money action audit-logged.
 */
class PaymentService
{
    public function available(): bool
    {
        try { return Schema::hasTable('payments'); } catch (\Throwable $e) { return false; }
    }

    public function isManager(?User $u): bool { return (bool) $u && ($u->isOperationManager() || $u->is_admin); }

    private function guard(): void
    {
        if (! $this->available()) throw new \DomainException('Payments are starting; database update pending.');
    }

    private function guardManager(User $actor): void
    {
        $this->guard();
        if (! $this->isManager($actor)) throw new \DomainException('Only Operation Manager controls payment release.');
    }

    private function reauth(User $actor, ?string $password): void
    {
        if (! $password || ! Hash::check($password, (string) $actor->password)) {
            throw new \DomainException('Password confirmation failed.');
        }
    }

    /** V143: legacy casing; V197: blank status mane pending. */
    private function normStatus(mixed $status): string
    {
        $key = \App\Support\TextGuard::statusKey((string) $status);

        return $key === '' ? 'pending' : $key;
    }

    public function create(User $actor, array $data): Payment
    {
        $this->guard();
        $canPrepare = $this->isManager($actor) || $actor->staffRole() === StaffRole::Accounts;
        if (! $canPrepare) throw new \DomainException('Only Accounts or Operation Manager can prepare payments.');
        // V165: zero/negative amount 0.00 releasable payment
        // banato; service ei badha (controller min er poreo).
        if (Money::minor($data['amount'] ?? 0) <= 0) {
            throw new \DomainException('Payment amount must be more than zero.');
        }
        $amount = Money::maxZero($data['amount'] ?? 0);
        $limit = $this->isManager($actor) ? null
            : config('dashboard.payment.limits.'.($actor->staffRole()?->value ?? 'viewer'));
        if ($limit !== null && Money::minor($amount) > Money::minor($limit)) {
            throw new \DomainException('Amount exceeds your payment limit; ask Operation Manager.');
        }
        // V109: double click / retry te ek payment duibar record
        // hoto. Form er _idem token thakle ek token e ekbar-i;
        // token na thakle ager behaviour.
        // V165: ' Expense '/' In ' casing/space variant e
        // receivable chupchap payable (out) hoye jeto.
        $typeNorm = \App\Support\TextGuard::statusKey((string) ($data['type'] ?? ''));
        $type = in_array($typeNorm, Payment::TYPES, true) ? $typeNorm : 'other';
        $direction = \App\Support\TextGuard::statusKey((string) ($data['direction'] ?? 'out')) === 'in' ? 'in' : 'out';
        $partyName = (string) ($data['party_name'] ?? '');
        // V120: create jevabe normalize kore, idem match o
        // sevabei — method/due/reference/note/currency bodle
        // token reuse hole duplicate-OK hobe na.
        $currency = strtoupper(substr(trim((string) ($data['currency'] ?? config('dashboard.payment.currency', 'BDT'))), 0, 3));
        $methodNorm = \App\Support\TextGuard::statusKey((string) ($data['method'] ?? ''));
        $method = in_array($methodNorm, Payment::METHODS, true) ? $methodNorm : 'cash';
        $extra = [
            'method' => $method,
            'currency' => $currency,
            'reference' => $this->idemText($data['reference'] ?? null),
            'note' => $this->idemText($data['note'] ?? null),
            'due_date' => $this->idemDate($data['due_at'] ?? null),
        ];
        $idemKey = $this->idemKey($data['idem_key'] ?? null);
        if ($idemKey !== null) {
            $existing = Payment::withTrashed()->where('idem_key', $idemKey)->first();
            // V118: token onno actor/party/amount e reuse hole
            // ager payment duplicate-OK hobe na.
            if ($existing) {
                $this->assertIdemMatch($existing, $actor, $type, $direction, $partyName, $amount, $extra);

                return $existing;
            }
        }
        $payment = new Payment([
            'type' => $type,
            'direction' => $direction,
            'party_name' => $partyName,
            'amount' => $amount,
            'currency' => $currency,
            'method' => $method,
            'reference' => $data['reference'] ?? null,
            'status' => 'pending',
            'due_at' => $data['due_at'] ?? null,
            'created_by' => $actor->id,
            'note' => $data['note'] ?? null,
        ]);
        // idem_key fillable na, tai forceFill.
        if ($idemKey !== null) $payment->forceFill(['idem_key' => $idemKey]);
        try {
            $payment->save();
        } catch (\Illuminate\Database\QueryException $e) {
            // Ekshathe duita submit: unique index atkale prothom tai.
            $existing = $idemKey !== null
                ? Payment::withTrashed()->where('idem_key', $idemKey)->first() : null;
            if (! $existing) throw $e;
            $this->assertIdemMatch($existing, $actor, $type, $direction, $partyName, $amount, $extra);

            return $existing;
        }
        Audit::log('payment.created', $payment, null, $payment->toArray(), null, $actor);
        return $payment;
    }

    /** V118/V120: _idem token sudhu hubohu ek-i payment e dedupe. */
    private function assertIdemMatch(Payment $existing, User $actor, string $type, string $direction, string $partyName, mixed $amount, array $extra = []): void
    {
        // V149: cancelled/refunded/trashed payment token replay e
        // "already saved" bolle OM mone kore taka queue te ache.
        if ($existing->trashed()
            || in_array(\App\Support\TextGuard::statusKey((string) $existing->status),
                ['cancelled', 'refunded'], true)) {
            throw new \DomainException(
                'This form token was used for a cancelled or refunded payment. Refresh and try again.');
        }
        // V150: legacy stored casing/space (' Expense ',
        // ' bdt ') thakle hubohu replay o "different
        // payment" bole reject hoto, fresh token e duplicate
        // banto. Dui side-i normalize kore milao.
        $norm = fn (mixed $v) => \App\Support\TextGuard::statusKey((string) $v);
        if ((int) $existing->created_by !== $actor->id
            || $norm($existing->type) !== $norm($type)
            || $norm($existing->direction) !== $norm($direction)
            || trim((string) $existing->party_name) !== trim($partyName)
            || Money::minor($existing->amount) !== Money::minor($amount)
            || $norm($existing->method) !== $norm($extra['method'] ?? $existing->method)
            || strtoupper(trim((string) $existing->currency))
                !== strtoupper(trim((string) ($extra['currency'] ?? $existing->currency)))
            || $this->idemText($existing->reference) !== ($extra['reference'] ?? $this->idemText($existing->reference))
            || $this->idemText($existing->note) !== ($extra['note'] ?? $this->idemText($existing->note))
            || $this->idemDate($existing->due_at) !== ($extra['due_date'] ?? $this->idemDate($existing->due_at))) {
            throw new \DomainException(
                'This form token was already used for a different payment. Refresh and try again.');
        }
    }

    /** V120: faka ar null ek-i; pasher space bad. */
    private function idemText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /** V120: due sudhu date (Y-m-d) hisebe milbe. */
    private function idemDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        try {
            return \Carbon\Carbon::parse($text)->toDateString();
        } catch (\Throwable $e) {
            return $text;
        }
    }

    /** Token thakle ar column ready thakle-i idempotency on. */
    private function idemKey(mixed $token): ?string
    {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '') return null;
        try {
            return Schema::hasColumn('payments', 'idem_key')
                ? mb_substr($token, 0, 64) : null;
        } catch (\Throwable $e) { return null; }
    }

    public function transition(User $actor, Payment $payment, string $action, ?string $password = null, ?string $reason = null): Payment
    {
        $this->guardManager($actor);

        return DB::transaction(function () use ($actor, $payment, $action, $password, $reason) {
            // V102: stale model diye released/refunded payment abar
            // transition hoto. Lock kore fresh status ei switch.
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $before = $payment->toArray();
            // V143: legacy casing/space status eo transition hobe.
            $status = $this->normStatus($payment->status);
            switch ($action) {
                case 'approve':
                    if (! in_array($status, ['pending', 'held'], true)) {
                        throw new \DomainException('Payment cannot be approved from '.$payment->status.'.');
                    }
                    $this->assertPositiveAmount($payment);
                    $payment->update(['status' => 'approved', 'approved_by' => $actor->id]);
                    break;
                case 'release':
                    $this->reauth($actor, $password);
                    if (! in_array($status, ['pending', 'approved', 'held'], true)) {
                        throw new \DomainException('Payment cannot be released from '.$payment->status.'.');
                    }
                    $this->assertPositiveAmount($payment);
                    $payment->update(['status' => 'released', 'released_by' => $actor->id, 'paid_at' => now()]);
                    break;
                case 'hold':
                    if (! in_array($status, ['pending', 'approved'], true)) throw new \DomainException('Payment cannot be held from '.$payment->status.'.');
                    $payment->update(['status' => 'held']);
                    break;
                case 'refund':
                    $this->reauth($actor, $password);
                    if ($status !== 'released') throw new \DomainException('Only released payment can be refunded.');
                    $payment->update(['status' => 'refunded']);
                    break;
                case 'cancel':
                    if (! in_array($status, ['pending', 'approved', 'held'], true)) throw new \DomainException('Payment cannot be cancelled from '.$payment->status.'.');
                    $payment->update(['status' => 'cancelled']);
                    break;
                default:
                    throw new \DomainException('Unknown payment action.');
            }
            Audit::log('payment.'.$action, $payment, $before, $payment->fresh()->toArray(), $reason, $actor);

            return $payment;
        });
    }

    /** V197: negative/zero legacy approve/release na; hold/cancel cholbe. */
    private function assertPositiveAmount(Payment $payment): void
    {
        if (Money::minor($payment->amount) <= 0) {
            throw new \DomainException(
                'Payment amount must be more than zero. Hold or cancel this payment instead.');
        }
    }

    private function listQuery(User $viewer): \Illuminate\Database\Eloquent\Builder
    {
        // Non-terminal (pending/approved/held) age, na hole
        // 100 latest released er niche purono pending hariye
        // jeto. Group er vitore latest first.
        // V115: open payment due date age (purono due age) —
        // age newest first chilo, 100 cap e sobcheye purono
        // pending-i hariye jeto. Closed/released newest first.
        $q = Payment::with('creator')
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending', '', 'approved', 'held') THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending', '', 'approved', 'held') AND due_at IS NULL THEN 1 ELSE 0 END")
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending', '', 'approved', 'held') THEN due_at END ASC")
            ->orderByRaw("CASE WHEN ".\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending', '', 'approved', 'held') THEN created_at END ASC")
            ->orderByDesc('created_at')->orderByDesc('id');
        if (! $this->isManager($viewer) && $viewer->staffRole() !== StaffRole::Accounts) {
            $q->where('created_by', $viewer->id);
        }
        return $q;
    }

    public function listFor(?User $viewer): Collection
    {
        if (! $this->available() || ! $viewer) return collect();
        try {
            return $this->listQuery($viewer)->limit(100)->get();
        } catch (\Throwable $e) { return collect(); }
    }

    /** V109: 100 cap er baire koyta ache, page e "Showing X of Y". */
    public function countFor(?User $viewer): int
    {
        if (! $this->available() || ! $viewer) return 0;
        try {
            return $this->listQuery($viewer)->count();
        } catch (\Throwable $e) { return 0; }
    }

    public function dueList(): Collection
    {
        if (! $this->available()) return collect();
        try {
            return Payment::whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','','approved','held')")
                ->orderByRaw('due_at is null, due_at')->get();
        } catch (\Throwable $e) { return collect(); }
    }

    /** V112: due count cap chara (Action Centre badge). */
    public function dueCount(): int
    {
        if (! $this->available()) return 0;
        try {
            return Payment::whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('pending','','approved','held')")->count();
        } catch (\Throwable $e) { return 0; }
    }

    /** @return array{due_total:string,due_count:int,due_in_total:string,due_in_count:int,in_released:string,out_released:string} */
    public function totals(): array
    {
        $zero = ['due_total' => '0.00', 'due_count' => 0, 'due_in_total' => '0.00', 'due_in_count' => 0, 'in_released' => '0.00', 'out_released' => '0.00'];
        if (! $this->available()) return $zero;
        try {
            // V137: legacy onno-currency row BDT total e jog
            // hoto. Sudhu config currency (MoneyController
            // guard er motoi).
            $currency = strtoupper(trim((string) config('dashboard.payment.currency', 'BDT')));
            // V145: legacy ' bdt '/' In ' exact match e bad porto
            // ba ulta dike jog hoto.
            $due = $this->dueList()->filter(
                fn ($p) => strtoupper(trim((string) $p->currency)) === $currency);
            // V197: negative legacy row per-row clamp —
            // onno payment er total komate parbe na.
            // V119: money-in (buyer receivable) ar money-out
            // (supplier payable) jog kore "Due" dekhaito — dutoi
            // bhul. due_total ekhon sudhu to-pay (out); in alada.
            $isIn = fn ($p) => \App\Support\TextGuard::statusKey((string) $p->direction) === 'in';
            $dueOut = $due->reject($isIn);
            $dueIn = $due->filter($isIn);
            return [
                'due_total' => Money::str($dueOut->sum(fn ($p) => max(0, Money::minor($p->amount)))),
                'due_count' => $dueOut->count(),
                'due_in_total' => Money::str($dueIn->sum(fn ($p) => max(0, Money::minor($p->amount)))),
                'due_in_count' => $dueIn->count(),
                'in_released' => Money::str(Payment::whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'released'")->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." = 'in'")->whereRaw('UPPER(TRIM(currency)) = ?', [$currency])->get()->sum(fn ($p) => max(0, Money::minor($p->amount)))),
                'out_released' => Money::str(Payment::whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'released'")->whereRaw(\App\Support\TextGuard::sqlStatusKey('direction')." = 'out'")->whereRaw('UPPER(TRIM(currency)) = ?', [$currency])->get()->sum(fn ($p) => max(0, Money::minor($p->amount)))),
            ];
        } catch (\Throwable $e) { return $zero; }
    }
}
