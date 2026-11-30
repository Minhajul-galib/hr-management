<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeEducation extends Model
{
    protected $table = 'employee_educations';

    protected $fillable = ['employee_id', 'degree', 'institution', 'board_university', 'passing_year', 'result', 'result_scale', 'sort'];

    protected $casts = [
        'passing_year' => 'integer',
        'result_scale' => 'decimal:2',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
