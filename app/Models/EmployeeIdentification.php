<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The sensitive numbers of one employee. Shown only to roles given `view employee identification`. */
class EmployeeIdentification extends Model
{
    protected $fillable = ['employee_id', 'nid_no', 'birth_certificate_no', 'passport_no', 'tin_no', 'driving_license_no'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
