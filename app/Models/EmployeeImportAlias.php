<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A remembered "this text means that master record" from an employee import. See the migration. */
class EmployeeImportAlias extends Model
{
    protected $fillable = ['field', 'scope_id', 'alias', 'original', 'target_id', 'created_by'];
}
