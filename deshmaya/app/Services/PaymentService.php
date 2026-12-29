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

    public function create(User $actor, array $data): Payment
    {
        $this->guard();
        $canPrepare = $this->isManager($actor) || $actor->role === StaffRole::Accounts;
        if (! $canPrepare) throw new \DomainException('Only Accounts or Operation Manager can prepare payments.');
        $amount = Money::maxZero($data['amount'] ?? 0);
        $limit = $this->isManager($actor) ? null
            : config('dashboard.payment.limits.'.($actor->role?->value ?? 'viewer'));
        if ($limit !== null && Money::minor($amount) > Money::minor($limit)) {
            throw new \DomainException('Amount exceeds your payment limit; ask Operation Manager.');
        }
        $payment = Payment::create([
            'type' => in_array($data['type'] ?? '', Payment::TYPES, true) ? $data['type'] : 'other',
            'direction' => ($data['direction'] ?? 'out') === 'in' ? 'in' : 'out',
            'party_name' => (string) ($data['party_name'] ?? ''),
            'amount' => $amount,
            'currency' => strtoupper(substr((string) ($data['currency'] ?? config('dashboard.payment.currency', 'BDT')), 0, 3)),
            'method' => in_array($data['method'] ?? '', Payment::METHODS, true) ? $data['method'] : 'cash',
            'reference' => $data['reference'] ?? null,
            'status' => 'pending',
            'due_at' => $data['due_at'] ?? null,
            'created_by' => $actor->id,
            'note' => $data['note'] ?? null,
        ]);
        Audit::log('payment.created', $payment, null, $payment->toArray(), null, $actor);
        return $payment;
    }

    public function transition(User $actor, Payment $payment, string $action, ?string $password = null, ?string $reason = null): Payment
    {
        $this->guardManager($actor);

        return DB::transaction(function () use ($actor, $payment, $action, $password, $reason) {
            // V102: stale model diye released/refunded payment abar
            // transition hoto. Lock kore fresh status ei switch.
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $before = $payment->toArray();
            switch ($action) {
                case 'approve':
                    if (! in_array($payment->status, ['pending', 'held'], true)) {
                        throw new \DomainException('Payment cannot be approved from '.$payment->status.'.');
                    }
                    $payment->update(['status' => 'approved', 'approved_by' => $actor->id]);
                    break;
                case 'release':
                    $this->reauth($actor, $password);
                    if (! in_array($payment->status, ['pending', 'approved', 'held'], true)) {
                        throw new \DomainException('Payment cannot be released from '.$payment->status.'.');
                    }
                    $payment->update(['status' => 'released', 'released_by' => $actor->id, 'paid_at' => now()]);
                    break;
                case 'hold':
                    if (! in_array($payment->status, ['pending', 'approved'], true)) throw new \DomainException('Payment cannot be held from '.$payment->status.'.');
                    $payment->update(['status' => 'held']);
                    break;
                case 'refund':
                    $this->reauth($actor, $password);
                    if ($payment->status !== 'released') throw new \DomainException('Only released payment can be refunded.');
                    $payment->update(['status' => 'refunded']);
                    break;
                case 'cancel':
                    if (! in_array($payment->status, ['pending', 'approved', 'held'], true)) throw new \DomainException('Payment cannot be cancelled from '.$payment->status.'.');
                    $payment->update(['status' => 'cancelled']);
                    break;
                default:
                    throw new \DomainException('Unknown payment action.');
            }
            Audit::log('payment.'.$action, $payment, $before, $payment->fresh()->toArray(), $reason, $actor);

            return $payment;
        });
    }

    public function listFor(?User $viewer): Collection
    {
        if (! $this->available() || ! $viewer) return collect();
        try {
            $q = Payment::with('creator')->latest();
            if (! $this->isManager($viewer) && $viewer->role !== StaffRole::Accounts) {
                $q->where('created_by', $viewer->id);
            }
            return $q->limit(100)->get();
        } catch (\Throwable $e) { return collect(); }
    }

    public function dueList(): Collection
    {
        if (! $this->available()) return collect();
        try {
            return Payment::whereIn('status', ['pending', 'approved', 'held'])
                ->orderByRaw('due_at is null, due_at')->get();
        } catch (\Throwable $e) { return collect(); }
    }

    /** @return array{due_total:string,due_count:int,in_released:string,out_released:string} */
    public function totals(): array
    {
        $zero = ['due_total' => '0.00', 'due_count' => 0, 'in_released' => '0.00', 'out_released' => '0.00'];
        if (! $this->available()) return $zero;
        try {
            $due = $this->dueList();
            return [
                'due_total' => Money::str($due->sum(fn ($p) => Money::minor($p->amount))),
                'due_count' => $due->count(),
                'in_released' => Money::str(Payment::where('status', 'released')->where('direction', 'in')->get()->sum(fn ($p) => Money::minor($p->amount))),
                'out_released' => Money::str(Payment::where('status', 'released')->where('direction', 'out')->get()->sum(fn ($p) => Money::minor($p->amount))),
            ];
        } catch (\Throwable $e) { return $zero; }
    }
}
