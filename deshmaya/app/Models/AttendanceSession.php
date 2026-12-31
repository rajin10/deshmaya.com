<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One attendance day per person (dashboard Step 4).
 * Attendance (check-in/hours) is separate from presence (heartbeat).
 */
class AttendanceSession extends Model
{
    public const PRESENT = 'present';
    public const LATE = 'late';
    public const ABSENT = 'absent';
    public const LEAVE = 'leave';
    public const HALF_DAY = 'half_day';

    protected $fillable = [
        'user_id', 'work_date', 'check_in_at', 'check_out_at', 'status',
        'late_minutes', 'worked_minutes', 'break_minutes',
        'overtime_minutes', 'note', 'corrected_by', 'correction_reason',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'check_in_at' => 'datetime',
            'check_out_at' => 'datetime',
            'late_minutes' => 'integer',
            'worked_minutes' => 'integer',
            'break_minutes' => 'integer',
            'overtime_minutes' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(AttendanceBreak::class);
    }

    public function intervals(): HasMany
    {
        return $this->hasMany(AttendanceInterval::class)->orderBy('check_in_at')->orderBy('id');
    }

    public function isCheckedIn(): bool
    {
        return $this->check_in_at !== null && $this->check_out_at === null;
    }

    public function openBreak(): ?AttendanceBreak
    {
        return $this->breaks()->whereNull('ended_at')->latest('started_at')->first();
    }

    /** "6h 24m" style label for a minute count. */
    public static function hoursLabel(int $minutes): string
    {
        return intdiv($minutes, 60).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m';
    }
}
