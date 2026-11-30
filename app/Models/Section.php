<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A section inside a department, e.g. "HR Operations" in Human Resources. */
class Section extends Model
{
    use SoftDeletes;

    protected $fillable = ['code', 'name', 'department_id', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }
}
