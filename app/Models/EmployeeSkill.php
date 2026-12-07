<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A skill of an employee: its name, the year it was achieved, and the level the person has reached. */
class EmployeeSkill extends Model
{
    /** From the lowest to the highest. */
    public const LEVELS = ['beginner', 'intermediate', 'advanced', 'expert'];

    protected $fillable = ['employee_id', 'name', 'achieved_year', 'level', 'sort'];

    protected $casts = [
        'achieved_year' => 'integer',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
