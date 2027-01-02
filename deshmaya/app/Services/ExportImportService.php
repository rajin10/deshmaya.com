<?php

namespace App\Services;

use App\Enums\StaffRole;
use App\Models\AttendanceSession;
use App\Models\AuditLog;
use App\Models\DailyUpdate;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Task;
use App\Models\User;
use App\Support\Audit;
use App\Support\ContactGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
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
        // V151: role-sorano (null/invalid) user session thakle
        // direct GET e nijer payslip/task/attendance export
        // korte parto — panel bondho holeo export khola chilo.
        if ($actor->staffRole() === null && ! $actor->is_admin) {
            throw new \DomainException(
                'Export is for active staff only. Ask OM.');
        }
        $manager = $this->isManager($actor);
        if ($type === 'audit_log' && ! $manager) {
            throw new \DomainException('Audit log export is Operation Manager only.');
        }
        if ($type === 'payments' && ! $manager && $actor->staffRole() !== StaffRole::Accounts) {
            throw new \DomainException('Payment export is Operation Manager / Accounts only.');
        }

        [$fromAt, $toAt, $clamped] = $this->range($from, $to);
        $own = $manager ? null : $actor->id;

        [$headers, $rows] = match ($type) {
            'attendance' => $this->attendanceRows($fromAt, $toAt, $own),
            'tasks' => $this->taskRows($fromAt, $toAt, $own, $actor),
            'daily_updates' => $this->updateRows($fromAt, $toAt, $own, $actor->id),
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
        $seenTasks = [];

        foreach ($rows as $i => $row) {
            $rowErrors = $this->validateImportRow($type, $row, $seenCodes,
                $seenEmails, $seenAttendance, $seenTasks);
            if ($rowErrors) {
                foreach ($rowErrors as $error) {
                    $errors[] = 'Row '.($row['_line'] ?? $i + 2).': '.$error; // V156 asol line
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
        $seenTasks = [];

        foreach ($rows as $i => $row) {
            $rowErrors = $this->validateImportRow($type, $row, $seenCodes,
                $seenEmails, $seenAttendance, $seenTasks);
            if ($rowErrors) {
                $result['skipped']++;
                foreach ($rowErrors as $error) {
                    $result['errors'][] = 'Row '.($row['_line'] ?? $i + 2).': '.$error; // V156
                }
                continue;
            }

            try {
                $outcome = match ($type) {
                    'employees' => $this->importEmployee($actor, $row, $result),
                    'tasks' => $this->importTask($actor, $row),
                    'attendance' => $this->importAttendance($row),
                };
                $result[$outcome]++;
            } catch (\Throwable $e) {
                report($e);
                $result['skipped']++;
                // V114: raw SQL error OM ke dekhano hoto.
                // V162: domain karon (released payroll) OM
                // ke bolo, generic diye lukano na.
                $result['errors'][] = 'Row '.($row['_line'] ?? $i + 2).': '
                    .($e instanceof \DomainException
                        ? $e->getMessage()
                        : 'could not save this row. Check duplicate email/code or date, then try again.');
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
    protected function validateImportRow(string $type, array $row, array &$seenCodes = [], array &$seenEmails = [], array &$seenAttendance = [], array &$seenTasks = []): array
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
            // V157: profile/create er name guard import e chilo
            // na — '---'/1-char/newline name import hoye employee
            // nijer profile-i save korte parto na.
            if ($get('name') !== ''
                && (mb_strlen($get('name')) < 2
                    || ! preg_match('/[\p{L}\p{N}]/u', $get('name'))
                    || preg_match('/[\r\n\x00-\x1F\x7F]/u', $get('name')))) {
                $errors[] = 'name must be at least 2 characters with a letter or number, on one line.';
            }
            // V157: invisible-only designation/code blank identity
            // banato, fallback label o atke jeto.
            foreach (['designation', 'employee_code'] as $field) {
                if ($get($field) !== ''
                    && \App\Support\TextGuard::invisibleOnly($get($field))) {
                    $errors[] = $field.' cannot be blank-looking.';
                }
            }
            // Name/designation sob dashboard e dekha jay —
            // CSV diye phone/email bosale hidden phone bypass.
            if (\App\Support\ContactGuard::contains($get('name'))) {
                $errors[] = 'name cannot be a phone number or email.';
            }
            if (\App\Support\ContactGuard::contains($get('designation'))) {
                $errors[] = 'designation cannot be a phone number or email.';
            }
            // V145: name+designation e bhag kora contact import
            // hoye sob dashboard e jora lege dekhaito.
            // V156: employee_code check-i chilo na; faka
            // designation/code mane existing ta thakbe —
            // effective triple diyei split check.
            if (\App\Support\ContactGuard::contains(
                    $get('employee_code'))) {
                $errors[] = 'employee_code cannot be a phone number or email.';
            }
            $existingEmp = filter_var($get('email'),
                    FILTER_VALIDATE_EMAIL)
                ? $this->userByEmail($get('email')) : null;
            if (\App\Support\ContactGuard::splitContains([
                $get('name'),
                $get('designation') !== '' ? $get('designation')
                    : $existingEmp?->designation,
                $get('employee_code') !== '' ? $get('employee_code')
                    : $existingEmp?->employee_code,
            ])) {
                $errors[] = 'name/designation cannot hold a phone number or email.';
            }
            if (! filter_var($get('email'), FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'valid email is required.';
            }
            // V152: template example row phone bodle import
            // korle "Example Person" account banto.
            if (strtolower($get('email')) === 'person@example.com'
                || strtolower($get('name')) === 'example person') {
                $errors[] = 'email looks like the template example — put the real employee email.';
            }
            // V152: soft-deleted user er email e dry-run ok
            // bolto, confirm e unique-email e generic skip.
            if (filter_var($get('email'), FILTER_VALIDATE_EMAIL)
                && ! $this->userByEmail($get('email'))
                && User::withTrashed()
                    ->whereRaw('LOWER(email) = ?',
                        [strtolower($get('email'))])
                    ->whereNotNull('deleted_at')->exists()) {
                $errors[] = 'email belongs to a deleted employee — restore that account or use another email.';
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
            // V157: Bangla-digit phone profile e cholleo import
            // reject korto — normalize korei check.
            $importPhone = \App\Support\ContactGuard::normalize($get('phone'));
            if ($get('phone') !== ''
                && (mb_strlen($importPhone) > 20
                    || ! preg_match('/^\+?\(?(?:[0-9][\s\-()]*){5,14}[0-9]$/', $importPhone))) {
                $errors[] = 'phone must be a real phone number (max 20 characters).';
            }
            $code = $get('employee_code');
            if ($code !== '') {
                // V210: 'DM-211;'/'DM-211' ek-i code, email
                // trailing-dot variant o ek-i manush.
                $email = \App\Support\TextGuard::emailKey($get('email'));
                $key = \App\Support\TextGuard::codeKey($code);
                if (isset($seenCodes[$key]) && $seenCodes[$key] !== $email) {
                    $errors[] = 'employee_code '.$code.' is used for two people in this file.';
                } elseif ($this->employeeCodeTaken($code, $email)) {
                    $errors[] = 'employee_code '.$code.' already belongs to another employee.';
                }
            }
            // Ek file e ek email duibar thakle dry run "2 ok"
            // bolto, confirm e porer row ager ta overwrite
            // kore dito — prothom row er data hariye jeto.
            if (filter_var($get('email'), FILTER_VALIDATE_EMAIL)) {
                $emailKey = \App\Support\TextGuard::emailKey($get('email'));
                if (isset($seenEmails[$emailKey])) {
                    $errors[] = 'email '.$get('email')
                        .' is used twice in this file. Keep one row per person.';
                }
            }
            // V156: claim sob check er pore — duplicate-email
            // row code claim kore porer bhalo row atke dito.
            if ($errors === []) {
                if ($code !== '') {
                    $seenCodes[\App\Support\TextGuard::codeKey($code)] =
                        \App\Support\TextGuard::emailKey($get('email'));
                }
                if (filter_var($get('email'),
                        FILTER_VALIDATE_EMAIL)) {
                    $seenEmails[\App\Support\TextGuard::emailKey($get('email'))] = true;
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
            $assignee = null;
            if (! filter_var($get('assignee_email'), FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'valid assignee_email is required.';
            } elseif (! ($assignee = $this->userByEmail($get('assignee_email')))) {
                $errors[] = 'assignee not found for email '.$get('assignee_email').'.';
            } elseif ($assignee->is_active === false
                || (! $assignee->is_admin
                    && ($assignee->staffRole() === null
                        || $assignee->staffRole() === StaffRole::Viewer))) {
                // V110: UI assign e inactive/no-role badha chilo,
                // CSV import e chilo na — kaj hariye jeto.
                // V144: Viewer read-only, takeo task na.
                $errors[] = 'assignee '.$get('assignee_email').' is not active staff.';
            }
            // V119: "next Friday" / "+3 days" pass korto, confirm
            // onno dine hole deadline chupchap sore jeto; time
            // range o check hoto na. Strict date/time sudhu.
            if ($get('due_at') !== '') {
                $dueMatches = preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $get('due_at'), $m);
                if ($dueMatches
                    && ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    // Impossible calendar date (2026-02-31) —
                    // bollei OM bujhbe konta thik korte hobe.
                    $errors[] = 'due_at date does not exist — use a real YYYY-MM-DD date.';
                } elseif (! $dueMatches
                    // V121: year bound chilo na — 0999/2040 due
                    // TIMESTAMP column e crash / hariye jeto.
                    || (int) $m[1] < 2000 || (int) $m[1] > 2037
                    || (isset($m[4]) && $m[4] !== ''
                        && ((int) $m[4] > 23 || (int) $m[5] > 59
                            || (int) ($m[6] ?? 0) > 59))) {
                    $errors[] = 'due_at must be YYYY-MM-DD or YYYY-MM-DD HH:MM (real date, years 2000-2037, 00:00-23:59).';
                }
            }
            if ($get('priority') !== '' && ! in_array($get('priority'), Task::PRIORITIES, true)) {
                $errors[] = 'priority must be low, normal, high or urgent.';
            }
            // V145: title+brief e bhag kora contact non-Sales/OM
            // assignee raw peto (importTask maskText alada alada).
            // V158: admin assignee (role OM/Sales na holeo)
            // contact dekhte pare — mask/error hobe na.
            $canSeeContact = $assignee && ($assignee->is_admin
                || in_array($assignee->staffRole(),
                    [StaffRole::OperationManager, StaffRole::SalesManager], true));
            if ($assignee && ! $canSeeContact) {
                $taskParts = array_values(array_filter(
                    [$get('title'), $get('brief')],
                    fn ($t) => trim($t) !== ''
                        && ! \App\Support\ContactGuard::contains($t)));
                if (count($taskParts) > 1
                    && (\App\Support\ContactGuard::contains(implode('', $taskParts))
                        || \App\Support\ContactGuard::contains(implode(' ', $taskParts))
                        || \App\Support\ContactGuard::contains(implode('', array_reverse($taskParts)))
                        || \App\Support\ContactGuard::contains(implode(' ', array_reverse($taskParts))))) {
                    $errors[] = 'title/brief cannot hold a phone number or email for this assignee.';
                }
            }
            // V145: ek file e hubohu task duibar dry-run e "2 ok"
            // bolto, confirm e ekta chupchap skip hoto.
            if ($errors === [] && $assignee) {
                $mask = fn ($v) => $canSeeContact ? $v
                    : \App\Support\ContactGuard::maskText($v);
                $dueKey = '';
                if ($get('due_at') !== '') {
                    try {
                        $dueKey = \Carbon\Carbon::parse(
                            $get('due_at'), $this->timezone())
                            ->utc()->toDateTimeString();
                    } catch (\Throwable $e) {
                        $dueKey = $get('due_at');
                    }
                }
                $taskKey = strtolower($get('assignee_email')).'|'
                    .\App\Support\TextGuard::normKey($mask($get('title'))).'|'
                    .\App\Support\TextGuard::normKey($mask($get('brief') ?: null)).'|'
                    .$dueKey;
                if (isset($seenTasks[$taskKey])) {
                    $errors[] = 'task is used twice in this file. Keep one row per task.';
                } else {
                    $seenTasks[$taskKey] = true;
                }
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
            // V154: night shift (22:00 -> 06:00) check_out
            // porer din — age error dito, import-i hoto na.
            // Equal time error-i, night duration max 16 ghonta
            // (ulta typo 09:00 -> 08:00 = 23 ghonta atkabe).
            if ($get('check_in') !== '' && $get('check_out') !== ''
                && preg_match('/^\d{1,2}:\d{2}/', $get('check_in'))
                && preg_match('/^\d{1,2}:\d{2}/', $get('check_out'))) {
                $toMin = fn (string $t) => ((int) explode(':', $t)[0]) * 60
                    + (int) explode(':', $t)[1];
                $inMin = $toMin($get('check_in'));
                $outMin = $toMin($get('check_out'));
                $duration = $outMin - $inMin;
                if ($duration < 0) {
                    $duration += 1440;
                }
                if ($duration === 0
                    || ($outMin < $inMin && $duration > 960)) {
                    $errors[] = 'check_out must be after check_in (night shift max 16 hours).';
                } elseif ($outMin < $inMin
                    && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $get('date'), $dm)
                    && checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])
                    && preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $get('check_out'), $tm)
                    && (int) $tm[1] <= 23 && (int) $tm[2] <= 59) {
                    // Night check-out porer din — future hole
                    // future worked hour banto.
                    $outAt = Carbon::parse(
                        $get('date').' '.$get('check_out'),
                        $this->timezone())->addDay();
                    if ($outAt->gt(now($this->timezone()))) {
                        $errors[] = 'check_out cannot be in the future.';
                    }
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
                // V154: sudhu clock tulona te status-only row
                // purono next-day check-out (06:00) ke ulta
                // bolto. Full datetime diye tulona — purono
                // check-out er date thakbei. Row er check_out
                // in er age hole night shift, porer din.
                $parseRowTime = function (string $time) use ($get) {
                    if (! preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $time, $tm)
                        || (int) $tm[1] > 23 || (int) $tm[2] > 59
                        || (int) ($tm[3] ?? 0) > 59
                        || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $get('date'), $dm)
                        || ! checkdate((int) $dm[2], (int) $dm[3], (int) $dm[1])) {
                        return null;
                    }

                    return Carbon::parse($get('date').' '.$time,
                        $this->timezone());
                };
                $effInAt = $get('check_in') !== ''
                    ? $parseRowTime($get('check_in'))
                    : $existingSession?->check_in_at?->copy()
                        ->setTimezone($this->timezone());
                $effOutAt = $get('check_out') !== ''
                    ? $parseRowTime($get('check_out'))
                    : $existingSession?->check_out_at?->copy()
                        ->setTimezone($this->timezone());
                $nightOut = false;
                if ($effInAt && $effOutAt
                    && $get('check_out') !== ''
                    && $effOutAt->lt($effInAt)) {
                    $effOutAt->addDay();
                    $nightOut = true;
                }
                if ($effInAt && $effOutAt
                    && ! ($get('check_in') !== '' && $get('check_out') !== '')
                    && ($effOutAt->lte($effInAt)
                        || (($get('check_in') !== ''
                                || $get('check_out') !== '')
                            // Cap sudhu cross-midnight pair e;
                            // same-day lomba shift ager motoi.
                            && ($nightOut
                                || $effOutAt->toDateString() !== $get('date'))
                            && $effInAt->diffInMinutes($effOutAt) > 960))) {
                    $errors[] = 'check_in/check_out ulta hobe purono time er sathe — duita time-i pathao.';
                }
                if ($nightOut && $effOutAt
                    && $effOutAt->gt(now($this->timezone()))) {
                    $errors[] = 'check_out cannot be in the future.';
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
                // V162: released month e attendance bodlano
                // import dry-run ei error — read-only check,
                // dry-run e demote/write kichui hobe na.
                // Hubohu row (effective value same) cholbe.
                $payrollStatus = \App\Support\TextGuard::statusKey($get('status') !== ''
                    ? $get('status')
                    : (string) ($existingSession?->status ?? 'present'));
                if ($effInAt && in_array($payrollStatus,
                        ['present', 'late'], true)) {
                    $payrollStatus = app(AttendanceService::class)
                        ->lateMinutes($effInAt->copy()->utc()) > 0
                        ? 'late' : 'present';
                }
                $wouldChange = ! $existingSession
                    || $effInAt?->timestamp
                        !== $existingSession->check_in_at?->timestamp
                    || $effOutAt?->timestamp
                        !== $existingSession->check_out_at?->timestamp
                    || $payrollStatus !== \App\Support\TextGuard::statusKey(
                        (string) $existingSession->status);
                if ($wouldChange && Schema::hasTable('payroll_runs')
                    && PayrollRun::query()
                        ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." = 'released'")
                        ->get()->contains(fn ($r) =>
                            $this->canonicalMonthKey($r->month)
                                === substr($get('date'), 0, 7))) {
                    $errors[] = 'Payroll for '.substr($get('date'), 0, 7)
                        .' is already released. Use a payslip adjustment or advance instead.';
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
            $effStatus = \App\Support\TextGuard::statusKey($get('status') !== '' ? $get('status')
                : (string) (isset($existingSession) ? $existingSession?->status : ''));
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

    protected function importEmployee(User $actor, array $row, array &$result): string
    {
        $email = \App\Support\TextGuard::normKey((string) $row['email']);
        // V138: stored mixed-case email exact lookup e miss kore
        // dwitiyo account (OM role shoho) banto — userByEmail.
        $user = $this->userByEmail($email);
        $data = [
            'name' => trim((string) $row['name']),
            'role' => ($row['role'] ?? '') !== '' ? StaffRole::from(trim((string) $row['role'])) : ($user?->staffRole()),
            'employee_code' => ($row['employee_code'] ?? '') !== '' ? trim((string) $row['employee_code']) : $user?->employee_code,
            'designation' => ($row['designation'] ?? '') !== '' ? trim((string) $row['designation']) : $user?->designation,
            // V157: stored phone o ASCII canonical (profile er moto).
            'phone' => ($row['phone'] ?? '') !== ''
                ? \App\Support\ContactGuard::normalize(trim((string) $row['phone']))
                : $user?->phone,
        ];

        if ($user) {
            // V97: CSV import diye existing employee role bodle
            // jeto password/reason charai (OM78 bypass). Role
            // change Employee page thekei hobe.
            if ($data['role'] !== null && $data['role'] !== $user->staffRole()) {
                $data['role'] = $user->staffRole();
                $result['notes'][] = $email.': role not changed by import — use Employee page with password and reason.';
            }
            // V143: invalid legacy role import e muche jabe na;
            // Employee page theke thik hobe, ekhane chowa na.
            if ($user->staffRole() === null && $user->rawRoleValue() !== null) {
                unset($data['role']);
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
            // V175: admin guard chilo, kintu onno OM er identity
            // (name/code/designation/phone) non-admin OM CSV diye
            // bodle dite parto — actor-i import e ashto na.
            // Nijer row ba admin actor hole ager motoi cholbe;
            // onno OM er identity Employee page thekei bodlabe.
            if (! $user->is_admin
                && $user->staffRole() === StaffRole::OperationManager
                && ! $actor->is_admin
                && $actor->id !== $user->id) {
                $changed = $data['name'] !== $user->name
                    || $data['employee_code'] !== $user->employee_code
                    || $data['designation'] !== $user->designation
                    || $data['phone'] !== $user->phone;
                $data['name'] = $user->name;
                $data['employee_code'] = $user->employee_code;
                $data['designation'] = $user->designation;
                $data['phone'] = $user->phone;
                if ($changed) {
                    $result['notes'][] = $email.': Operation Manager details not changed by import — use Employee page.';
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
        // V158: admin assignee contact raw pabe, mask na.
        $canSeeContact = (bool) $assignee?->is_admin
            || in_array($assignee?->staffRole(),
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
        // V162: payroll lock + attendance write ek
        // transaction e — lock chere write hobe na.
        return DB::transaction(
            fn () => $this->importAttendanceLocked($row));
    }

    protected function importAttendanceLocked(array $row): string
    {
        $user = $this->userByEmail(trim((string) $row['email']));
        $date = trim((string) $row['date']);
        $tz = $this->timezone();
        $checkIn = ($row['check_in'] ?? '') !== ''
            ? Carbon::parse($date.' '.trim((string) $row['check_in']), $tz) : null;
        $checkOut = ($row['check_out'] ?? '') !== ''
            ? Carbon::parse($date.' '.trim((string) $row['check_out']), $tz) : null;
        $existing = AttendanceSession::query()
            ->where('user_id', $user->id)->whereDate('work_date', $date)
            ->lockForUpdate()->first();
        // V154: night shift check_out porer din (row er in
        // na thakle purono in diyei bujhbe).
        $inForNight = $checkIn ?? $existing?->check_in_at;
        if ($checkOut && $inForNight
            && $checkOut->copy()->utc()
                ->lt($inForNight->copy()->utc())) {
            $checkOut->addDay();
        }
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
        // V150: legacy ' Present '/' Late ' exact match e
        // derive hoto na, purono status-i theke jeto.
        if ($effectiveIn && in_array(
                \App\Support\TextGuard::statusKey((string) $status),
                ['present', 'late'], true)) {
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

        // V162: effective value bodlalei payroll lock —
        // released month block, approved demote. Hubohu
        // re-import e lock/demote na (note-only o na).
        $changed = ! $existing
            || $data['check_in_at']?->timestamp
                !== $existing->check_in_at?->timestamp
            || $data['check_out_at']?->timestamp
                !== $existing->check_out_at?->timestamp
            || \App\Support\TextGuard::statusKey((string) $data['status'])
                !== \App\Support\TextGuard::statusKey((string) $existing->status)
            || (int) $data['worked_minutes'] !== (int) $existing->worked_minutes
            || (int) $data['late_minutes'] !== (int) $existing->late_minutes
            || (int) $data['break_minutes'] !== (int) $existing->break_minutes
            || (int) $data['overtime_minutes'] !== (int) $existing->overtime_minutes
            || ($openBreaks->isNotEmpty() && $effectiveOut !== null);
        if ($changed) {
            app(ApprovalService::class)->assertPayrollOpenForDate($date);
        }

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
                ->whereRaw(\App\Support\TextGuard::sqlEmailKey('email').' = ?', [\App\Support\TextGuard::emailKey($email)])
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
                ->whereRaw(\App\Support\TextGuard::sqlCodeKey('employee_code').' = ?', [\App\Support\TextGuard::codeKey($code)])
                ->first(['email']);

            return $owner !== null && \App\Support\TextGuard::emailKey((string) $owner->email) !== \App\Support\TextGuard::emailKey($email);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** V154: PayrollService canonicalMonthKey er motoi. */
    protected function canonicalMonthKey(?string $month): ?string
    {
        // V213: PayrollService moto monthKey fold age.
        $value = \App\Support\TextGuard::monthKey($month);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})$/', $value, $m)
            && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            return $m[1].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT);
        }
        if (preg_match('/^(\d{1,2})[-\/.](\d{4})$/', $value, $m)
            && (int) $m[1] >= 1 && (int) $m[1] <= 12) {
            return $m[2].'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
        }

        return null;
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

    protected function taskRows(Carbon $from, Carbon $to, ?int $own, ?User $actor = null): array
    {
        $headers = ['id', 'title', 'assignee', 'assignee_email', 'status', 'priority',
            'due_at', 'completed_at', 'progress_percent', 'proof_url'];

        // V153: $actor use list e chilo na — task CSV chupchap khali asto.
        return $this->rows('tasks', $headers, function () use ($from, $to, $own, $actor) {
            $q = Task::query()->with('assignee:id,name,email')
                ->whereBetween('created_at', [$from->copy()->utc(), $to->copy()->utc()])
                ->orderBy('id');
            if ($own) {
                $q->where('assigned_to', $own);
            }

            // V152: non-Sales/OM assignee nijer task CSV te
            // raw buyer phone/email peto (dashboard masked
            // holeo). Actor contact dekhte na parle mask.
            $canSee = $actor && ($actor->is_admin
                || in_array($actor->staffRole(), [
                    StaffRole::OperationManager,
                    StaffRole::SalesManager], true));

            return $q->limit(5001)->get()->map(function ($t) use ($canSee) {
                $title = $canSee ? $t->title
                    : ContactGuard::maskText($t->title);
                $proof = $canSee ? $t->proof_url
                    : ContactGuard::maskText($t->proof_url);
                if (! $canSee) {
                    $split = ContactGuard::maskSplitRow(
                        ['title' => $t->title, 'proof' => $t->proof_url],
                        ['title' => $title, 'proof' => $proof]);
                    $title = $split['title'];
                    $proof = $split['proof'];
                }

                return [
                    $t->id, $title, $t->assignee?->name,
                    $t->assignee?->email, $t->status,
                    $t->priority,
                    $t->due_at?->setTimezone($this->timezone())->format('Y-m-d H:i'),
                    $t->completed_at?->setTimezone($this->timezone())->format('Y-m-d H:i'),
                    $t->progress_percent, $proof,
                ];
            })->all();
        });
    }

    protected function updateRows(Carbon $from, Carbon $to, ?int $own, ?int $actorId = null): array
    {
        $headers = ['date', 'name', 'email', 'status', 'plan', 'done', 'blockers', 'tomorrow'];

        // V156: $actorId use-list e chilo na — manager export
        // undefined variable e faka CSV asto (V152 regression).
        return $this->rows('daily_updates', $headers, function () use ($from, $to, $own, $actorId) {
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
                // V144: legacy 'Draft' exact match e leak hoto.
                // V145: null-status legacy update NULL compare e
                // manager export theke hariye jeto.
                // V152: manager er nijer draft o CSV theke
                // hariye jeto — uddesho chilo onner draft
                // hide kora, nijer ta thakbe.
                $q->where(fn ($w) => $w->whereNull('status')
                    ->orWhereRaw(\App\Support\TextGuard::sqlStatusKey('status')." != 'draft'")
                    ->when($actorId,
                        fn ($w2) => $w2->orWhere('user_id', $actorId)));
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
            // V150: padded month (' 2026-12') run CSV te asto
            // na (ReportService::payroll er motoi TRIM).
            // V154: variant month ('2026/11') o canonical key
            // diyei asbe.
            $q = Payslip::query()
                ->with(['user:id,name,email', 'run:id,month,status']);
            if ($own) {
                // V106: nijer CSV te draft payslip o beriye jeto —
                // page e V103 hide kora draft export diye dekha jeto.
                // Page er niyom ei: approved/released/held sudhu.
                // V145: legacy ' Approved ' payslip page e thakleo
                // nijer CSV te asto na.
                $q->where('user_id', $own)
                    ->whereRaw(\App\Support\TextGuard::sqlStatusKey('status')." IN ('approved', 'released', 'held')");
            }

            $slips = $q->get()->filter(fn ($s) => in_array(
                $this->canonicalMonthKey($s->run?->month),
                $months, true))->values();
            // V155: twin run e ek-i month er payslip CSV te
            // duibar asto, total double hoto. Month proti
            // ekta run-i: released > approved > draft
            // (ReportService::payroll er motoi).
            $rank = ['released' => 3, 'approved' => 2, 'draft' => 1];
            $chosen = [];
            foreach ($slips as $slip) {
                $month = $this->canonicalMonthKey($slip->run?->month);
                $score = $rank[\App\Support\TextGuard::statusKey(
                    (string) $slip->run?->status)] ?? 0;
                if (! isset($chosen[$month]) || $score > $chosen[$month][0]) {
                    $chosen[$month] = [$score, (int) $slip->payroll_run_id];
                }
            }

            return $slips->filter(fn ($s) => (int) $s->payroll_run_id
                    === $chosen[$this->canonicalMonthKey($s->run?->month)][1])
                ->take(5001)->values()->map(fn ($s) => [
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
