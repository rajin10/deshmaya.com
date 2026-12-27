<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $staffAccounts = [
            'fahad@deshmaya.com' => config('staff.passwords.operation_manager'),
            'sales@deshmaya.com' => config('staff.passwords.sales_manager'),
            'bably@deshmaya.com' => config('staff.passwords.business_development'),
        ];

        foreach ($staffAccounts as $email => $password) {
            if (blank($password)) {
                continue;
            }

            $user = User::query()->where('email', $email)->first();

            if ($user) {
                $user->password = $password;
                $user->save();
            }
        }
    }

    public function down(): void
    {
    }
};
