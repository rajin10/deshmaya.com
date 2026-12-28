<?php

namespace App\Filament\Operations\Pages\Concerns;

use Illuminate\Support\Facades\Auth;

/**
 * Dashboard Options toggle really controls the sidebar (OM75).
 *
 * Operation Manager / admin always see every menu item. Overview and
 * Action Centre can never be hidden. For everyone else the per-user
 * toggle (users.dashboard_options, set by OM) wins, then the role
 * default in config/dashboard.php. This only hides the menu link;
 * page access rules (canAccess) stay as they are.
 */
trait ControlsSidebarVisibility
{
    /** @return array{0: string, 1: string} config group + item key */
    abstract protected static function sidebarKey(): array;

    public static function shouldRegisterNavigation(): bool
    {
        $user = Auth::user();

        if (! $user) {
            return false;
        }

        if ($user->isOperationManager() || $user->is_admin) {
            return true;
        }

        [$group, $item] = static::sidebarKey();

        if (in_array($item, ['overview', 'action_centre'], true)) {
            return true;
        }

        return $user->sidebarItemVisible($group, $item);
    }
}
