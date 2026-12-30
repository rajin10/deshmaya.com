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
            // V115: hash age claim koro — duita tab/double click
            // ekshathe confirm korle duitai hash check pass kore
            // task row duibar banto. Claim fail hole dry-run abar.
            if ($confirm) {
                $claimed = $request->session()->pull($dryKey);
                if ($claimed !== $fileHash) {
                    return $this->fail($request, 'Dry run first with the same file, then confirm import.');
                }
            }
            try {
                $result = $confirm
                    ? $service->importConfirm($request->user(), $type, $rows)
                    : $service->importDryRun($request->user(), $type, $rows);
            } catch (\DomainException $e) {
                if ($confirm) {
                    $request->session()->put($dryKey, $fileHash);
                }
                throw $e;
            }
        } catch (\DomainException $e) {
            return $this->fail($request, $e->getMessage(), 403);
        }

        if (! $confirm) {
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
        // V139: create/profile e Bangla-digit phone ASCII hoy,
        // edit e hoto na — OM edit e phone reject hoto.
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => \App\Support\ContactGuard::normalize(
                trim($request->input('phone')))]);
        }
        $v = $request->validate([
            'role' => ['nullable', 'in:'.implode(',', array_column(StaffRole::cases(), 'value'))],
            'designation' => ['nullable', 'string', 'max:120',
                \App\Support\TextGuard::visible()],
            // V96: employee_code DB te unique, kintu validation e chilo
            // na — duplicate code dile clear error er bodle 500 crash.
            'employee_code' => ['nullable', 'string', 'max:40',
                \App\Support\TextGuard::visible(),
                Rule::unique('users', 'employee_code')->ignore($user->id)],
            // Profile er phone rule-i: OM lomba/ajgubi phone
            // bosale employee pore nijer profile save korte
            // parto na (profile max:20 + digit regex).
            // V122: profile regex hubehu — seshe digit lagbei.
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?\(?(?:[0-9][\s\-()]*){5,14}[0-9]$/'],
            'is_active' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'password' => ['nullable', 'string', 'max:1024'],
        ]);
        // Designation sob dashboard e dekha jay — phone/email
        // bosale hidden phone field bypass kore raw beroto
        // (profile name er V126 guard er motoi).
        if (\App\Support\ContactGuard::contains($v['designation'] ?? null)) {
            return $this->fail($request,
                'Designation cannot be a phone number or email.');
        }
        // OM78: role change needs OM password + reason (audit below).
        $roleChange = ! empty($v['role']) && $v['role'] !== $user->role?->value;
        if ($roleChange) {
            // V127: ZWSP-only reason audit e faka thakto.
            if (empty($v['reason'])
                || \App\Support\TextGuard::invisibleOnly($v['reason'])) {
                return $this->fail($request, 'Role change needs a reason.');
            }
            if (empty($v['password']) || ! Hash::check($v['password'], (string) $request->user()->password)) {
                return $this->fail($request, 'Role change needs your password.');
            }
        }

        $before = $user->only(['role', 'designation', 'employee_code', 'phone', 'is_active']);
        $before['role'] = $user->role?->value;
        $data = array_filter($v, fn ($value, $key) => ! in_array($key, ['reason', 'password'], true) && $value !== null, ARRAY_FILTER_USE_BOTH);
        // V108: designation/code/phone faka kore Save dile purono
        // value theke jeto, tobuo "updated" bolto. Field pathano
        // hole faka mane clear; na pathale no change.
        foreach (['designation', 'employee_code', 'phone'] as $clearable) {
            if (array_key_exists($clearable, $v)) {
                $data[$clearable] = $v[$clearable];
            }
        }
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
        // V139: deactivate atkalo, kintu admin bondho kore
        // rakhle non-admin OM abar active kore dite parto.
        // Active state bodol (dui dik ei) sudhu admin.
        if ($user->is_admin && ! $request->user()->is_admin
            && array_key_exists('is_active', $data)
            && (bool) $data['is_active'] !== ($user->is_active !== false)) {
            return $this->fail($request,
                'Only an admin can change an admin account active state.');
        }
        // V123: deactivate atkalo, kintu non-admin OM admin er
        // role bodle (jemon sales_manager) take operation-manager
        // panel thekei lock-out korte parto. Admin er role change
        // sudhu admin; role na pathale ba ek-i thakle badha nai.
        if ($user->is_admin && ! $request->user()->is_admin
            && isset($data['role']) && $data['role'] !== $user->role) {
            return $this->fail($request, 'Only an admin can change an admin account role.');
        }
        // V136: admin er identity field (designation/code/phone)
        // non-admin OM bodlate parto — role/deactivate guard
        // bypass. Bodol holei sudhu admin; ek-i value te badha nai.
        if ($user->is_admin && ! $request->user()->is_admin) {
            foreach (['designation', 'employee_code', 'phone'] as $field) {
                if (array_key_exists($field, $data)
                    && ($data[$field] ?: null) !== ($user->{$field} ?: null)) {
                    return $this->fail($request,
                        'Only an admin can change an admin account details.');
                }
            }
        }
        // V136: deactivate role change/delete er motoi sensitive —
        // password + reason chara hobe na (sudhu confirm chilo).
        $deactivating = ($data['is_active'] ?? true) === false
            && $user->is_active !== false;
        if ($deactivating && ! $roleChange) {
            if (empty($v['reason'])
                || \App\Support\TextGuard::invisibleOnly($v['reason'])) {
                return $this->fail($request, 'Deactivating needs a reason.');
            }
            if (empty($v['password']) || ! Hash::check($v['password'], (string) $request->user()->password)) {
                return $this->fail($request, 'Deactivating needs your password.');
            }
        }
        // V97: sesh active OM ke demote/deactivate korle dashboard
        // e ar OM thakto na (self-demote o hoto).
        // V118: check + save ek transaction e lock diye —
        // dujon OM ekshathe demote hole duijonei "onno OM
        // ache" dekhe sesh OM hariye jeto. Manager row gula
        // id order e age lock, tarpor target; check locked
        // fresh row thekei.
        try {
        $error = DB::transaction(function () use ($user, $data) {
            $managers = User::query()
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->where(fn ($q) => $q->where('role', StaffRole::OperationManager->value)
                    ->orWhere('is_admin', true))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $losesManager = $locked->role === StaffRole::OperationManager
                && ! $locked->is_admin
                && ((isset($data['role'])
                        && $data['role'] !== StaffRole::OperationManager)
                    || ($data['is_active'] ?? true) === false);
            if ($losesManager
                && $managers->where('id', '!=', $locked->id)->isEmpty()) {
                return 'Last Operation Manager cannot be removed. Add another OM first.';
            }
            $locked->forceFill($data)->save();
            $user->forceFill($data);

            return null;
        });
        } catch (\Illuminate\Database\QueryException $e) {
            // V128: dujon OM ek-i employee_code ekshathe dile
            // validation pass kore DB unique e 500 crash hoto.
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($sqlState !== '23000'
                && ! in_array($driverCode, [1062, 19, 2067, 1555], true)) {
                throw $e;
            }

            return $this->fail($request,
                'Employee code is already used by another employee.');
        }
        if ($error) {
            return $this->fail($request, $error);
        }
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

        // Import/profile er guard-i ekhane: email lowercase
        // (login/import lookup lowercase), Bangla-digit phone
        // ASCII, na hole notun account pore profile save-i
        // korte parto na (name/phone cap o profile er tai).
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => \App\Support\ContactGuard::normalize(
                trim($request->input('phone')))]);
        }

        $v = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120',
                \App\Support\TextGuard::visible()],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', 'in:'.implode(',', array_column(StaffRole::cases(), 'value'))],
            'password' => ['required', 'string', 'min:12', 'max:1024', 'confirmed'],
            'designation' => ['nullable', 'string', 'max:120',
                \App\Support\TextGuard::visible()],
            'employee_code' => ['nullable', 'string', 'max:40',
                \App\Support\TextGuard::visible(),
                Rule::unique('users', 'employee_code')],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?\(?(?:[0-9][\s\-()]*){5,14}[0-9]$/'],
            'reason' => ['nullable', 'string', 'max:500',
                \App\Support\TextGuard::visible()],
            'current_password' => ['nullable', 'string', 'max:1024'],
        ]);

        // Name/designation sob dashboard e dekha jay — phone/
        // email bosale hidden phone field bypass hoto
        // (profile V126 + employee-edit guard er motoi).
        if (\App\Support\ContactGuard::contains($v['name'])) {
            return $this->fail($request, 'Name cannot be a phone number or email.');
        }
        if (\App\Support\ContactGuard::contains($v['designation'] ?? null)) {
            return $this->fail($request,
                'Designation cannot be a phone number or email.');
        }

        $creatingManager = $v['role'] === StaffRole::OperationManager->value;
        if ($creatingManager && empty($v['reason'])) {
            return $this->fail($request, 'Creating an Operation Manager needs a reason.');
        }
        if ($creatingManager && (empty($v['current_password'])
            || ! Hash::check($v['current_password'], (string) $request->user()->password))) {
            return $this->fail($request, 'Creating an Operation Manager needs your password.');
        }

        try {
            $user = User::create([
                'name' => trim($v['name']),
                'email' => $v['email'],
                'password' => $v['password'],
                'role' => StaffRole::from($v['role']),
                'designation' => $v['designation'] ?? null,
                'employee_code' => $v['employee_code'] ?? null,
                'phone' => $v['phone'] ?? null,
                'is_active' => true,
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // V128 pattern: dujon OM ek-i email/code ekshathe
            // dile validation pass kore DB unique e 500 hoto.
            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($sqlState !== '23000'
                && ! in_array($driverCode, [1062, 19, 2067, 1555], true)) {
                throw $e;
            }

            return $this->fail($request,
                'Email or employee code is already used by another employee.');
        }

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
            'reason' => ['required', 'string', 'max:500',
                \App\Support\TextGuard::visible()],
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

        // V118 pattern: last-OM check + delete ek transaction
        // e lock diye — dujon OM ekshathe ekjon arekjon ke
        // delete/demote korle duijonei "onno OM ache" dekhe
        // sesh OM hariye jeto. Manager row id order e age
        // lock, tarpor target; check locked fresh row theke.
        $before = null;
        $error = DB::transaction(function () use ($request, $user, &$before) {
            $managers = User::query()
                ->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))
                ->where(fn ($q) => $q->where('role', StaffRole::OperationManager->value)
                    ->orWhere('is_admin', true))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $locked) {
                return 'That account was already deleted. Refresh the page.';
            }
            if ($locked->is_admin && ! $request->user()->is_admin) {
                return 'Only an admin can delete an admin account.';
            }
            if ($locked->isOperationManager() && ! $locked->is_admin
                && $managers->where('id', '!=', $locked->id)->isEmpty()) {
                return 'Last Operation Manager cannot be removed. Add another OM first.';
            }

            $before = [
                'name' => $locked->name,
                'email' => $locked->email,
                'role' => $locked->role?->value,
                'is_active' => $locked->is_active,
            ];
            // Email bodlanor age reset token muche dao — pore
            // purono email er token row khujei pawa jabe na.
            Password::broker()->deleteToken($locked);
            $locked->forceFill([
                'email' => 'deleted-user-'.$locked->id.'@deleted.invalid',
                'password' => Str::random(64),
                'remember_token' => null,
                'is_active' => false,
            ])->save();
            $locked->delete();
            $user->forceFill([
                'email' => $locked->email,
                'is_active' => false,
                'deleted_at' => $locked->deleted_at,
            ]);

            return null;
        });
        if ($error) {
            return $this->fail($request, $error);
        }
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
        // V139: employee edit/delete e admin guard chilo,
        // dashboard options e chilo na — non-admin OM admin
        // er sidebar group lukiye dite parto.
        if ($user->is_admin && ! $request->user()->is_admin) {
            return $this->fail($request,
                'Only an admin can change an admin account dashboard options.');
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
            'name' => ['required', 'string', 'max:160', \App\Support\TextGuard::visible()],
            'role' => ['nullable', 'in:'.implode(',', array_column(StaffRole::cases(), 'value'))],
            'brief' => ['nullable', 'string', 'max:5000'],
            'checklist' => ['nullable', 'string', 'max:5000'],
            'assets' => ['nullable', 'string', 'max:5000'],
        ]);

        $lines = fn (?string $text) => array_values(array_filter(
            array_map('trim', preg_split('/\r\n|\r|\n/', (string) $text) ?: [])));

        // V114: SOP template double submit duplicate hoto.
        $checklist = $lines($v['checklist'] ?? null);
        $assets = $lines($v['assets'] ?? null);
        $existing = TaskTemplate::query()->where('name', $v['name'])
            ->where('created_at', '>=', now()->subMinutes(2))
            ->latest('id')->limit(5)->get()
            ->first(fn ($t) => ($t->role ?? null) === ($v['role'] ?? null)
                && ($t->brief ?? null) === ($v['brief'] ?? null)
                && ($t->checklist ?? []) === $checklist
                && ($t->assets ?? []) === $assets);
        if ($existing) {
            return $this->ok($request, 'SOP template created.',
                ['template_id' => $existing->id]);
        }

        $template = TaskTemplate::create([
            'name' => $v['name'],
            'role' => $v['role'] ?? null,
            'brief' => $v['brief'] ?? null,
            'checklist' => $checklist,
            'assets' => $assets,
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
        // V125: duplicate header hole porer column ager ta
        // chupchap overwrite korto; faka header o badha.
        if (in_array('', $headers, true)
            || count($headers) !== count(array_unique($headers))) {
            fclose($handle);
            throw new \DomainException('CSV header has a blank or duplicate column. Download the template and keep its header row.');
        }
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
            // V125: unquoted comma te cell beshi hole sesher ta
            // chupchap hariye jeto; kom hole faka dhora hoto.
            // Ekta trailing faka cell (Excel) cholbe.
            $cells = $line;
            if (count($cells) === count($headers) + 1
                && trim((string) end($cells)) === '') {
                array_pop($cells);
            }
            if (count($cells) !== count($headers)) {
                fclose($handle);
                throw new \DomainException('CSV row '.(count($rows) + 2)
                    .' has '.count($cells).' cells, expected '
                    .count($headers).'. Check for an unquoted comma.');
            }
            $row = [];
            foreach ($headers as $i => $header) {
                // V97: whitespace cell (" ") validation e trim hoye
                // pass korto, import e midnight check-in / faka
                // status / role crash hoto. Ekbare trim.
                $row[$header] = trim((string) ($cells[$i] ?? ''));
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

        // V125: role-change password session e jabe na.
        // Create form er current/confirm password o na.
        return back()->exceptInput('password', 'password_confirmation', 'current_password')
            ->with('control_error', $message);
    }
}
