<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Enums\StaffRole;
use App\Models\User;
use App\Services\PresenceService;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Employees (Step 9): team list; OM edits role/designation/active + options. */
class Employees extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['people', 'employees'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|\UnitEnum|null $navigationGroup = 'People';
    protected static ?string $navigationLabel = 'Employees';
    protected static ?string $title = 'Employees';
    protected static ?int $navigationSort = 2;
    protected static ?string $slug = 'employees';
    protected string $view = 'filament.operations.pages.employees';

    public static function canAccess(): bool
    {
        $user = Auth::user();
        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public array $rows = [];
    public int $rowsTotal = 0;
    public array $roleOptions = [];
    public bool $isManager = false;

    public function mount(PresenceService $presence): void
    {
        $this->isManager = true;
        $this->roleOptions = collect(StaffRole::cases())
            ->mapWithKeys(fn (StaffRole $r) => [$r->value => $r->label()])->all();
        try {
            $this->rowsTotal = User::query()->whereNotNull('role')->count();
            // OM user management: sob user-i edit/delete kora
            // jabe — age limit(100) er baire keu thakle take
            // page theke control-i kora jeto na.
            $this->rows = User::query()->whereNotNull('role')->orderBy('name')
                ->get()->map(fn (User $u) => [
                    'id' => $u->id, 'name' => $u->name, 'email' => $u->email,
                    'initials' => $u->initials(), 'designation' => $u->designationLabel(),
                    'designation_raw' => $u->designation, 'role' => $u->role?->value,
                    'role_label' => $u->role?->label() ?? '—',
                    'color' => $u->role?->color() ?? '#64746b',
                    'employee_code' => $u->employee_code, 'phone' => $u->phone,
                    'is_active' => $u->is_active !== false,
                    'presence' => $presence->statusFor($u),
                    'last_seen' => $presence->lastSeenLabel($u),
                ])->all();
        } catch (\Throwable $e) { report($e); $this->rows = []; }
    }
}
