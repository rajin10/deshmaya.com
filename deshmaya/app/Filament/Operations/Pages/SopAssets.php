<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Enums\StaffRole;
use App\Models\TaskAsset;
use App\Models\TaskTemplate;
use App\Support\ContactGuard;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** SOP & Asset Library (Step 9): templates + task assets. */
class SopAssets extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['work', 'sop_assets'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFolderOpen;

    protected static string|\UnitEnum|null $navigationGroup = 'Work';
    protected static ?string $navigationLabel = 'SOP & Asset Library';
    protected static ?string $title = 'SOP & Asset Library';
    protected static ?int $navigationSort = 6;
    protected static ?string $slug = 'sop-assets';
    protected string $view = 'filament.operations.pages.sop-assets';

    public array $templates = [];
    public int $templatesTotal = 0; // V181
    public array $assets = [];
    public int $assetsTotal = 0; // V180
    public array $roleOptions = [];
    public bool $isManager = false;

    public function mount(): void
    {
        $user = Auth::user();
        $this->isManager = (bool) $user && ($user->isOperationManager() || $user->is_admin);
        // V137: template brief/checklist/assets e buyer
        // contact thakte pare — TaskController er moto
        // manager/Sales chara sobar kache mask.
        $canSeeContact = $this->isManager
            || $user?->staffRole() === StaffRole::SalesManager;
        $mask = fn ($value) => $canSeeContact || ! is_string($value)
            ? $value : ContactGuard::maskText($value);
        // V146: legacy nested checklist/assets item array
        // thakle blade implode e 500 hoto, ar url key mask
        // hoto na. Sudhu scalar line rakho (title/note/label
        // thakle setai). V150: raw line alada rakho — pore
        // puro row ekshathe maskSplitRow diye check hobe.
        $rawList = function ($items) {
            return collect(is_array($items) ? $items : [])
                ->map(function ($item) {
                    if (is_array($item)) {
                        foreach (['title', 'note', 'label', 'name'] as $key) {
                            if (isset($item[$key]) && is_scalar($item[$key])) {
                                return (string) $item[$key];
                            }
                        }

                        return null;
                    }

                    return is_scalar($item) ? (string) $item : null;
                })
                ->filter(fn ($line) => $line !== null && $line !== '')
                ->values()->all();
        };
        $this->roleOptions = collect(StaffRole::cases())
            ->mapWithKeys(fn (StaffRole $r) => [$r->value => $r->label()])->all();
        try {
            // V121: inactive template sob staff dekhte peto —
            // non-manager sudhu active, OM inactive o dekhe
            // (pill diye chinbe). Role pill e snake_case na,
            // StaffRole label.
            // V181: cap-100 silent chilo — assetsTotal er moto
            // ek-i filtered query theke total blade e bole dao.
            $templateQuery = TaskTemplate::query()
                ->when(! $this->isManager, fn ($q) => $q->where('is_active', true));
            $this->templatesTotal = (clone $templateQuery)->count();
            $this->templates = $templateQuery
                ->orderBy('name')->limit(100)->get()
                ->map(function ($t) use ($mask, $rawList, $canSeeContact) {
                    $checklist = $rawList($t->checklist ?? []);
                    $assetLines = $rawList($t->assets ?? []);
                    // V187: legacy ' Creative ' role edit
                    // select e match na kore save e clear
                    // hoye jeto. Valid hole canonical,
                    // invalid hole raw-i (mask ager moto).
                    // V190: 'Business Development' separator-o.
                    $roleEnum = $t->role ? StaffRole::tryFrom(
                        \App\Support\TextGuard::statusKey(
                            (string) $t->role)) : null;
                    $roleValue = $roleEnum?->value ?? $t->role;
                    $roleLabel = $t->role
                        ? ($roleEnum?->label() ?? $t->role) : null;
                    $raw = ['name' => $t->name, 'role' => $roleValue,
                        'role_label' => $roleLabel, 'brief' => $t->brief];
                    // V151: legacy role/role_label raw chilo —
                    // role='01712345678' hole non-Sales raw peto.
                    $masked = ['name' => $mask($t->name),
                        'role' => $mask($roleValue),
                        'role_label' => $mask($roleLabel),
                        'brief' => $mask($t->brief)];
                    foreach ($checklist as $i => $line) {
                        $raw['checklist_'.$i] = $line;
                        $masked['checklist_'.$i] = $mask($line);
                    }
                    foreach ($assetLines as $i => $line) {
                        $raw['assets_'.$i] = $line;
                        $masked['assets_'.$i] = $mask($line);
                    }
                    // V150: field e bhag kora contact (name
                    // john + brief com + checklist @gmail.)
                    // per-field mask par hoye raw beroto.
                    // Puro displayed row ekshathe check.
                    if (! $canSeeContact) {
                        $masked = ContactGuard::maskSplitRow($raw, $masked);
                    }
                    $lines = fn (string $prefix, array $items) => array_values(
                        array_filter(array_map(
                            fn ($i) => $masked[$prefix.$i] ?? null,
                            array_keys($items)),
                            fn ($line) => $line !== null && $line !== ''));

                    return ['id' => $t->id, 'name' => $masked['name'],
                        'role' => $masked['role'],
                        'role_label' => $masked['role_label'],
                        'brief' => $masked['brief'],
                        'checklist' => $lines('checklist_', $checklist),
                        'assets' => $lines('assets_', $assetLines),
                        // V174: edit form er stale stamp.
                        'updated_at' => $t->updated_at?->toDateTimeString(),
                        'is_active' => (bool) $t->is_active];
                })->all();
            // V100: recent task assets (buyer link/note/price)
            // showed to every staff role. Non-manager sees only
            // assets of own tasks, like My Tasks.
            // V180: cap-50 silent chilo — total blade e bole
            // dao (ek-i filtered query theke count).
            $assetQuery = TaskAsset::query()
                // V124: user na thakle when() skip hoye sob asset
                // khule jeto — non-manager hole own-task filter
                // sobsomoy, user na thakle kichui na.
                ->when(! $this->isManager, fn ($q) => $q->whereHas(
                    'task', fn ($t) => $t->where('assigned_to', $user?->id ?? 0)));
            $this->assetsTotal = (clone $assetQuery)->count();
            $this->assets = $assetQuery
                ->latest('id')->limit(50)->get()
                ->map(function ($a) use ($mask, $canSeeContact) {
                    $raw = ['type' => $a->type, 'title' => $a->title,
                        'url' => $a->url, 'note' => $a->note];
                    // V151: legacy asset type raw chilo
                    // (type='john@gmail.com' beriye jeto).
                    $masked = ['type' => $mask($a->type),
                        'title' => $mask($a->title),
                        'url' => $canSeeContact
                            || ! ContactGuard::contains($a->url)
                            ? safe_web_url($a->url) : null,
                        'note' => $mask($a->note)];
                    // V150: template er moto asset row teo
                    // bhag kora contact ekshathe check.
                    if (! $canSeeContact) {
                        $masked = ContactGuard::maskSplitRow($raw, $masked);
                        if (($masked['url'] ?? null) === 'Hidden') {
                            $masked['url'] = null;
                        }
                    }

                    return ['id' => $a->id, 'type' => $masked['type'],
                        'title' => $masked['title'], 'url' => $masked['url'],
                        'note' => $masked['note'], 'task_id' => $a->task_id,
                        // V173: file asset download link.
                        'download_url' => filled($a->path)
                            ? route('tasks.asset-download', [$a->task_id, $a->id])
                            : null];
                })->all();
        } catch (\Throwable $e) { report($e); }
    }
}
