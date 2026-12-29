<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\DailyUpdate;
use App\Models\Payment;
use App\Models\Payslip;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * CSV export + import (Step 9). CSV only for now — no new packages for
 * XLSX/PDF. Exports are formula-injection safe and audit-logged.
 * Imports are Operation Manager only, dry-run first, and never accept
 * passwords from a file (new employees get a random password and must
 * reset it through the panel password-reset flow).
 */
class ExportImportService
{
    public const EXPORT_TYPES = ['attendance', 'tasks', 'daily_updates', 'payments', 'payslips', 'audit_log'];
    public const IMPORT_TYPES = ['employees', 'tasks', 'attendance'];

    public function isManager(User $user): bool
    {
        return $user->isOperationManager() || (bool) $user->is_admin;
    }

    /** Prefix spreadsheet-formula starters so a cell can never execute. */
    public static function csvSafe(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;
        $trimmed = ltrim($text);

        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }

    /** @return array<int, string> */
    public function templateHeaders(string $type): array
    {
        return match ($type) {
            'employees' => ['name', 'email', 'role', 'employee_code', 'designation', 'phone'],
            'tasks' => ['title', 'assignee_email', 'due_at', 'priority', 'brief'],
            'attendance' => ['email', 'date', 'check_in', 'check_out', 'status'],
            default => [],
        };
    }

    public function templateExample(string $type): array
    {
        return match ($type) {
            'employees' => ['Example Person', 'person@example.com', 'content_lead', 'DM-005', 'Content & Brand Lead', '01XXXXXXXXX'],
            'tasks' => ['Example task title', 'person@example.com', '2026-12-30 18:00', 'normal', 'Short brief with source assets noted'],
            'attendance' => ['person@example.com', '2026-12-28', '09:05', '18:10', 'present'],
            default => [],
        };
    }

    /**
     * Export dataset as [headers, rows]. Permission rules:
     * manager = all; payments = manager/accounts; audit = manager only;
     * everything else non-manager = own rows only.
     *
     * @return array{0: array<int,string>, 1: array<int, array<int,mixed>>}
     */
    public function dataset(User $actor, string $type, ?string $from = null, ?string $to = null): array
    {
        if (! in_array($type, self::EXPORT_TYPES, true)) {
            throw new \DomainException('Unknown export type.');
        }
        $manager = $this->isManager($actor);
        if ($type === 'audit_log' && ! $manager) {
            throw new \DomainException('Audit log export is Operation Manager only.');
        }
        if ($type === 'payments' && ! $manager && $actor->role !== StaffRole::Accounts) {
            throw new \DomainException('Payment export is Operation Manager / Accounts only.');
        }

        [$fromAt, $toAt] = $this->range($from, $to);
        $own = $manager ? null : $actor->id;

        return match ($type) {
            'attendance' => $this->attendanceRows($fromAt, $toAt, $own),
            'tasks' => $this->taskRows($fromAt, $toAt, $own),
            'daily_updates' => $this->updateRows($fromAt, $toAt, $own),
            'payments' => $this->paymentRows($fromAt, $toAt),
            'payslips' => $this->payslipRows($fromAt, $toAt, $own),
            'audit_log' => $this->auditRows($fromAt, $toAt),
        };
    }

    public function auditExport(User $actor, string $type, int $rows): void
    {
        Audit::log('export.'.$type, null, null, ['rows' => $rows], 'CSV export', $actor);
    }

    /**
     * Validate import rows without writing. $rows are assoc arrays keyed
     * by template headers (lowercase). Returns per-row errors.
     *
     * @return array{ok: int, errors: array<int, string>}
     */
    public function importDryRun(User $actor, string $type, array $rows): array
    {
        $this->assertImporter($actor, $type);
        $errors = [];
        $ok = 0;
        $seenCodes = [];

        foreach ($rows as $i => $row) {
            $rowErrors = $this->validateImportRow($type, $row, $seenCodes);
            if ($rowErrors) {
                foreach ($rowErrors as $error) {
                    $errors[] = 'Row '.($i + 2).': '.$error;
                }
            } else {
                $ok++;
            }
        }

        return ['ok' => $ok, 'errors' => $errors];
    }

    /**
     * Apply a previously dry-run import. Rows with errors are skipped
     * and reported; valid rows are written. Audit-logged.
     *
     * @return array{created: int, updated: int, skipped: int, errors: array<int,string>, notes: array<int,string>}
     */
    public function importConfirm(User $actor, string $type, array $rows): array
    {
        $this->assertImporter($actor, $type);
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'notes' => []];
        $seenCodes = [];

        foreach ($rows as $i => $row) {
            $rowErrors = $this->validateImportRow($type, $row, $seenCodes);
            if ($rowErrors) {
                $result['skipped']++;
                foreach ($rowErrors as $error) {
                    $result['errors'][] = 'Row '.($i + 2).': '.$error;
                }
                continue;
            }

            try {
                $outcome = match ($type) {
                    'employees' => $this->importEmployee($row, $result),
                    'tasks' => $this->importTask($actor, $row),
                    'attendance' => $this->importAttendance($row),
                };
                $result[$outcome]++;
            } catch (\Throwable $e) {
                report($e);
                $result['skipped']++;
                $result['errors'][] = 'Row '.($i + 2).': '.$e->getMessage();
            }
        }

        Audit::log('import.'.$type, null, null, [
            'created' => $result['created'], 'updated' => $result['updated'],
            'skipped' => $result['skipped'],
        ], 'CSV import confirm', $actor);

        return $result;
    }

    protected function assertImporter(User $actor, string $type): void
    {
        if (! $this->isManager($actor)) {
            throw new \DomainException('Import is Operation Manager only.');
        }
        if (! in_array($type, self::IMPORT_TYPES, true)) {
            throw new \DomainException('Unknown import type.');
        }
    }

    /**
     * $seenCodes tracks employee_code => email inside one file, so a
     * code repeated for two people is caught in the dry run instead
     * of failing on the unique index mid-confirm.
     *
     * @param  array<string, string>  $seenCodes
     * @return array<int, string>
     */
    protected function validateImportRow(string $type, array $row, array &$seenCodes = []): array
    {
        $errors = [];
        $get = fn (string $key) => trim((string) ($row[$key] ?? ''));
        // Dry run must catch what the database would reject at
        // confirm: varchar(255) overflow, impossible dates/times
        // that Carbon silently rolls over, duplicate codes.
        $tooLong = function (string $field) use ($get, &$errors): void {
            if (mb_strlen($get($field)) > 255) {
                $errors[] = $field.' is too long (max 255 characters).';
            }
        };

        if (array_key_exists('password', $row) && $get('password') !== '') {
            $errors[] = 'password column is not accepted; remove it (passwords are never imported).';
        }

        if ($type === 'employees') {
            if ($get('name') === '') {
                $errors[] = 'name is required.';
            }
            if (! filter_var($get('email'), FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'valid email is required.';
            }
            if ($get('role') !== '' && ! StaffRole::tryFrom($get('role'))) {
                $errors[] = 'role must be one of: '.implode(', ', array_column(StaffRole::cases(), 'value')).'.';
            }
            foreach (['name', 'email', 'employee_code', 'designation', 'phone'] as $field) {
                $tooLong($field);
            }
            $code = $get('employee_code');
            if ($code !== '') {
                $email = strtolower($get('email'));
                $key = strtolower($code);
                if (isset($seenCodes[$key]) && $seenCodes[$key] !== $email) {
                    $errors[] = 'employee_code '.$code.' is used for two people in this file.';
                } elseif ($this->employeeCodeTaken($code, $email)) {
                    $errors[] = 'employee_code '.$code.' already belongs to another employee.';
                } elseif ($errors === []) {
                    // Only a row that will actually import claims the
                    // code; a skipped row must not block a later one.
                    $seenCodes[$key] = $email;
                }
            }
        } elseif ($type === 'tasks') {
            if ($get('title') === '') {
                $errors[] = 'title is required.';
            }
            $tooLong('title');
            if (! filter_var($get('assignee_email'), FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'valid assignee_email is required.';
            } elseif (! $this->userByEmail($get('assignee_email'))) {
                $errors[] = 'assignee not found for email '.$get('assignee_email').'.';
            }
            if ($get('due_at') !== '' && ! strtotime($get('due_at'))) {
                $errors[] = 'due_at is not a readable date/time.';
            } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $get('due_at'), $m)
                && ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                // strtotime rolls 2026-02-31 over to 3 March; the
                // task would land on a day nobody typed.
                $errors[] = 'due_at date does not exist (check the day/month).';
            }
            if ($get('priority') !== '' && ! in_array($get('priority'), Task::PRIORITIES, true)) {
                $errors[] = 'priority must be low, normal, high or urgent.';
            }
        } elseif ($type === 'attendance') {
            if (! filter_var($get('email'), FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'valid email is required.';
            } elseif (! $this->userByEmail($get('email'))) {
                $errors[] = 'employee not found for email '.$get('email').'.';
            }
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $get('date'), $m)
                || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $errors[] = 'date must be a real YYYY-MM-DD date.';
            }
            foreach (['check_in', 'check_out'] as $field) {
                if ($get($field) === '') {
                    continue;
                }
                // 99:99 matched the old pattern and Carbon rolled it
                // days forward, so worked minutes came out wrong.
                if (! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $get($field), $t)
                    || (int) $t[1] > 23 || (int) $t[2] > 59 || (int) ($t[3] ?? 0) > 59) {
                    $errors[] = $field.' must be HH:MM (00:00-23:59).';
                }
            }
            $statuses = ['present', 'late', 'absent', 'leave', 'half_day'];
            if ($get('status') !== '' && ! in_array($get('status'), $statuses, true)) {
                $errors[] = 'status must be one of: '.implode(', ', $statuses).'.';
            }
        }

        return $errors;
    }

    protected function importEmployee(array $row, array &$result): string
    {
        $email = strtolower(trim((string) $row['email']));
        $user = User::query()->where('email', $email)->first();
        $data = [
            'name' => trim((string) $row['name']),
            'role' => ($row['role'] ?? '') !== '' ? StaffRole::from(trim((string) $row['role'])) : ($user?->role),
            'employee_code' => ($row['employee_code'] ?? '') !== '' ? trim((string) $row['employee_code']) : $user?->employee_code,
            'designation' => ($row['designation'] ?? '') !== '' ? trim((string) $row['designation']) : $user?->designation,
            'phone' => ($row['phone'] ?? '') !== '' ? trim((string) $row['phone']) : $user?->phone,
        ];

        if ($user) {
            // V97: CSV import diye existing employee role bodle
            // jeto password/reason charai (OM78 bypass). Role
            // change Employee page thekei hobe.
            if ($data['role'] !== null && $data['role'] !== $user->role) {
                $data['role'] = $user->role;
                $result['notes'][] = $email.': role not changed by import — use Employee page with password and reason.';
            }
            $user->forceFill($data)->save();

            return 'updated';
        }

        User::create(array_merge($data, [
            'email' => $email,
            // Random unknown password: employee must use password reset.
            'password' => Hash::make(Str::random(40)),
            'is_active' => true,
        ]));
        $result['notes'][] = $email.': created with a random password — send password reset before first login.';

        return 'created';
    }

    protected function importTask(User $actor, array $row): string
    {
        $assignee = $this->userByEmail(trim((string) $row['assignee_email']));
        Task::create([
            'title' => trim((string) $row['title']),
            'brief' => trim((string) ($row['brief'] ?? '')) ?: null,
            'assigned_to' => $assignee->id,
            'assigned_by' => $actor->id,
            'status' => 'new',
            'priority' => ($row['priority'] ?? '') !== '' ? trim((string) $row['priority']) : 'normal',
            'due_at' => ($row['due_at'] ?? '') !== ''
                ? Carbon::parse(trim((string) $row['due_at']), $this->timezone())->utc() : null,
        ]);

        return 'created';
    }

    protected function importAttendance(array $row): string
    {
        $user = $this->userByEmail(trim((string) $row['email']));
        $date = trim((string) $row['date']);
        $tz = $this->timezone();
        $checkIn = ($row['check_in'] ?? '') !== ''
            ? Carbon::parse($date.' '.trim((string) $row['check_in']), $tz) : null;
        $checkOut = ($row['check_out'] ?? '') !== ''
            ? Carbon::parse($date.' '.trim((string) $row['check_out']), $tz) : null;
        $worked = ($checkIn && $checkOut && $checkOut->gt($checkIn))
            ? $checkIn->diffInMinutes($checkOut) : 0;

        $existing = AttendanceSession::query()
            ->where('user_id', $user->id)->whereDate('work_date', $date)->first();
        $data = [
            'user_id' => $user->id,
            'work_date' => $date,
            'check_in_at' => $checkIn?->copy()->utc(),
            'check_out_at' => $checkOut?->copy()->utc(),
            'status' => ($row['status'] ?? '') !== '' ? trim((string) $row['status']) : 'present',
            'worked_minutes' => $worked,
            'note' => 'Imported from CSV',
        ];

        if ($existing) {
            $existing->forceFill($data)->save();

            return 'updated';
        }
        AttendanceSession::create($data);

        return 'created';
    }

    protected function userByEmail(string $email): ?User
    {
        try {
            return User::query()->where('email', strtolower($email))->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** employee_code is unique; another person's code must fail dry run. */
    protected function employeeCodeTaken(string $code, string $email): bool
    {
        try {
            $owner = User::query()->where('employee_code', $code)->first(['email']);

            return $owner !== null && strtolower((string) $owner->email) !== $email;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    protected function timezone(): string
    {
        return (string) config('dashboard.attendance.timezone', 'Asia/Dhaka');
    }

    /** @return array{0: Carbon, 1: Carbon} */
    protected function range(?string $from, ?string $to): array
    {
        $tz = $this->timezone();
        $fromAt = $from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)
            ? Carbon::parse($from, $tz)->startOfDay()
            : Carbon::now($tz)->startOfMonth();
        $toAt = $to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)
            ? Carbon::parse($to, $tz)->endOfDay()
            : Carbon::now($tz)->endOfMonth();

        return [$fromAt, $toAt];
    }

    protected function rows(string $table, array $headers, callable $fn): array
    {
        try {
            if (! Schema::hasTable($table)) {
                return [$headers, []];
            }

            return [$headers, $fn()];
        } catch (\Throwable $e) {
            report($e);

            return [$headers, []];
        }
    }

    protected function attendanceRows(Carbon $from, Carbon $to, ?int $own): array
    {
        $headers = ['date', 'name', 'email', 'status', 'check_in', 'check_out',
            'late_minutes', 'worked_minutes', 'break_minutes', 'overtime_minutes', 'note'];

        return $this->rows('attendance_sessions', $headers, function () use ($from, $to, $own) {
            $q = AttendanceSession::query()->with('user:id,name,email')
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString())
                ->orderBy('work_date');
            if ($own) {
                $q->where('user_id', $own);
            }

            return $q->limit(5000)->get()->map(fn ($s) => [
                $s->work_date?->format('Y-m-d'), $s->user?->name, $s->user?->email, $s->status,
                $s->check_in_at?->setTimezone($this->timezone())->format('Y-m-d H:i'),
                $s->check_out_at?->setTimezone($this->timezone())->format('Y-m-d H:i'),
                $s->late_minutes, $s->worked_minutes, $s->break_minutes, $s->overtime_minutes, $s->note,
            ])->all();
        });
    }

    protected function taskRows(Carbon $from, Carbon $to, ?int $own): array
    {
        $headers = ['id', 'title', 'assignee', 'assignee_email', 'status', 'priority',
            'due_at', 'completed_at', 'progress_percent', 'proof_url'];

        return $this->rows('tasks', $headers, function () use ($from, $to, $own) {
            $q = Task::query()->with('assignee:id,name,email')
                ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
                ->orderBy('id');
            if ($own) {
                $q->where('assigned_to', $own);
            }

            return $q->limit(5000)->get()->map(fn ($t) => [
                $t->id, $t->title, $t->assignee?->name, $t->assignee?->email, $t->status,
                $t->priority, $t->due_at?->setTimezone($this->timezone())->format('Y-m-d H:i'),
                $t->completed_at?->setTimezone($this->timezone())->format('Y-m-d H:i'),
                $t->progress_percent, $t->proof_url,
            ])->all();
        });
    }

    protected function updateRows(Carbon $from, Carbon $to, ?int $own): array
    {
        $headers = ['date', 'name', 'email', 'status', 'plan', 'done', 'blockers', 'tomorrow'];

        return $this->rows('daily_updates', $headers, function () use ($from, $to, $own) {
            $q = DailyUpdate::query()->with('user:id,name,email')
                ->whereDate('work_date', '>=', $from->toDateString())->whereDate('work_date', '<=', $to->toDateString())
                ->orderBy('work_date');
            if ($own) {
                $q->where('user_id', $own);
            }

            return $q->limit(5000)->get()->map(fn ($u) => [
                $u->work_date?->format('Y-m-d'), $u->user?->name, $u->user?->email,
                $u->status, $u->plan, $u->done, $u->blockers, $u->tomorrow,
            ])->all();
        });
    }

    protected function paymentRows(Carbon $from, Carbon $to): array
    {
        $headers = ['id', 'type', 'direction', 'party_name', 'amount', 'currency',
            'method', 'reference', 'status', 'due_at', 'paid_at', 'note'];

        return $this->rows('payments', $headers, fn () => Payment::query()
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->orderBy('id')->limit(5000)->get()
            ->map(fn ($p) => [$p->id, $p->type, $p->direction, $p->party_name, $p->amount,
                $p->currency, $p->method, $p->reference, $p->status,
                $p->due_at?->format('Y-m-d'), $p->paid_at?->format('Y-m-d H:i'), $p->note])->all());
    }

    protected function payslipRows(Carbon $from, Carbon $to, ?int $own): array
    {
        $headers = ['month', 'name', 'email', 'basic', 'allowances', 'overtime_amount',
            'bonus', 'deductions', 'advance_adjusted', 'absent_days', 'late_days', 'net', 'status'];

        return $this->rows('payslips', $headers, function () use ($from, $to, $own) {
            $months = [];
            $cursor = $from->copy()->startOfMonth();
            while ($cursor->lte($to)) {
                $months[] = $cursor->format('Y-m');
                $cursor->addMonth();
            }
            $q = Payslip::query()->with(['user:id,name,email', 'run:id,month'])
                ->whereHas('run', fn ($r) => $r->whereIn('month', $months));
            if ($own) {
                $q->where('user_id', $own);
            }

            return $q->limit(5000)->get()->map(fn ($s) => [
                $s->run?->month, $s->user?->name, $s->user?->email, $s->basic, $s->allowances,
                $s->overtime_amount, $s->bonus, $s->deductions, $s->advance_adjusted,
                $s->absent_days, $s->late_days, $s->net, $s->status,
            ])->all();
        });
    }

    protected function auditRows(Carbon $from, Carbon $to): array
    {
        $headers = ['id', 'created_at', 'actor', 'actor_email', 'action',
            'subject_type', 'subject_id', 'reason', 'ip'];

        return $this->rows('audit_logs', $headers, fn () => AuditLog::query()
            ->with('actor:id,name,email')
            ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
            ->orderByDesc('id')->limit(5000)->get()
            ->map(fn ($a) => [$a->id,
                $a->created_at?->setTimezone($this->timezone())->format('Y-m-d H:i:s'),
                $a->actor?->name, $a->actor?->email, $a->action,
                $a->subject_type, $a->subject_id, $a->reason, $a->ip])->all());
    }
}
