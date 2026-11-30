<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An employee's personal file: who they are and where they work now. History and lists (family,
 * education, experience) are in the child tables. Linked to the master data by id; imported by code.
 */
class Employee extends Model
{
    use SoftDeletes;

    public const GENDERS = ['male', 'female', 'other'];

    public const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    public const MARITAL_STATUSES = ['single', 'married', 'divorced', 'widowed'];

    public const NATURES = ['probation', 'permanent', 'contract'];

    public const STATUSES = ['active', 'inactive', 'resigned', 'terminated', 'retired'];

    protected $fillable = [
        'employee_id', 'employee_code', 'user_id',
        'full_name', 'name_bn', 'father_name', 'mother_name', 'photo_path',
        'date_of_birth', 'gender', 'blood_group', 'marital_status', 'religion', 'nationality',
        'designation_id', 'department_id', 'section_id', 'unit_id', 'cost_center_id', 'grade_id',
        'employee_category_id', 'employment_type_id', 'reporting_to_id',
        'employment_nature', 'joining_date', 'confirmation_date', 'status',
        'hr_verified_at', 'hr_verified_by', 'admin_verified_at', 'admin_verified_by',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'joining_date' => 'date',
        'confirmation_date' => 'date',
        'hr_verified_at' => 'datetime',
        'admin_verified_at' => 'datetime',
    ];

    /** The system-made id, EMP-<joining year>-<number>, e.g. EMP-2025-00125. */
    public function makeEmployeeId(): string
    {
        $year = ($this->joining_date ?? now())->format('Y');

        return sprintf('EMP-%s-%05d', $year, $this->getKey());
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

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class)->withTrashed();
    }

    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class)->withTrashed();
    }

    public function employeeCategory(): BelongsTo
    {
        return $this->belongsTo(EmployeeCategory::class)->withTrashed();
    }

    public function employmentType(): BelongsTo
    {
        return $this->belongsTo(EmploymentType::class)->withTrashed();
    }

    public function reportingTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reporting_to_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function identification(): HasOne
    {
        return $this->hasOne(EmployeeIdentification::class);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(EmployeeAddress::class);
    }

    public function familyMembers(): HasMany
    {
        return $this->hasMany(EmployeeFamilyMember::class)->orderBy('sort')->orderBy('id');
    }

    public function educations(): HasMany
    {
        return $this->hasMany(EmployeeEducation::class)->orderBy('sort')->orderBy('id');
    }

    public function experiences(): HasMany
    {
        return $this->hasMany(EmployeeExperience::class)->orderBy('sort')->orderBy('id');
    }
}
