<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Enums\StaffRole;
use App\Models\User;
use App\Support\QueryParam;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Dashboard Options (Step 9, OM): per-role defaults + per-user toggles. */
class DashboardOptions extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['people', 'dashboard_options'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|\UnitEnum|null $navigationGroup = 'People';
    protected static ?string $navigationLabel = 'Dashboard Options';
    protected static ?string $title = 'Dashboard Options';
    protected static ?int $navigationSort = 6;
    protected static ?string $slug = 'dashboard-options';
    protected string $view = 'filament.operations.pages.dashboard-options';

    public static function canAccess(): bool
    {
        $user = Auth::user();
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public array $sidebar = [];
    public array $roleDefaults = [];
    public array $users = [];
    public ?int $selectedUserId = null;
    public array $selectedVisible = [];

    public function mount(): void
    {
        $this->sidebar = config('dashboard.sidebar', []);
        foreach (StaffRole::cases() as $role) {
            $defaults = config("dashboard.defaults.{$role->value}.sidebar", []);
            $this->roleDefaults[] = ['label' => $role->label(), 'color' => $role->color(),
                'groups' => collect($defaults)->map(fn ($items, $group) =>
                    ucfirst($group).': '.($items === '*' ? 'all' : implode(', ', (array) $items)))->all()];
        }
        try {
            $users = User::query()->whereNotNull('role')->orderBy('name')->limit(100)->get();
            $this->users = $users->map(fn (User $u) => ['id' => $u->id,
                'name' => $u->name, 'role' => $u->role?->label() ?? '—'])->all();
            $requested = QueryParam::int(request()->query('user'));
            $selected = $users->firstWhere('id', $requested) ?: $users->first();
            if ($selected) {
                $this->selectedUserId = $selected->id;
                foreach ($this->sidebar as $group => $definition) {
                    foreach (array_keys($definition['items'] ?? []) as $item) {
                        $this->selectedVisible[$group][$item] = $selected->sidebarItemVisible($group, $item);
                    }
                }
            }
        } catch (\Throwable $e) { report($e); }
    }
}
