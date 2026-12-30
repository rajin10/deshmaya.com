<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\StaffRole;
use App\Services\PresenceService;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;

#[Fillable(['name', 'email', 'password', 'role', 'employee_code', 'designation', 'photo_path', 'phone', 'is_active', 'dashboard_options'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'role' => StaffRole::class,
            'is_active' => 'boolean',
            'dashboard_options' => 'array',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // Deactivated accounts lose dashboard access immediately.
        // (is_active defaults to true; null-safe for pre-migration rows.)
        if ($this->is_active === false) {
            return false;
        }

        if ($panel->getId() === 'admin') {
            return (bool) $this->is_admin;
        }

        // OM / admin can open Sales + BD + Quality to check their dashboards.
        // V123: admin er role sales/bd/quality ba null holeo
        // operation-manager panel khulbe — na hole owner nijer
        // dashboard thekei lock-out (role panelId-i ekmatro poth chilo).
        if (in_array($panel->getId(), ['operation-manager', 'sales-manager', 'business-development', 'quality-export', 'team'], true)
            && ($this->is_admin || $this->isOperationManager())) {
            return true;
        }

        return $this->role?->panelId() === $panel->getId();
    }

    /** Own dashboard path after the single /sync login. */
    public function dashboardPath(): string
    {
        return match ($this->role?->panelId()) {
            'sales-manager' => '/sales',
            'business-development' => '/business-development',
            'quality-export' => '/quality-export',
            'team' => '/team',
            'operation-manager' => '/operations',
            default => $this->is_admin ? '/admin' : '/operations',
        };
    }

    public function presence(): HasOne
    {
        return $this->hasOne(UserPresence::class);
    }

    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class);
    }

    public function assignedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'assigned_to');
    }

    public function conversations(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Conversation::class, 'conversation_participants')
            ->withPivot(['role', 'last_read_at'])->withTimestamps();
    }

    public function sentMessages(): HasMany
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function dailyUpdates(): HasMany
    {
        return $this->hasMany(DailyUpdate::class);
    }

    public function approvalRequests(): HasMany
    {
        return $this->hasMany(ApprovalRequest::class, 'requester_id');
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function overtimeRequests(): HasMany
    {
        return $this->hasMany(OvertimeRequest::class);
    }

    /** Effective presence: online | idle | away | offline | starting. */
    public function presenceStatus(): string
    {
        return app(PresenceService::class)->statusFor($this);
    }

    public function lastSeenLabel(): string
    {
        return app(PresenceService::class)->lastSeenLabel($this);
    }

    public function isOperationManager(): bool
    {
        return $this->role === StaffRole::OperationManager;
    }

    /** Designation shown on the role card; falls back to the role label. */
    public function designationLabel(): string
    {
        return $this->designation ?: ($this->role?->label() ?? 'Team Member');
    }

    /** Initials for the avatar fallback when no photo is set. */
    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->name)) ?: [];
        $letters = array_map(fn (string $part) => mb_strtoupper(mb_substr($part, 0, 1)), array_slice($parts, 0, 2));

        return implode('', $letters) ?: 'DM';
    }

    /**
     * Read a dashboard option: per-user override first, then the role
     * default from config/dashboard.php, then the given default.
     * Dot notation supported, e.g. dashboardOption('sidebar.money').
     */
    public function dashboardOption(string $key, mixed $default = null): mixed
    {
        $options = $this->dashboard_options ?? [];

        if (Arr::has($options, $key)) {
            return Arr::get($options, $key);
        }

        $roleDefault = $this->role
            ? config("dashboard.defaults.{$this->role->value}.{$key}")
            : null;

        return $roleDefault ?? $default;
    }

    /**
     * Whether a sidebar item is visible for this user. Operation Manager
     * sees everything unless explicitly switched off in their own options;
     * other roles follow their role default, overridable per user by OM.
     */
    public function sidebarItemVisible(string $group, string $item): bool
    {
        $override = Arr::get($this->dashboard_options ?? [], "sidebar.{$group}");

        if (is_bool($override)) {
            return $override;
        }

        if (is_array($override)) {
            return in_array($item, $override, true);
        }

        if ($this->isOperationManager()) {
            return true;
        }

        $roleItems = $this->role
            ? config("dashboard.defaults.{$this->role->value}.sidebar.{$group}", [])
            : [];

        return $roleItems === '*' || (is_array($roleItems) && in_array($item, $roleItems, true));
    }
}
