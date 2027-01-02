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
    // V185: picker cap-100 silent chilo — 101st person
    // UI theke khujei pawa jeto na (?user=ID jana lagto).
    public int $usersTotal = 0;
    public ?int $selectedUserId = null;
    public string $selectedUserName = '';
    // V175: stale tab onno OM er menu save muche dito.
    public string $selectedStamp = '';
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
            // V146: OM/admin sobsomoy sob menu dekhe — tader
            // override save hole kichu hide hoto na, kintu
            // demote hole hothat purono override lagto.
            // V147: admin o list theke bad — tar override o
            // dormant thakto (V146 sudhu OM bad diyechilo).
            // V190: legacy OM + blank/invalid role eligible na.
            $eligible = User::query()->withNormalizedRoles(
                    array_filter(StaffRole::cases(),
                        fn (StaffRole $r) => $r !== StaffRole::OperationManager))
                ->where(fn ($q) => $q->where('is_admin', false)
                    ->orWhereNull('is_admin'));
            $this->usersTotal = (clone $eligible)->count();
            $users = $eligible->orderBy('name')->limit(100)->get();
            $this->users = $users->map(fn (User $u) => ['id' => $u->id,
                'name' => $u->name, 'role' => $u->staffRole()?->label() ?? '—'])->all();
            $requested = QueryParam::int(request()->query('user'));
            // V115: cap er baire/invalid user id hole chupchap
            // prothom person select hoye jeto — OM bhul manush er
            // menu save kore felto. Requested user alada load;
            // na pele keu select na + notice.
            // V142: prothom manush auto-select hole vul menu save hoto.
            $selected = $requested > 0
                ? ($users->firstWhere('id', $requested)
                    ?: User::query()->withNormalizedRoles(
                            array_filter(StaffRole::cases(),
                                fn (StaffRole $r) => $r !== StaffRole::OperationManager))
                        ->where(fn ($q) => $q->where('is_admin', false)
                            ->orWhereNull('is_admin'))
                        ->find($requested))
                : null;
            if ($requested > 0 && ! $selected) {
                $this->userNotice = 'That person was not found, or is OM/admin (always sees all menus). Choose a person below.';
            } elseif ($selected && ! $users->contains('id', $selected->id)) {
                $this->users[] = ['id' => $selected->id,
                    'name' => $selected->name,
                    'role' => $selected->staffRole()?->label() ?? '—'];
            }
            if ($selected) {
                $this->selectedUserId = $selected->id;
                $this->selectedUserName = $selected->name;
                $this->selectedStamp = (string) \App\Support\StaleStamp::make(
                    $selected, \App\Support\StaleStamp::DASHBOARD_OPTIONS);
                foreach ($this->sidebar as $group => $definition) {
                    foreach (array_keys($definition['items'] ?? []) as $item) {
                        $this->selectedVisible[$group][$item] = $selected->sidebarItemVisible($group, $item);
                    }
                }
            }
        } catch (\Throwable $e) { report($e); }
    }
}
