<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;
use App\Enums\StaffRole;
use App\Models\User;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/** Roles & Control (Step 9): role catalogue cards with member counts. */
class RolesControl extends Page
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['people', 'roles_control'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|\UnitEnum|null $navigationGroup = 'People';
    protected static ?string $navigationLabel = 'Roles & Control';
    protected static ?string $title = 'Roles & Control';
    protected static ?int $navigationSort = 5;
    protected static ?string $slug = 'roles-control';
    protected string $view = 'filament.operations.pages.roles-control';

    public array $roles = [];
    public bool $isManager = false;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public function mount(): void
    {
        $user = Auth::user();
        $this->isManager = (bool) $user && ($user->isOperationManager() || $user->is_admin);
        // V124: count query fail hole sob role e fake 0 member
        // dekhato — fail hole null, blade "—" dekhabe.
        $counts = null;
        try {
            $rawCounts = User::query()->whereNotNull('role')
                ->selectRaw('role, count(*) as total')->groupBy('role')
                ->pluck('total', 'role')->all();
            // V189: legacy "Operation Manager" / " operation-manager "
            // alada group hoye count theke hariye jeto — canonical
            // role e re-key kore variant gulo jog koro.
            $counts = [];
            foreach ($rawCounts as $rawRole => $total) {
                $key = User::normalizeRoleValue($rawRole);
                if (is_string($key)) {
                    $counts[$key] = ($counts[$key] ?? 0) + (int) $total;
                }
            }
        } catch (\Throwable $e) { report($e); }
        $this->roles = collect(StaffRole::cases())->map(fn (StaffRole $r) => [
            'value' => $r->value, 'label' => $r->label(), 'color' => $r->color(),
            'badge' => $r->badge(), 'scope' => $r->scope(),
            'flags' => $r->sensitiveFlags(),
            'members' => $counts === null ? null : (int) ($counts[$r->value] ?? 0),
        ])->all();
    }
}
