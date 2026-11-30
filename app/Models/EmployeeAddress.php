<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeAddress extends Model
{
    public const PRESENT = 'present';

    public const PERMANENT = 'permanent';

    protected $fillable = ['employee_id', 'type', 'village_road', 'post_office', 'police_station', 'district', 'country'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
