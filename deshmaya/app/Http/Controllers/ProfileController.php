<?php

namespace App\Http\Controllers;

use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

        // V118: Bangla/fullwidth digit phone validation er
        // age ASCII koro (ContactGuard folding) — na hole
        // "০১৭১২..." reject hoto.
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => \App\Support\ContactGuard::normalize(
                trim($request->input('phone')))]);
        }

        $validated = $request->validate([
            // V118: sudhu invisible char name save hoto.
            // V156: '---'/newline name o save hoto.
            'name' => ['required', 'string', 'min:2', 'max:120',
                \App\Support\TextGuard::visible(),
                \App\Support\TextGuard::letterOrDigit(),
                \App\Support\TextGuard::singleLine()],
            // V104: 6-15 digit lagbe — age "+-----" o phone hisebe pass korto.
            // V118: seshe digit lagbei — trailing separator
            // ("01712-345678-") save hoto.
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?\(?(?:[0-9][\s\-()]*){5,14}[0-9]$/'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:5120'],
            'remove_photo' => ['nullable', 'boolean'],
        ]);

        // V126: name e phone/email dile hidden phone field
        // bypass kore sob dashboard e raw beroto.
        // V150: designation/employee_code er pashe name
        // dekhano hoy — bhag kora contact (designation
        // 345678 + name 01712) o ek-i vabe beriye jeto.
        // Sudhu name-i edit hoy ekhane — designation/code
        // nijera age thekei split-phone hole (345678 +
        // DM-150) jekono rename atke jeto, name er dosh
        // na. Name-jorito pair, ba name diye notun triple
        // split holei badha.
        $nameSplit = \App\Support\ContactGuard::splitContains(
                [$validated['name'], $user->designation])
            || \App\Support\ContactGuard::splitContains(
                [$validated['name'], $user->employee_code])
            || (\App\Support\ContactGuard::splitContains([
                    $validated['name'], $user->designation,
                    $user->employee_code])
                && ! \App\Support\ContactGuard::splitContains(
                    [$user->designation, $user->employee_code]));
        if (\App\Support\ContactGuard::contains($validated['name'])
            || $nameSplit) {
            return back()->withInput()->withErrors([
                'name' => 'Name cannot be a phone number or email.',
            ]);
        }

        $before = ['name' => $user->name, 'phone' => $user->phone, 'photo_path' => $user->photo_path];

        $user->name = trim($validated['name']);
        // V106: phone field na pathale (partial/stale form) phone
        // muche jeto. Absent mane keep, faka pathale clear.
        if (array_key_exists('phone', $validated)) {
            $user->phone = filled($validated['phone'])
                ? trim($validated['phone']) : null;
        }

        // V106: photo remove korar upay chilo na. Purono file
        // save er pore muche — save fail hole photo thakbe.
        $oldPhoto = $user->photo_path;
        $photoChanged = false;
        if ($request->hasFile('photo')) {
            // V131: disk fail e store() false dey (throw na) —
            // seta success dhore purono photo muche jeto.
            $stored = $request->file('photo')->store('profile', 'public');
            if (! is_string($stored) || $stored === '') {
                return back()->withInput()->with('profile_error',
                    'Photo could not be saved. Try again.');
            }
            $user->photo_path = $stored;
            $photoChanged = true;
        } elseif (! empty($validated['remove_photo'])) {
            $user->photo_path = null;
            $photoChanged = true;
        }

        // V119: kichu na bodle Save dileo false audit row hoto.
        $changed = $before['name'] !== $user->name
            || $before['phone'] !== $user->phone
            || $before['photo_path'] !== $user->photo_path;
        if (! $changed) {
            return back()->with('profile_status', 'No change — profile already like this.');
        }

        $user->save();

        if ($photoChanged && $oldPhoto
            && str_starts_with($oldPhoto, 'profile/')
            && $oldPhoto !== $user->photo_path) {
            Storage::disk('public')->delete($oldPhoto);
        }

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
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::min(8)],
        ]);

        // V119: ek-i password abar "change" hole onno device
        // logout hoye jeto, kintu password bodlato na.
        if (Hash::check($validated['password'], $user->password)) {
            return back()->withErrors([
                'password' => 'New password must be different from the current password.',
            ]);
        }

        $user->password = $validated['password'];
        // V104: purono remember-me cookie onno device e jeno
        // password bodlanor poro login na rakhe — token rotate.
        $user->remember_token = Str::random(60);
        $user->save();

        // V118: current session er password hash refresh —
        // na hole AuthenticateSession nijekei logout kore
        // dito. Onno session purono hash ei invalid thakbe.
        // Framework stores an HMAC of the hash (SessionGuard::
        // hashPasswordForCookie), not the raw bcrypt hash.
        $request->session()->put('password_hash_web',
            \Illuminate\Support\Facades\Auth::guard()
                ->hashPasswordForCookie($user->password));

        Audit::log('profile.password_changed', $user, actor: $user);

        return back()->with('profile_status', 'Password changed. Use the new password next login.');
    }
}
