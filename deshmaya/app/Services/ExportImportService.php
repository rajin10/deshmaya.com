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

        [$fromAt, $toAt, $clamped] = $this->range($from, $to);
        $own = $manager ? null : $actor->id;

        [$headers, $rows] = match ($type) {
            'attendance' => $this->attendanceRows($fromAt, $toAt, $own),
            'tasks' => $this->taskRows($fromAt, $toAt, $own),
            'daily_updates' => $this->updateRows($fromAt, $toAt, $own),
            'payments' => $this->paymentRows($fromAt, $toAt),
            'payslips' => $this->payslipRows($fromAt, $toAt, $own),
            'audit_log' => $this->auditRows($fromAt, $toAt),
        };

        // V119: range clamp chupchap chilo — file complete mone
        // hoto. Truncation marker er moto ekhaneo marker row.
        if ($clamped) {
            array_unshift($rows, array_pad(
                ['# NOTE: date range was limited to 366 days (years 2000-2037). Export a smaller range for older rows.'],
                count($headers), ''));
        }

        return [$headers, $rows];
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
        $seenEmails = [];
        $seenAttendance = [];

        foreach ($rows as $i => $row) {
            $rowErrors = $this->validateImportRow($type, $row, $seenCodes,
                $seenEmails, $seenAttendance);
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
        $seenEmails = [];
        $seenAttendance = [];

        foreach ($rows as $i => $row) {
            $rowErrors = $this->validateImportRow($type, $row, $seenCodes,
                $seenEmails, $seenAttendance);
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
                // V114: raw SQL error OM ke dekhano hoto.
                $result['errors'][] = 'Row '.($i + 2)
                    .': could not save this row. Check duplicate email/code or date, then try again.';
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
    protected function validateImportRow(string $type, array $row, array &$seenCodes = [], array &$seenEmails = [], array &$seenAttendance = []): array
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
            if ($get('name') === ''
                || \App\Support\TextGuard::invisibleOnly($get('name'))) {
                $errors[] = 'name is required.';
            }
            // Name/designation sob dashboard e dekha jay —
            // CSV diye phone/email bosale hidden phone bypass.
            if (\App\Support\ContactGuard::contains($get('name'))) {
                $errors[] = 'name cannot be a phone number or email.';
            }
            if (\App\Support\ContactGuard::contains($get('designation'))) {
                $errors[] = 'designation cannot be a phone number or email.';
            }
            if (! filter_var($get('email'), FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'valid email is required.';
            }
            if ($get('role') !== '' && ! StaffRole::tryFrom($get('role'))) {
                $errors[] = 'role must be one of: '.implode(', ', array_column(StaffRole::cases(), 'value')).'.';
            }
            // V119: notun row e operation_manager dile CSV diyei
            // full OM account banto (password+reason gate bypass).
            // Age employee banao, role Employee page theke dao.
            if ($get('role') === StaffRole::OperationManager->value
                && filter_var($get('email'), FILTER_VALIDATE_EMAIL)
                && ! $this->userByEmail($get('email'))) {
                $errors[] = 'role operation_manager cannot be created by import — create the employee first, then set the role on the Employee page with password and reason.';
            }
            // V122: role blank + notun email = role-charai
            // active orphan account banto. Existing user er
            // blank role mane "keep" — seta thakbe.
            if ($get('role') === ''
                && filter_var($get('email'), FILTER_VALIDATE_EMAIL)
                && ! $this->userByEmail($get('email'))) {
                $errors[] = 'role is required for a new employee.';
            }
            foreach (['email', 'phone'] as $field) {
                $tooLong($field);
            }
            // V122: import cap profile/edit cap er cheye boro
            // chilo — 200-char name import hole pore profile
            // save-i hoto na.
            foreach (['name' => 120, 'designation' => 120, 'employee_code' => 40] as $field => $cap) {
                if (mb_strlen($get($field)) > $cap) {
                    $errors[] = $field.' is too long (max '.$cap.' characters).';
                }
            }
            // V115: profile/employee-edit er phone rule ekhaneo —
            // ajgubi lomba phone import hole employee nijer
            // profile save korte parto na.
            if ($get('phone') !== ''
                && (mb_strlen($get('phone')) > 20
                    || ! preg_match('/^\+?\(?(?:[0-9][\s\-()]*){5,14}[0-9]$/', $get('phone')))) {
                $errors[] = 'phone must be a real phone number (max 20 characters).';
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
            // Ek file e ek email duibar thakle dry run "2 ok"
            // bolto, confirm e porer row ager ta overwrite
            // kore dito — prothom row er data hariye jeto.
            if (filter_var($get('email'), FILTER_VALIDATE_EMAIL)) {
                $emailKey = strtolower($get('email'));
                if (isset($seenEmails[$emailKey])) {
                    $errors[] = 'email '.$get('email')
                        .' is used twice in this file. Keep one row per person.';
                } elseif ($errors === []) {
                    $seenEmails[$emailKey] = true;
                }
            }
        } elseif ($type === 'tasks') {
            if ($get('title') === ''
                || \App\Support\TextGuard::invisibleOnly($get('title'))) {
                $errors[] = 'title is required.';
            }
            $tooLong('title');
            // V137: brief cap chilo na — lomba brief import
            // hole pore task edit save-i hoto na.
            if (mb_strlen($get('brief')) > 5000) {
                $errors[] = 'brief is too long (max 5000 characters).';
            }
            if (! filter_var($get('assignee_email'), FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'valid assignee_email is required.';
            } elseif (! ($assignee = $this->userByEmail($get('assignee_email')))) {
                $errors[] = 'assignee not found for email '.$get('assignee_email').'.';
            } elseif ($assignee->is_active === false
                || ($assignee->role === null && ! $assignee->is_admin)) {
                // V110: UI assign e inactive/no-role badha chilo,
                // CSV import e chilo na — kaj hariye jeto.
                $errors[] = 'assignee '.$get('assignee_email').' is not active staff.';
            }
            // V119: "next Friday" / "+3 days" pass korto, confirm
            // onno dine hole deadline chupchap sore jeto; time
            // range o check hoto na. Strict date/time sudhu.
            if ($get('due_at') !== ''
                && (! preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $get('due_at'), $m)
                    // V121: year bound chilo na — 0999/2040 due
                    // TIMESTAMP column e crash / hariye jeto.
                    || (int) $m[1] < 2000 || (int) $m[1] > 2037
                    || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                    || (isset($m[4]) && $m[4] !== ''
                        && ((int) $m[4] > 23 || (int) $m[5] > 59
                            || (int) ($m[6] ?? 0) > 59)))) {
                $errors[] = 'due_at must be YYYY-MM-DD or YYYY-MM-DD HH:MM (real date, years 2000-2037, 00:00-23:59).';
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
                // V121: 0999 attendance import hoye purono
                // payroll/report e dhukto; year 2000-2037.
                || (int) $m[1] < 2000 || (int) $m[1] > 2037
                || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $errors[] = 'date must be a real YYYY-MM-DD date (years 2000-2037).';
            } elseif ($get('date') > now($this->timezone())->toDateString()) {
                // V110: future attendance import hoye payroll/
                // report e dhuke jeto.
                $errors[] = 'date cannot be in the future.';
            }
            // V110: check_out check_in er age hole worked 0,
            // kintu present hishebe save hoto.
            if ($get('check_in') !== '' && $get('check_out') !== ''
                && preg_match('/^\d{1,2}:\d{2}/', $get('check_in'))
                && preg_match('/^\d{1,2}:\d{2}/', $get('check_out'))) {
                $toMin = fn (string $t) => ((int) explode(':', $t)[0]) * 60
                    + (int) explode(':', $t)[1];
                if ($toMin($get('check_out')) <= $toMin($get('check_in'))) {
                    $errors[] = 'check_out must be after check_in.';
                }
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
            // V117: ajker future time (10tay 23:59 check-out)
            // import hoye future worked hour banto; ek side
            // time purono onno side er sathe ulta holeo save hoto.
            $nowLocal = now($this->timezone());
            if ($get('date') === $nowLocal->toDateString()) {
                foreach (['check_in', 'check_out'] as $field) {
                    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $get($field), $t)
                        && sprintf('%02d:%02d:%02d', $t[1], $t[2], $t[3] ?? 0)
                            > $nowLocal->format('H:i:s')) {
                        $errors[] = $field.' cannot be in the future today.';
                    }
                }
            }
            $importUser = $this->userByEmail($get('email'));
            if ($importUser && preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('date'))) {
                $existingSession = AttendanceSession::query()
                    ->where('user_id', $importUser->id)
                    ->whereDate('work_date', $get('date'))->first();
                $effIn = $get('check_in') !== '' ? $get('check_in')
                    : $existingSession?->check_in_at?->copy()
                        ->setTimezone($this->timezone())->format('H:i:s');
                $effOut = $get('check_out') !== '' ? $get('check_out')
                    : $existingSession?->check_out_at?->copy()
                        ->setTimezone($this->timezone())->format('H:i:s');
                if ($effIn && $effOut
                    && preg_match('/^\d{1,2}:\d{2}/', (string) $effIn)
                    && preg_match('/^\d{1,2}:\d{2}/', (string) $effOut)
                    && strtotime((string) $effOut) <= strtotime((string) $effIn)
                    && ! ($get('check_in') !== '' && $get('check_out') !== '')) {
                    $errors[] = 'check_in/check_out ulta hobe purono time er sathe — duita time-i pathao.';
                }
                // V123: sudhu email+date row (status/time sob
                // faka) notun session e 'present' baniye dito —
                // keu asole asheni, payroll e present. Purono
                // session thakle blank mane keep, seta cholbe;
                // blank status + time thakleo ager moto derive.
                if (! $existingSession
                    && $get('status') === ''
                    && $get('check_in') === '' && $get('check_out') === '') {
                    $errors[] = 'status or check_in/check_out is required — an email and date alone cannot mark present.';
                }
            }
            $statuses = ['present', 'late', 'absent', 'leave', 'half_day'];
            if ($get('status') !== '' && ! in_array($get('status'), $statuses, true)) {
                $errors[] = 'status must be one of: '.implode(', ', $statuses).'.';
            }
            // V138: absent/leave + check-in/out time ek sathe
            // import hoto — payroll deduction o worked hour
            // duitai katto. Abar sudhu check-out (check-in nai)
            // present row employee ke check-in lockout korto.
            $effStatus = strtolower(trim($get('status') !== '' ? $get('status')
                : (string) (isset($existingSession) ? $existingSession?->status : '')));
            $hasIn = $get('check_in') !== ''
                || (isset($existingSession) && $existingSession?->check_in_at);
            $hasOut = $get('check_out') !== ''
                || (isset($existingSession) && $existingSession?->check_out_at);
            if (in_array($effStatus, ['absent', 'leave'], true)
                && ($hasIn || $hasOut)) {
                $errors[] = 'absent/leave row cannot have check_in/check_out time. Clear the time or fix the status.';
            }
            if ($get('check_out') !== '' && ! $hasIn) {
                $errors[] = 'check_out needs check_in too — add check_in, or clear check_out.';
            }
            // Ek file e ekjon er ek din duibar thakle porer
            // row ager time/status overwrite kore dito.
            if (filter_var($get('email'), FILTER_VALIDATE_EMAIL)
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $get('date'))) {
                $dayKey = strtolower($get('email')).'|'.$get('date');
                if (isset($seenAttendance[$dayKey])) {
                    $errors[] = 'attendance for '.$get('email').' on '
                        .$get('date').' is used twice in this file. Keep one row per day.';
                } elseif ($errors === []) {
                    $seenAttendance[$dayKey] = true;
                }
            }
        }

        return $errors;
    }

    protected function importEmployee(array $row, array &$result): string
    {
        $email = strtolower(trim((string) $row['email']));
        // V138: stored mixed-case email exact lookup e miss kore
        // dwitiyo account (OM role shoho) banto — userByEmail.
        $user = $this->userByEmail($email);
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
            // V136: admin account er identity field import diyeo
            // bodlabe na (Employee page guard er bypass chilo).
            if ($user->is_admin) {
                $changed = $data['name'] !== $user->name
                    || $data['employee_code'] !== $user->employee_code
                    || $data['designation'] !== $user->designation
                    || $data['phone'] !== $user->phone;
                $data['name'] = $user->name;
                $data['employee_code'] = $user->employee_code;
                $data['designation'] = $user->designation;
                $data['phone'] = $user->phone;
                if ($changed) {
                    $result['notes'][] = $email.': admin details not changed by import — use Employee page.';
                }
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
        // V115: concurrent confirm / re-import e ek-i task
        // duibar banto. Same actor er hubohu task 10 minute e
        // thakle skip (recurring kaj pore abar import hobe).
        $dueAt = ($row['due_at'] ?? '') !== ''
            ? Carbon::parse(trim((string) $row['due_at']), $this->timezone())->utc() : null;
        // V126: CSV import e buyer contact raw jeto non-Sales
        // assignee er kache (create path e mask chilo).
        $canSeeContact = in_array($assignee->role,
            [\App\Enums\StaffRole::OperationManager, \App\Enums\StaffRole::SalesManager], true);
        $mask = fn ($v) => $canSeeContact ? $v
            : \App\Support\ContactGuard::maskText($v);
        // V127: dedupe raw text diye hoto, stored masked —
        // contact thakle re-import e duplicate banto.
        $maskedTitle = $mask(trim((string) $row['title']));
        $maskedBrief = $mask(trim((string) ($row['brief'] ?? '')) ?: null);
        $duplicate = Task::query()
            ->where('assigned_by', $actor->id)
            ->where('assigned_to', $assignee->id)
            ->where('title', $maskedTitle)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->get()
            ->contains(fn ($t) => ($t->brief ?? null) === $maskedBrief
                && $t->due_at?->toDateTimeString() === $dueAt?->toDateTimeString());
        if ($duplicate) {
            return 'skipped';
        }
        Task::create([
            'title' => $maskedTitle,
            'brief' => $maskedBrief,
            'assigned_to' => $assignee->id,
            'assigned_by' => $actor->id,
            'status' => 'new',
            'priority' => ($row['priority'] ?? '') !== '' ? trim((string) $row['priority']) : 'normal',
            'due_at' => $dueAt,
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
        $existing = AttendanceSession::query()
            ->where('user_id', $user->id)->whereDate('work_date', $date)->first();
        // V115: blank cell mane keep (employee import er moto) —
        // age sudhu status correction row asol check-in/out,
        // worked/break/overtime muche dito.
        // V116: ek side time dileo worked/break/overtime muche
        // jeto. Effective time (notun ?? purono) diye worked;
        // ek side hole purono break bad, break/overtime thake.
        // Dui side-i notun holei break/overtime zero (V110).
        $hasTimes = $checkIn !== null || $checkOut !== null;
        $bothTimes = $checkIn !== null && $checkOut !== null;
        $effectiveIn = $checkIn ?? $existing?->check_in_at;
        $effectiveOut = $checkOut ?? $existing?->check_out_at;
        $existingBreak = (int) ($existing?->break_minutes ?? 0);
        // V136: open break thakle import check-out e sudhu
        // ended_at bosto, minutes 0 theke worked/overtime e
        // break er somoy jog hoto. Overlap minute kata hobe.
        $openBreaks = ($existing && $effectiveOut)
            ? \App\Models\AttendanceBreak::query()
                ->where('attendance_session_id', $existing->id)
                ->whereNull('ended_at')->get()
            : collect();
        $openBreakMinutes = 0;
        foreach ($openBreaks as $break) {
            if (! $break->started_at) {
                continue;
            }
            $start = $effectiveIn
                ? $break->started_at->max($effectiveIn->copy()->utc())
                : $break->started_at;
            $end = $effectiveOut->copy()->utc();
            if ($end->gt($start)) {
                $openBreakMinutes += (int) $start->diffInMinutes($end);
            }
        }
        $breakTotal = ($bothTimes ? 0 : $existingBreak) + $openBreakMinutes;
        $worked = ($effectiveIn && $effectiveOut && $effectiveOut->gt($effectiveIn))
            ? max(0, (int) $effectiveIn->diffInMinutes($effectiveOut)
                - $breakTotal)
            : 0;
        // V110: overwrite e purono late/break/overtime
        // theke jeto, notun time er sathe milto na.
        // V116: check-in na bodlale late o thakbe.
        // V117: import e late sobsomoy 0 chilo — 11tay
        // check-in o late hoto na, payroll/report miss.
        // V118: effective check-in thekei late (ek side
        // bodlaleo stale late thakbe na), status blank ba
        // present/late hole late diye derive (leave/absent
        // explicit thakle setai), overtime recalculate er
        // ek-i formula — age bothTimes e 0, ek side e stale.
        $attendance = app(AttendanceService::class);
        $lateMinutes = $effectiveIn
            ? $attendance->lateMinutes($effectiveIn->copy()->utc())
            : (int) ($existing?->late_minutes ?? 0);
        $rowStatus = trim((string) ($row['status'] ?? ''));
        $status = $rowStatus !== '' ? $rowStatus
            : ($existing?->status ?? 'present');
        if ($effectiveIn && in_array($status, ['present', 'late'], true)) {
            $status = $lateMinutes > 0 ? 'late' : 'present';
        }
        $data = [
            'user_id' => $user->id,
            'work_date' => $date,
            'check_in_at' => $checkIn?->copy()->utc() ?? $existing?->check_in_at,
            'check_out_at' => $checkOut?->copy()->utc() ?? $existing?->check_out_at,
            'status' => $status,
            'worked_minutes' => $hasTimes ? $worked : (int) ($existing?->worked_minutes ?? 0),
            'late_minutes' => $lateMinutes,
            'break_minutes' => $hasTimes ? $breakTotal : $existingBreak,
            'overtime_minutes' => $hasTimes
                ? $attendance->overtimeMinutes($user->id, $date, $worked,
                    $effectiveOut?->copy()->utc())
                : (int) ($existing?->overtime_minutes ?? 0),
            'note' => $existing?->note ?: 'Imported from CSV',
        ];

        if ($existing) {
            $existing->forceFill($data)->save();
            // V134: import check-out bosale open break orphan
            // thakto — closed day te on-break, end o hoto na.
            if ($existing->check_out_at) {
                foreach ($openBreaks as $break) {
                    $end = $break->started_at
                        && $existing->check_out_at->lt($break->started_at)
                        ? $break->started_at->copy()
                        : $existing->check_out_at;
                    $break->forceFill([
                        'ended_at' => $end,
                        'minutes' => $break->started_at
                            ? max(0, (int) $break->started_at->diffInMinutes($end))
                            : 0,
                    ])->save();
                }
            }

            return 'updated';
        }
        AttendanceSession::create($data);

        return 'created';
    }

    protected function userByEmail(string $email): ?User
    {
        try {
            // V137: stored email boro hater hole lowercased
            // lookup miss korto — dry-run bhul bolto.
            return User::query()
                ->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])
                ->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** employee_code is unique; another person's code must fail dry run. */
    protected function employeeCodeTaken(string $code, string $email): bool
    {
        try {
            // V137: case variant (DM-01 vs dm-01) ar soft-
            // deleted loker code dry-run e dhora porto na,
            // confirm e unique crash korto.
            $owner = User::withTrashed()
                ->whereRaw('LOWER(employee_code) = ?', [strtolower(trim($code))])
                ->first(['email']);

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

    /** @return array{0: Carbon, 1: Carbon, 2: bool} */
    protected function range(?string $from, ?string $to): array
    {
        $clamped = false;
        $tz = $this->timezone();
        $fromAt = $from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)
            ? Carbon::parse($from, $tz)->startOfDay()
            : Carbon::now($tz)->startOfMonth();
        $toAt = $to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)
            ? Carbon::parse($to, $tz)->endOfDay()
            : Carbon::now($tz)->endOfMonth();

        // V126: ek bound future/past hole ulta range e faka
        // CSV asto ("no data" mone hoto). Bound swap + marker.
        if ($fromAt->gt($toAt)) {
            [$fromAt, $toAt] = [$toAt->copy()->startOfDay(), $fromAt->copy()->endOfDay()];
            $clamped = true;
        }
        // V117: 2000-9999 range e payslip export 96k month
        // array banaito. Range 366 din e simito, year sane.
        if ($fromAt->year < 2000) {
            $fromAt = Carbon::parse('2000-01-01', $tz)->startOfDay();
            $clamped = true;
        }
        if ($toAt->year > 2037) {
            $toAt = Carbon::parse('2037-12-31', $tz)->endOfDay();
            $clamped = true;
        }
        if ($fromAt->diffInDays($toAt) > 366) {
            $fromAt = $toAt->copy()->subDays(366)->startOfDay();
            $clamped = true;
        }

        return [$fromAt, $toAt, $clamped];
    }

    protected function rows(string $table, array $headers, callable $fn): array
    {
        try {
            if (! Schema::hasTable($table)) {
                return [$headers, []];
            }

            $rows = $fn();
            // V110: 5000 cap chupchap chilo — file complete
            // mone hoto. 5001 ana hoy, beshi hole marker row.
            if (count($rows) > 5000) {
                $rows = array_slice($rows, 0, 5000);
                $rows[] = array_pad(
                    ['# TRUNCATED: more than 5000 rows. Narrow the date range and export again.'],
                    count($headers), '');
            }

            return [$headers, $rows];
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

            return $q->limit(5001)->get()->map(fn ($s) => [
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

            return $q->limit(5001)->get()->map(fn ($t) => [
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
            } else {
                // V121: manager export e sobar draft update er
                // lekha beriye jeto — team list e draft text
                // hide (V120), CSV diyeo dekha jabe na. Nijer
                // export e nijer draft thakbe.
                $q->where('status', '!=', 'draft');
            }

            return $q->limit(5001)->get()->map(fn ($u) => [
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
            ->orderBy('id')->limit(5001)->get()
            ->map(fn ($p) => [$p->id, $p->type, $p->direction, $p->party_name, $p->amount,
                $p->currency, $p->method, $p->reference, $p->status,
                $p->due_at?->format('Y-m-d'),
                // V110: paid_at UTC beroto, dashboard Dhaka —
                // moddho-rater payment ager din dekhaito.
                $p->paid_at?->setTimezone($this->timezone())->format('Y-m-d H:i'),
                $p->note])->all());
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
                // V106: nijer CSV te draft payslip o beriye jeto —
                // page e V103 hide kora draft export diye dekha jeto.
                // Page er niyom ei: approved/released/held sudhu.
                $q->where('user_id', $own)
                    ->whereIn('status', ['approved', 'released', 'held']);
            }

            return $q->limit(5001)->get()->map(fn ($s) => [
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
            ->orderByDesc('id')->limit(5001)->get()
            ->map(fn ($a) => [$a->id,
                $a->created_at?->setTimezone($this->timezone())->format('Y-m-d H:i:s'),
                $a->actor?->name, $a->actor?->email, $a->action,
                $a->subject_type, $a->subject_id, $a->reason, $a->ip])->all());
    }
}
