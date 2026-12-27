<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $sharedPassword = env('STAFF_SHARED_PASSWORD');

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
