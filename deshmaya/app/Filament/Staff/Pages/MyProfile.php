<?php

namespace App\Filament\Staff\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * My profile (Fahad, 30 Dec 2026): own personal information add/edit —
 * photo, name, phone, password. Email / designation / role are shown
 * only; Operation Manager controls those. Own record only, always.
 */
class MyProfile extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static ?string $navigationLabel = 'My profile';

    protected static ?string $title = 'My profile';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'my-profile';

    protected string $view = 'filament.staff.pages.my-profile';

    public array $profile = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        // V138: inactive staff purono session e payslip/profile
        // dekhte parto (BdMarket V123 er motoi guard).
        return (bool) $user && $user->is_active !== false
            && ($user->is_admin || $user->staffRole() !== null);
    }

    public function mount(): void
    {
        $user = Auth::user();
        if (! $user) {
            return;
        }

        $this->profile = [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'designation' => $user->designationLabel(),
            'role' => $user->staffRole()?->label() ?? 'Team Member',
            'employee_code' => $user->employee_code,
            'initials' => $user->initials(),
            'photo_url' => $user->photo_path
                ? (str_starts_with($user->photo_path, 'http') ? $user->photo_path : asset('storage/'.$user->photo_path))
                : null,
        ];
    }
}
