<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A parent, spouse, child or other relative; `is_nominee` marks the people named as nominees. */
class EmployeeFamilyMember extends Model
{
    public const RELATIONS = ['father', 'mother', 'spouse', 'child', 'other'];

    protected $fillable = ['employee_id', 'relation', 'name', 'occupation', 'mobile', 'nid_no', 'date_of_birth', 'is_nominee', 'nominee_share', 'sort'];

    protected $casts = [
        'date_of_birth' => 'date',
        'is_nominee' => 'boolean',
        'nominee_share' => 'decimal:2',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
