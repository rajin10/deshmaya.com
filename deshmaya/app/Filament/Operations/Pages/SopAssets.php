<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Enums\StaffRole;
use App\Models\TaskAsset;
use App\Models\TaskTemplate;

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
        $this->roleOptions = collect(StaffRole::cases())
            ->mapWithKeys(fn (StaffRole $r) => [$r->value => $r->label()])->all();
        try {
            $this->templates = TaskTemplate::query()->orderBy('name')->limit(100)->get()
                ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'role' => $t->role,
                    'brief' => $t->brief, 'checklist' => $t->checklist ?? [],
                    'assets' => $t->assets ?? [], 'is_active' => (bool) $t->is_active])->all();
            $this->assets = TaskAsset::query()->latest('id')->limit(50)->get()
                ->map(fn ($a) => ['id' => $a->id, 'type' => $a->type, 'title' => $a->title,
                    'url' => $a->url, 'note' => $a->note, 'task_id' => $a->task_id])->all();
        } catch (\Throwable $e) { report($e); }
    }
}
