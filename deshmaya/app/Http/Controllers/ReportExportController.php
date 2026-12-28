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
use Illuminate\Support\Facades\Hash;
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
            'to' => ['nullable', 'date_format:Y-m-d'],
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
            'employee_code' => ['nullable', 'string', 'max:40'],
            'phone' => ['nullable', 'string', 'max:40'],
            'is_active' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
            'password' => ['nullable', 'string'],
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
        if (array_key_exists('is_active', $v)) {
            $data['is_active'] = (bool) $v['is_active'];
        }
        // Never let OM deactivate themselves into a lock-out.
        if ($user->id === $request->user()->id && ($data['is_active'] ?? true) === false) {
            return $this->fail($request, 'You cannot deactivate your own account.');
        }

        $user->forceFill($data)->save();
        $after = $user->fresh()->only(['designation', 'employee_code', 'phone', 'is_active']);
        $after['role'] = $user->fresh()->role?->value;
        Audit::log($roleChange ? 'employee.role_changed' : 'employee.updated', $user, $before, $after, $v['reason'] ?? null, $request->user());

        return $this->ok($request, 'Employee updated.', ['user_id' => $user->id]);
    }

    /** OM sets per-user sidebar visibility (dashboard_options.sidebar). */
    public function updateDashboardOptions(Request $request, User $user): JsonResponse|RedirectResponse
    {
        if (! $this->isManager($request->user())) {
            return $this->fail($request, 'Dashboard options control is Operation Manager only.', 403);
        }
        $v = $request->validate([
            'sidebar' => ['nullable', 'array'],
            'sidebar.*' => ['nullable', 'array'],
            'sidebar.*.*' => ['string', 'max:60'],
            'reset' => ['nullable', 'boolean'],
        ]);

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
        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), $headers);
        $missing = array_diff($expectedHeaders, $headers);
        if ($missing) {
            fclose($handle);
            throw new \DomainException('Missing column(s): '.implode(', ', $missing)
                .'. Download the template and keep its header row.');
        }

        $rows = [];
        while (($line = fgetcsv($handle)) !== false && count($rows) < 1000) {
            if ($line === [null] || implode('', array_map(fn ($c) => trim((string) $c), $line)) === '') {
                continue;
            }
            $row = [];
            foreach ($headers as $i => $header) {
                $row[$header] = $line[$i] ?? '';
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
