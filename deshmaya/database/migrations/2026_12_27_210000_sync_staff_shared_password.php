<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $sharedPassword = config('staff.shared_password');

        if (blank($sharedPassword)) {
            return;
        }

        User::query()
            ->whereIn('email', [
                'fahad@deshmaya.com',
                'sales@deshmaya.com',
                'bably@deshmaya.com',
            ])
            ->each(function (User $user) use ($sharedPassword): void {
                $user->password = $sharedPassword;
                $user->save();
            });
    }

    public function down(): void
    {
    }
};
