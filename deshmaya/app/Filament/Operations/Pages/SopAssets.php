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
    public array $assets = [];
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
            || $user?->role === StaffRole::SalesManager;
        $mask = fn ($value) => $canSeeContact || ! is_string($value)
            ? $value : ContactGuard::maskText($value);
        $maskList = function ($items) use ($mask) {
            return collect(is_array($items) ? $items : [])
                ->map(function ($item) use ($mask) {
                    if (is_array($item)) {
                        foreach (['title', 'note'] as $key) {
                            if (isset($item[$key])) {
                                $item[$key] = $mask($item[$key]);
                            }
                        }

                        return $item;
                    }

                    return $mask($item);
                })->all();
        };
        $this->roleOptions = collect(StaffRole::cases())
            ->mapWithKeys(fn (StaffRole $r) => [$r->value => $r->label()])->all();
        try {
            // V121: inactive template sob staff dekhte peto —
            // non-manager sudhu active, OM inactive o dekhe
            // (pill diye chinbe). Role pill e snake_case na,
            // StaffRole label.
            $this->templates = TaskTemplate::query()
                ->when(! $this->isManager, fn ($q) => $q->where('is_active', true))
                ->orderBy('name')->limit(100)->get()
                ->map(fn ($t) => ['id' => $t->id, 'name' => $mask($t->name), 'role' => $t->role,
                    'role_label' => $t->role
                        ? (StaffRole::tryFrom($t->role)?->label() ?? $t->role) : null,
                    'brief' => $mask($t->brief),
                    'checklist' => $maskList($t->checklist ?? []),
                    'assets' => $maskList($t->assets ?? []),
                    'is_active' => (bool) $t->is_active])->all();
            // V100: recent task assets (buyer link/note/price)
            // showed to every staff role. Non-manager sees only
            // assets of own tasks, like My Tasks.
            $this->assets = TaskAsset::query()
                // V124: user na thakle when() skip hoye sob asset
                // khule jeto — non-manager hole own-task filter
                // sobsomoy, user na thakle kichui na.
                ->when(! $this->isManager, fn ($q) => $q->whereHas(
                    'task', fn ($t) => $t->where('assigned_to', $user?->id ?? 0)))
                ->latest('id')->limit(50)->get()
                ->map(fn ($a) => ['id' => $a->id, 'type' => $a->type, 'title' => $mask($a->title),
                    'url' => $canSeeContact || ! ContactGuard::contains($a->url)
                        ? safe_web_url($a->url) : null,
                    'note' => $mask($a->note), 'task_id' => $a->task_id])->all();
        } catch (\Throwable $e) { report($e); }
    }
}
