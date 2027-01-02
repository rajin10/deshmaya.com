<x-filament-panels::page>
    {{-- V153: old input middleware filter kore; blade re-flash old value dhore rakhto. --}}
    <h1 class="dm-sr-only">{{ $this->getTitle() }}</h1>
    <div class="dm-home">
        @if (session('profile_status'))<p class="dm-note" role="status">{{ session('profile_status') }}</p> @endif
        @if (session('profile_error'))<p class="dm-note dm-note-error" role="alert">{{ session('profile_error') }}</p> @endif
        @if ($errors->any())<div class="dm-note dm-note-error" role="alert"> @foreach ($errors->all() as $error)<p>{{ $error }}</p> @endforeach</div> @endif

        <section class="dm-card dm-qcard" aria-label="My personal information" style="border-left: 4px solid #145a32">
            <h2>My personal information</h2>
            <div class="dm-profile-head">
                <span class="dm-avatar dm-profile-avatar" aria-hidden="true">
                    @if ($profile['photo_url'])<img src="{{ $profile['photo_url'] }}" alt="" loading="lazy"> @else{{ $profile['initials'] }} @endif
                </span>
                <div>
                    <strong>{{ $profile['name'] }}</strong>
                    <p class="dm-note">{{ $profile['designation'] }} · {{ $profile['role'] }} @if ($profile['employee_code']) · {{ $profile['employee_code'] }} @endif</p>
                    <p class="dm-note">{{ $profile['email'] }}</p>
                </div>
            </div>
            <p class="dm-note">Email, designation and role are set by the Operation Manager. You can change your photo, name and phone here.</p>

            <form method="POST" enctype="multipart/form-data" action="{{ route('profile.update') }}" class="dm-form">
                @csrf
                <label>Photo (JPG, PNG, GIF or WebP, up to 5 MB)
                    <input type="file" name="photo" accept=".jpg,.jpeg,.png,.gif,.webp" data-dm-ext="jpg,jpeg,png,gif,webp" data-dm-max-kb="5120" aria-label="Profile photo, JPG, PNG, GIF or WebP up to 5 MB">
                </label>
                @if ($profile['photo_url'])
                    {{-- V118: validation fail e tick hariye jeto. --}}
                    <label class="dm-note"><input type="checkbox" name="remove_photo" value="1" @checked(old('remove_photo'))> Remove photo</label>
                @endif
                <label>Full name
                    <input name="name" required minlength="2" maxlength="120" class="dm-input" autocomplete="name" value="{{ old('name', $profile['name']) }}">
                </label>
                <label>Phone
                    <input name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" class="dm-input" placeholder="+880 1XXX-XXXXXX" value="{{ old('phone', $profile['phone']) }}">
                </label>
                <button type="submit" class="dm-btn dm-btn-primary">Save profile</button>
            </form>
        </section>

        <section class="dm-card dm-qcard" aria-label="Change password" style="border-left: 4px solid #d97706">
            <h2>Change password</h2>
            <form method="POST" action="{{ route('profile.password') }}" class="dm-form">
                @csrf
                <label>Current password
                    <input name="current_password" type="password" required autocomplete="current-password" class="dm-input">
                </label>
                <label>New password (minimum 8 characters)
                    <input name="password" type="password" required minlength="8" autocomplete="new-password" class="dm-input">
                </label>
                <label>New password again
                    <input name="password_confirmation" type="password" required minlength="8" autocomplete="new-password" class="dm-input">
                </label>
                <button type="submit" class="dm-btn dm-btn-primary">Change password</button>
            </form>
        </section>
    </div>
</x-filament-panels::page>
