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

    public string $userNotice = '';

    public function mount(): void
    {
        $this->sidebar = config('dashboard.sidebar', []);
        foreach (StaffRole::cases() as $role) {
            $defaults = config("dashboard.defaults.{$role->value}.sidebar", []);
            // V124: snake_case key na, sidebar er asol label.
            $this->roleDefaults[] = ['label' => $role->label(), 'color' => $role->color(),
                'groups' => collect($defaults)->map(fn ($items, $group) =>
                    ($this->sidebar[$group]['label'] ?? ucwords(str_replace('_', ' ', $group))).': '
                    .($items === '*' ? 'all' : implode(', ', collect((array) $items)
                        ->map(fn ($item) => $this->sidebar[$group]['items'][$item]['label']
                            ?? ucwords(str_replace('_', ' ', (string) $item)))->all())))->all()];
        }
        try {
            $users = User::query()->whereNotNull('role')->orderBy('name')->limit(100)->get();
            $this->users = $users->map(fn (User $u) => ['id' => $u->id,
                'name' => $u->name, 'role' => $u->role?->label() ?? '—'])->all();
            $requested = QueryParam::int(request()->query('user'));
            // V115: cap er baire/invalid user id hole chupchap
            // prothom person select hoye jeto — OM bhul manush er
            // menu save kore felto. Requested user alada load;
            // na pele keu select na + notice.
            $selected = $requested > 0
                ? ($users->firstWhere('id', $requested)
                    ?: User::query()->whereNotNull('role')->find($requested))
                : $users->first();
            if ($requested > 0 && ! $selected) {
                $this->userNotice = 'That person was not found. Choose a person below.';
            } elseif ($selected && ! $users->contains('id', $selected->id)) {
                $this->users[] = ['id' => $selected->id,
                    'name' => $selected->name,
                    'role' => $selected->role?->label() ?? '—'];
            }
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
