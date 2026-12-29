<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;

/**
 * Own personal information (Fahad, 30 Dec 2026). Always the signed-in
 * user's own record — there is no user id input to tamper with.
 * Email / designation / role stay Operation Manager controlled.
 */
class ProfileController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[+0-9][0-9\s\-()]{5,19}$/'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
        ]);

        $before = ['name' => $user->name, 'phone' => $user->phone, 'photo_path' => $user->photo_path];

        $user->name = trim($validated['name']);
        $user->phone = filled($validated['phone'] ?? null) ? trim($validated['phone']) : null;

        if ($request->hasFile('photo')) {
            $old = $user->photo_path;
            $user->photo_path = $request->file('photo')->store('profile', 'public');
            // Replace: purono nijer profile photo muche feli, onner
            // file na — sudhu profile/ folder er path holei.
            if ($old && str_starts_with($old, 'profile/')) {
                Storage::disk('public')->delete($old);
            }
        }

        $user->save();

        Audit::log('profile.updated', $user, before: $before,
            after: ['name' => $user->name, 'phone' => $user->phone, 'photo_path' => $user->photo_path],
            actor: $user);

        return back()->with('profile_status', 'Profile saved.');
    }

    public function password(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $user->password = $validated['password'];
        $user->save();

        Audit::log('profile.password_changed', $user, actor: $user);

        return back()->with('profile_status', 'Password changed. Use the new password next login.');
    }
}
