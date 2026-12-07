<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One finished stage of an employee's life at the company: the post held from one date to another and how it
 * ended. The stage the employee is in now is not a row: see Employee::lifeCycle().
 *
 * Experience (EmployeeExperience) is the other history: previous employers, BEFORE joining.
 */
class EmployeeLifeCycle extends Model
{
    /** How a stage ended: the move that took the employee out of it. */
    public const ENDED_BY = ['promotion', 'transfer', 'demotion', 'other'];

    /** What the page calls the life cycle until the company renames it (System Settings). */
    public const DEFAULT_LABEL = 'Clifton Life Cycle';

    /** The setting that holds the company's own name for it. */
    public const LABEL_SETTING = 'employee_life_cycle_label';

    protected $fillable = [
        'employee_id', 'from_date', 'to_date',
        'designation_id', 'department_id', 'section_id', 'unit_id', 'grade_id',
        'ended_by', 'remarks', 'sort',
    ];

    protected $casts = [
        'from_date' => 'date',
        'to_date' => 'date',
    ];

    /** The company's name for the life cycle: "Clifton Life Cycle" unless it was renamed in System Settings. */
    public static function label(): string
    {
        $label = trim((string) Setting::get(self::LABEL_SETTING, ''));

        return $label !== '' ? $label : self::DEFAULT_LABEL;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class)->withTrashed();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class)->withTrashed();
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class)->withTrashed();
    }

    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class)->withTrashed();
    }
}
