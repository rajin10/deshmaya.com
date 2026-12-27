<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * One entry point for audit logging (dashboard build, Step 1).
 *
 * Usage:
 *   Audit::log('salary.released', $payslip, before: [...], after: [...], reason: '...');
 *
 * Audit failure must never break the main action (payment, salary,
 * assignment), so errors are swallowed after reporting.
 */
class Audit
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function log(
        string $action,
        ?Model $subject = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?User $actor = null,
    ): ?AuditLog {
        try {
            return AuditLog::create([
                'actor_id' => $actor?->id ?? Auth::id(),
                'action' => $action,
                'subject_type' => $subject ? $subject::class : null,
                'subject_id' => $subject?->getKey(),
                'before' => $before,
                'after' => $after,
                'reason' => $reason,
                'ip' => request()?->ip(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
