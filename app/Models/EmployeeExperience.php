<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A previous employer. */
class EmployeeExperience extends Model
{
    protected $fillable = ['employee_id', 'organization', 'designation', 'from_date', 'to_date', 'leaving_reason', 'sort'];

    protected $casts = [
        'from_date' => 'date',
        'to_date' => 'date',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
