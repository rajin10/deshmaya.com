<?php

namespace App\Http\Controllers;

use App\Enums\StaffRole;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\ExportImportService;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Step 9 endpoints: CSV export/import, employee + dashboard-option
 * control, SOP template create. OM control enforced here + service.
 */
class ReportExportController extends Controller
{
    public function export(Request $request, string $type, ExportImportService $service): StreamedResponse|JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            // V89: ulta range (from > to) silently faka CSV dito —
            // mone hoto data nai. Ekhon clear error.
            'to' => ['nullable', 'date_format:Y-m-d',
                function ($attribute, $value, $fail) use ($request) {
                    $from = $request->input('from');
                    if (is_string($from) && $from !== '' && $value < $from) {
                        $fail('End date must be on or after the start date.');
                    }
                }],
        ]);

        try {
            [$headers, $rows] = $service->dataset($request->user(), $type, $v['from'] ?? null, $v['to'] ?? null);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 403);
        }

        $service->auditExport($request->user(), $type, count($rows));
        $filename = 'desh-maya-'.$type.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            // V79: UTF-8 BOM, na hole Windows Excel Bangla naam/note
            // garbled dekhay (charset header Excel pore na).
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, array_map(
                    fn ($value) => ExportImportService::csvSafe($value), $row));
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function template(Request $request, string $type, ExportImportService $service): StreamedResponse|JsonResponse|RedirectResponse
    {
        if (! $service->isManager($request->user())) {
            return $this->fail($request, 'Import templates are Operation Manager only.', 403);
        }
        if (! in_array($type, ExportImportService::IMPORT_TYPES, true)) {
            return $this->fail($request, 'Unknown import type.', 404);
        }

        return response()->streamDownload(function () use ($service, $type) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // V79: Excel e Bangla thik dekhabe
            fputcsv($out, $service->templateHeaders($type));
            fputcsv($out, $service->templateExample($type));
            fclose($out);
        }, 'desh-maya-import-'.$type.'-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Dry-run (default) or confirm=1 apply. Same file is re-uploaded. */
    public function import(Request $request, string $type, ExportImportService $service): JsonResponse|RedirectResponse
    {
        $v = $request->validate([
            'file' => ['required', 'file', 'max:2048'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        try {
            $rows = $this->parseCsv($request->file('file')->getRealPath(), $service->templateHeaders($type));
            $confirm = (bool) ($v['confirm'] ?? false);
            // OM84: confirm is blocked unless the same file (sha256)
            // passed a dry run in this session first.
            $fileHash = hash_file('sha256', $request->file('file')->getRealPath());
            $dryKey = 'import_dry_run.'.$type;
            if ($confirm && $request->session()->get($dryKey) !== $fileHash) {
                return $this->fail($request, 'Dry run first with the same file, then confirm import.');
            }
            $result = $confirm
                ? $service->importConfirm($request->user(), $type, $rows)
                : $service->importDryRun($request->user(), $type, $rows);
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 403);
        }

        if ($confirm) {
            $request->session()->forget($dryKey);
        } else {
            $request->session()->put($dryKey, $fileHash);
        }
        $message = $confirm
            ? "Import done: {$result['created']} created, {$result['updated']} updated, {$result['skipped']} skipped."
            : "Dry run: {$result['ok']} row(s) ready, ".count($result['errors']).' error(s). Nothing was written.';

        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true, 'message' => $message], $result));
        }

        return back()->with('import_status', $message)
            ->with('import_errors', $result['errors'] ?? [])
            ->with('import_notes', $result['notes'] ?? []);
    }

    /** OM edits an employee: role, designation, code, phone, active. */
    public function updateEmployee(Request $request, User $user): JsonResponse|RedirectResponse
    {
        if (! $this->isManager($request->user())) {
            return $this->fail($request, 'Employee control is Operation Manager only.', 403);
        }
        $v = $request->validate([
            'role' => ['nullable', 'in:'.implode(',', array_column(StaffRole::cases(), 'value'))],
            'designation' => ['nullable', 'string', 'max:120'],
            // V96: employee_code DB te unique, kintu validation e chilo
            // na — duplicate code dile clear error er bodle 500 crash.
            'employee_code' => ['nullable', 'string', 'max:40',
                Rule::unique('users', 'employee_code')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:40'],
            'is_active' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'password' => ['nullable', 'string', 'max:1024'],
        ]);
        // OM78: role change needs OM password + reason (audit below).
        $roleChange = ! empty($v['role']) && $v['role'] !== $user->role?->value;
        if ($roleChange) {
            if (empty($v['reason'])) {
                return $this->fail($request, 'Role change needs a reason.');
            }
            if (empty($v['password']) || ! Hash::check($v['password'], (string) $request->user()->password)) {
                return $this->fail($request, 'Role change needs your password.');
            }
        }

        $before = $user->only(['role', 'designation', 'employee_code', 'phone', 'is_active']);
        $before['role'] = $user->role?->value;
        $data = array_filter($v, fn ($value, $key) => ! in_array($key, ['reason', 'password'], true) && $value !== null, ARRAY_FILTER_USE_BOTH);
        if (isset($data['role'])) {
            $data['role'] = StaffRole::from($data['role']);
        }
        // V97: is_active empty/null pathale (bool) null = false
        // hoye employee deactivate hoye jeto. Null mane no change;
        // value thakle bool baniye nao ('0' string o false).
        if (array_key_exists('is_active', $v) && $v['is_active'] !== null) {
            $data['is_active'] = (bool) $v['is_active'];
        }
        // Never let OM deactivate themselves into a lock-out.
        if ($user->id === $request->user()->id && ($data['is_active'] ?? true) === false) {
            return $this->fail($request, 'You cannot deactivate your own account.');
        }
        // V98: non-admin OM owner/admin account deactivate kore
        // recovery lock-out korte parto (V97 last-OM check admin
        // target ke chere dito). Admin deactivate sudhu admin.
        if ($user->is_admin && ! $request->user()->is_admin
            && ($data['is_active'] ?? true) === false) {
            return $this->fail($request, 'Only an admin can deactivate an admin account.');
        }
        // V97: sesh active OM ke demote/deactivate korle dashboard
        // e ar OM thakto na (self-demote o hoto).
        $losesManager = $user->role === StaffRole::OperationManager
            && ! $user->is_admin
            && (($roleChange && ($data['role'] ?? null) !== StaffRole::OperationManager)
                || ($data['is_active'] ?? true) === false);
        if ($losesManager) {
            $others = User::query()->whereKeyNot($user->id)
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->where(fn ($q) => $q->where('role', StaffRole::OperationManager->value)
                    ->orWhere('is_admin', true))
                ->exists();
            if (! $others) {
                return $this->fail($request, 'Last Operation Manager cannot be removed. Add another OM first.');
            }
        }

        $user->forceFill($data)->save();
        $after = $user->fresh()->only(['designation', 'employee_code', 'phone', 'is_active']);
        $after['role'] = $user->fresh()->role?->value;
        Audit::log($roleChange ? 'employee.role_changed' : 'employee.updated', $user, $before, $after, $v['reason'] ?? null, $request->user());

        return $this->ok($request, 'Employee updated.', ['user_id' => $user->id]);
    }

    /** OM creates a dashboard account for a selected staff role. */
    public function storeEmployee(Request $request): JsonResponse|RedirectResponse
    {
        if (! $this->isManager($request->user())) {
            return $this->fail($request, 'Employee control is Operation Manager only.', 403);
        }

        $v = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', 'in:'.implode(',', array_column(StaffRole::cases(), 'value'))],
            'password' => ['required', 'string', 'min:12', 'max:1024', 'confirmed'],
            'designation' => ['nullable', 'string', 'max:120'],
            'employee_code' => ['nullable', 'string', 'max:40', Rule::unique('users', 'employee_code')],
            'phone' => ['nullable', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:500'],
            'current_password' => ['nullable', 'string', 'max:1024'],
        ]);

        $creatingManager = $v['role'] === StaffRole::OperationManager->value;
        if ($creatingManager && empty($v['reason'])) {
            return $this->fail($request, 'Creating an Operation Manager needs a reason.');
        }
        if ($creatingManager && (empty($v['current_password'])
            || ! Hash::check($v['current_password'], (string) $request->user()->password))) {
            return $this->fail($request, 'Creating an Operation Manager needs your password.');
        }

        $user = User::create([
            'name' => $v['name'],
            'email' => $v['email'],
            'password' => $v['password'],
            'role' => StaffRole::from($v['role']),
            'designation' => $v['designation'] ?? null,
            'employee_code' => $v['employee_code'] ?? null,
            'phone' => $v['phone'] ?? null,
            'is_active' => true,
        ]);

        Audit::log('employee.created', $user, null, [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->value,
            'designation' => $user->designation,
            'employee_code' => $user->employee_code,
            'is_active' => true,
        ], $v['reason'] ?? null, $request->user());

        return $this->ok($request, 'Employee account created.', ['user_id' => $user->id]);
    }

    /** OM removes an account while keeping the employee's business history. */
    public function deleteEmployee(Request $request, User $user): JsonResponse|RedirectResponse
    {
        if (! $this->isManager($request->user())) {
            return $this->fail($request, 'Employee control is Operation Manager only.', 403);
        }

        $v = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'password' => ['required', 'string', 'max:1024'],
            'confirmation' => ['accepted'],
        ]);

        if ($user->id === $request->user()->id) {
            return $this->fail($request, 'You cannot delete your own account.');
        }
        if ($user->is_admin && ! $request->user()->is_admin) {
            return $this->fail($request, 'Only an admin can delete an admin account.');
        }
        if (! Hash::check($v['password'], (string) $request->user()->password)) {
            return $this->fail($request, 'Deleting an account needs your password.');
        }

        if ($user->isOperationManager()) {
            $anotherManagerExists = User::query()->whereKeyNot($user->id)
                ->where(fn ($query) => $query->where('is_active', true)->orWhereNull('is_active'))
                ->where(fn ($query) => $query->where('role', StaffRole::OperationManager->value)
                    ->orWhere('is_admin', true))
                ->exists();

            if (! $anotherManagerExists) {
                return $this->fail($request, 'Last Operation Manager cannot be removed. Add another OM first.');
            }
        }

        $before = [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->value,
            'is_active' => $user->is_active,
        ];
        Password::broker()->deleteToken($user);
        DB::transaction(function () use ($user): void {
            $user->forceFill([
                'email' => 'deleted-user-'.$user->id.'@deleted.invalid',
                'password' => Str::random(64),
                'remember_token' => null,
                'is_active' => false,
            ])->save();
            $user->delete();
        });
        Audit::log('employee.deleted', $user, $before, ['deleted_at' => $user->deleted_at?->toISOString()],
            $v['reason'], $request->user());

        return $this->ok($request, 'Employee account deleted. Business history has been kept.', ['user_id' => $user->id]);
    }

    /** OM sets per-user sidebar visibility (dashboard_options.sidebar). */
    public function updateDashboardOptions(Request $request, User $user): JsonResponse|RedirectResponse
    {
        if (! $this->isManager($request->user())) {
            return $this->fail($request, 'Dashboard options control is Operation Manager only.', 403);
        }
        $v = $request->validate([
            'sidebar' => ['nullable', 'array', 'max:20'],
            'sidebar.*' => ['nullable', 'array', 'max:50'],
            'sidebar.*.*' => ['string', 'max:60'],
            'reset' => ['nullable', 'boolean'],
        ]);

        // V96: sidebar field na pathale (stale/partial form) sob group
        // hidden hoye jeto. Absent mane no change; hide korte hole
        // empty group pathate hobe, reset alada button.
        if (empty($v['reset']) && ! array_key_exists('sidebar', $v)) {
            return $this->fail($request, 'No sidebar change sent. Nothing changed.');
        }

        $options = $user->dashboard_options ?? [];
        $before = $options['sidebar'] ?? null;

        if (! empty($v['reset'])) {
            unset($options['sidebar']);
        } else {
            $allowed = config('dashboard.sidebar', []);
            $sidebar = [];
            foreach ($allowed as $group => $definition) {
                $validItems = array_keys($definition['items'] ?? []);
                $submitted = (array) (($v['sidebar'] ?? [])[$group] ?? []);
                // Empty array = group fully hidden (not role default).
                $sidebar[$group] = array_values(array_intersect($submitted, $validItems));
                if ($group === 'command') {
                    // Overview + Action Centre can never be hidden.
                    $sidebar[$group] = array_values(array_unique(
                        array_merge(['overview', 'action_centre'], $sidebar[$group])));
                }
            }
            $options['sidebar'] = $sidebar;
        }

        $user->forceFill(['dashboard_options' => $options])->save();
        Audit::log('dashboard_options.updated', $user,
            ['sidebar' => $before], ['sidebar' => $options['sidebar'] ?? null],
            null, $request->user());

        return $this->ok($request, 'Dashboard options saved for '.$user->name.'.', ['user_id' => $user->id]);
    }

    /** OM creates an SOP / task template with checklist + asset notes. */
    public function storeTemplate(Request $request): JsonResponse|RedirectResponse
    {
        if (! $this->isManager($request->user())) {
            return $this->fail($request, 'SOP templates are Operation Manager only.', 403);
        }
        $v = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'role' => ['nullable', 'in:'.implode(',', array_column(StaffRole::cases(), 'value'))],
            'brief' => ['nullable', 'string', 'max:5000'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'assets' => ['nullable', 'string', 'max:5000'],
        ]);

        $lines = fn (?string $text) => array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', (string) $text) ?: [])));

        $template = TaskTemplate::create([
            'name' => $v['name'],
            'role' => $v['role'] ?? null,
            'brief' => $v['brief'] ?? null,
            'checklist' => $lines($v['checklist'] ?? null),
            'assets' => $lines($v['assets'] ?? null),
            'is_active' => true,
        ]);
        Audit::log('sop_template.created', $template, null,
            ['name' => $template->name, 'role' => $template->role], null, $request->user());

        return $this->ok($request, 'SOP template created.', ['template_id' => $template->id]);
    }

    protected function isManager(User $user): bool
    {
        return $user->isOperationManager() || (bool) $user->is_admin;
    }

    /**
     * Parse an uploaded CSV into assoc rows keyed by lowercase header.
     * Unknown columns are kept (so a password column is caught), blank
     * rows skipped, hard cap 1000 rows.
     */
    protected function parseCsv(string $path, array $expectedHeaders): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new \DomainException('Could not read the uploaded file.');
        }
        $headers = fgetcsv($handle);
        if (! $headers) {
            fclose($handle);
            throw new \DomainException('CSV file is empty.');
        }
        // V79: Excel/Sheets theke save kora CSV te UTF-8 BOM thake;
        // trim seta soray na, tai prothom header "\xEF\xBB\xBFname"
        // hoye "Missing column(s): name" error asto. BOM bad dao.
        if (isset($headers[0]) && str_starts_with((string) $headers[0], "\xEF\xBB\xBF")) {
            $headers[0] = substr((string) $headers[0], 3);
        }
        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), $headers);
        $missing = array_diff($expectedHeaders, $headers);
        if ($missing) {
            fclose($handle);
            throw new \DomainException('Missing column(s): '.implode(', ', $missing)
                .'. Download the template and keep its header row.');
        }

        $rows = [];
        while (($line = fgetcsv($handle)) !== false) {
            if ($line === [null] || implode('', array_map(fn ($c) => trim((string) $c), $line)) === '') {
                continue;
            }
            // V97: 1000 row er porer gula chupchap bad jeto —
            // dry-run "ready" bolto, data hariye jeto.
            if (count($rows) >= 1000) {
                fclose($handle);
                throw new \DomainException('CSV has more than 1000 rows. Split the file and import again.');
            }
            $row = [];
            foreach ($headers as $i => $header) {
                // V97: whitespace cell (" ") validation e trim hoye
                // pass korto, import e midnight check-in / faka
                // status / role crash hoto. Ekbare trim.
                $row[$header] = trim((string) ($line[$i] ?? ''));
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    protected function ok(Request $request, string $message, array $data = []): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(array_merge(['ok' => true, 'message' => $message], $data));
        }

        return back()->with('control_status', $message);
    }

    protected function fail(Request $request, string $message, int $status = 422): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->isMethod('GET')) {
            return response()->json(['ok' => false, 'message' => $message], $status);
        }

        return back()->withInput()->with('control_error', $message);
    }
}
