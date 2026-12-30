<?php

namespace Database\Seeders;

use App\Enums\StaffRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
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

            $attributes = [
                'name' => $staffUser['name'],
                'role' => $staffUser['role'],
                'is_active' => true,
            ];

            if (filled($staffUser['designation'] ?? null)) {
                $attributes['designation'] = $staffUser['designation'];
            }

            $password = config("staff.passwords.{$staffUser['role']->value}");

            if (blank($password)) {
                if (! $user->exists) {
                    $attributes['password'] = Str::random(64);
                }
            } else {
                $attributes['password'] = $password;
            }

            $user->forceFill($attributes)->save();

            // One-time temporary OM login (production only, hash written
            // directly so the hashed cast cannot reject its cost factor).
            // Remove the config hash after Fahad logs in and changes it.
            $temporaryHash = config('staff.temporary_operation_manager_password_hash');
            if ($staffUser['role'] === StaffRole::OperationManager
                && app()->environment('production')
                && filled($temporaryHash)) {
                DB::table('users')->where('id', $user->id)->update(['password' => $temporaryHash]);
            }

            $temporaryTeamHash = config('staff.temporary_team_member_password_hash');
            if ($staffUser['role'] === StaffRole::TeamMember
                && app()->environment('production')
                && filled($temporaryTeamHash)) {
                DB::table('users')->where('id', $user->id)->update(['password' => $temporaryTeamHash]);
            }

            $temporaryQualityHash = config('staff.temporary_quality_export_password_hash');
            if ($staffUser['role'] === StaffRole::QualityExport
                && app()->environment('production')
                && filled($temporaryQualityHash)) {
                DB::table('users')->where('id', $user->id)->update(['password' => $temporaryQualityHash]);
            }
        }
    }
}
