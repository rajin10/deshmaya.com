<?php

namespace Database\Seeders;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use LogicException;

class StaffUsersSeeder extends Seeder
{
    public function run(): void
    {
        $staffUsers = [
            [
                'name' => 'Fahad Khan Rajin',
                'email' => 'fahad@deshmaya.com',
                'role' => StaffRole::OperationManager,
            ],
            [
                'name' => 'Rawnak',
                'email' => 'sales@deshmaya.com',
                'role' => StaffRole::SalesManager,
            ],
            [
                'name' => 'Arko',
                'email' => 'arko@deshmaya.com',
                'role' => StaffRole::QualityExport,
                'designation' => 'Quality & Export Ops',
            ],
            [
                'name' => 'Bably',
                'email' => 'bably@deshmaya.com',
                'role' => StaffRole::TeamMember,
                'designation' => 'Team Member',
            ],
        ];

        foreach ($staffUsers as $staffUser) {
            $user = User::query()->firstOrNew(['email' => $staffUser['email']]);

            if ($user->is_admin) {
                throw new LogicException("Cannot assign staff access to admin account [{$user->email}].");
            }

            // Create-only: an existing account is left completely
            // untouched. Re-running this seeder (e.g. on deploy) must
            // never reset a password the person has changed, nor
            // reactivate an account that was deliberately deactivated.
            if ($user->exists) {
                continue;
            }

            $attributes = [
                'name' => $staffUser['name'],
                'role' => $staffUser['role'],
                'is_active' => true,
            ];

            if (filled($staffUser['designation'] ?? null)) {
                $attributes['designation'] = $staffUser['designation'];
            }

            $password = config("staff.passwords.{$staffUser['role']->value}");
            $attributes['password'] = filled($password) ? $password : Str::random(64);

            $user->forceFill($attributes)->save();
        }
    }
}
