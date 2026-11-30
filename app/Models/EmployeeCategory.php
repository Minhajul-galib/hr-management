<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Officer, Staff, Worker ... Not the same thing as a DesignationCategory (Merchandising, General ...),
 * which groups job titles; this groups employees.
 */
class EmployeeCategory extends Model
{
    use SoftDeletes;

    protected $fillable = ['code', 'name', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
