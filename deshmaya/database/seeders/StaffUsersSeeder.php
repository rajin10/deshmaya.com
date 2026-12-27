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
                'name' => 'Bably',
                'email' => 'bably@deshmaya.com',
                'role' => StaffRole::BusinessDevelopment,
            ],
        ];

        foreach ($staffUsers as $staffUser) {
            $user = User::query()->firstOrNew(['email' => $staffUser['email']]);

            if ($user->is_admin) {
                throw new LogicException("Cannot assign staff access to admin account [{$user->email}].");
            }

            $attributes = [
                'name' => $staffUser['name'],
                'role' => $staffUser['role'],
            ];

            $password = config("staff.passwords.{$staffUser['role']->value}");

            if (blank($password)) {
                if (! $user->exists) {
                    $attributes['password'] = Str::random(64);
                }
            } else {
                $attributes['password'] = $password;
            }

            // One-time temporary OM login until Fahad changes it after
            // first sign-in; remove the config hash right after that.
            $temporaryHash = config('staff.temporary_operation_manager_password_hash');
            if ($staffUser['role'] === StaffRole::OperationManager && filled($temporaryHash)) {
                $attributes['password'] = $temporaryHash;
            }

            $user->forceFill($attributes)->save();
        }
    }
}
