<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reusable daily/recurring task shape per role (Step 5). */
class TaskTemplate extends Model
{
    protected $fillable = ['name', 'role', 'brief', 'checklist', 'assets', 'is_active'];

    protected function casts(): array
    {
        return ['checklist' => 'array', 'assets' => 'array', 'is_active' => 'boolean'];
    }
}
