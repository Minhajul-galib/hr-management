<?php

namespace App\Support\Employees;

use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\EmployeeEducation;
use App\Models\EmployeeExperience;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeIdentification;
use App\Models\EmployeeLifeCycle;
use App\Models\EmployeeSkill;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Saves what the Add / Edit Employee form sends (already validated by EmployeeRequest): the employee, the
 * ID numbers, the two addresses, and the family, education, experience, skills and life cycle lists, all or nothing.
 *
 * A part that is not in the data is left as it is. That is how a role that may not see NID saves the form
 * without touching the numbers it never saw. A list that IS in the data is what the employee has afterwards:
 * rows with an `id` are updated, rows without one are added, and the saved rows that are not in the list are
 * removed.
 */
final class EmployeeWriter
{
    private const EMPLOYEE_FIELDS = [
        'employee_code', 'full_name', 'name_bn', 'father_name', 'mother_name', 'date_of_birth', 'gender', 'blood_group',
        'marital_status', 'religion', 'nationality', 'designation_id', 'department_id', 'section_id', 'unit_id',
        'cost_center_id', 'grade_id', 'employee_category_id', 'employment_type_id', 'reporting_to_id',
        'employment_nature', 'joining_date', 'confirmation_date', 'status',
    ];

    private const ADDRESS_FIELDS = ['village_road', 'post_office', 'police_station', 'district', 'country'];

    private const LISTS = [
        'family' => [EmployeeFamilyMember::class, 'familyMembers', ['relation', 'name', 'occupation', 'mobile', 'nid_no', 'date_of_birth', 'is_nominee', 'nominee_share']],
        'education' => [EmployeeEducation::class, 'educations', ['degree', 'institution', 'board_university', 'passing_year', 'result', 'result_scale']],
        'experience' => [EmployeeExperience::class, 'experiences', ['organization', 'designation', 'from_date', 'to_date', 'leaving_reason']],
        'skills' => [EmployeeSkill::class, 'skills', ['name', 'achieved_year', 'level']],
        // The stages of the life cycle that have ended; the stage the employee is in now is made from their own post.
        'life_cycle' => [EmployeeLifeCycle::class, 'lifeCycles', ['from_date', 'to_date', 'designation_id', 'department_id', 'section_id', 'unit_id', 'grade_id', 'ended_by', 'remarks']],
    ];

    /**
     * @param  Employee|null  $employee  The employee to change, or null to add one.
     * @param  array<string, mixed>  $data  The validated form.
     */
    public function save(?Employee $employee, array $data, ?int $userId): Employee
    {
        return DB::transaction(function () use ($employee, $data, $userId) {
            $values = Arr::only($data, self::EMPLOYEE_FIELDS);

            if ($employee === null) {
                $employee = Employee::create($values + ['created_by' => $userId, 'updated_by' => $userId]);
                // The system's own id, made from the joining year and the row number (the code is the ERP's).
                $employee->forceFill(['employee_id' => $employee->makeEmployeeId()])->saveQuietly();
            } else {
                $employee->fill($values + ['updated_by' => $userId])->save();
            }

            if (array_key_exists('identification', $data)) {
                $this->identification($employee, (array) $data['identification']);
            }
            foreach ([EmployeeAddress::PRESENT, EmployeeAddress::PERMANENT] as $type) {
                if (array_key_exists("{$type}_address", $data)) {
                    $this->address($employee, $type, (array) $data["{$type}_address"]);
                }
            }
            foreach (self::LISTS as $key => [$class, $relation, $columns]) {
                if (array_key_exists($key, $data)) {
                    $this->syncList($employee, $key, $class, $relation, $columns, (array) $data[$key]);
                }
            }

            return $employee;
        });
    }

    /**
     * The codes of the other employees that have the same NID. Not an error (real data has it), but worth telling.
     *
     * @return list<string>
     */
    public function sameNid(Employee $employee): array
    {
        $nid = $employee->identification()->value('nid_no');
        if ($nid === null || $nid === '') {
            return [];
        }

        return DB::table('employee_identifications as i')
            ->join('employees as e', 'e.id', '=', 'i.employee_id')
            ->where('i.nid_no', $nid)
            ->where('e.id', '!=', $employee->id)
            ->whereNull('e.deleted_at')
            ->orderBy('e.employee_code')
            ->pluck('e.employee_code')
            ->all();
    }

    /** @param  array<string, mixed>  $values */
    private function identification(Employee $employee, array $values): void
    {
        $values = Arr::only($values, ['nid_no', 'birth_certificate_no', 'passport_no', 'tin_no', 'driving_license_no']);
        $existing = $employee->identification;

        if ($existing === null && ! $this->hasValue($values)) {
            return; // nothing to keep, nothing to save
        }

        EmployeeIdentification::updateOrCreate(['employee_id' => $employee->id], $values);
    }

    /** @param  array<string, mixed>  $values */
    private function address(Employee $employee, string $type, array $values): void
    {
        $values = Arr::only($values, self::ADDRESS_FIELDS);
        $existing = $employee->addresses()->where('type', $type)->first();

        if (! $this->hasValue($values)) {
            $existing?->delete();

            return;
        }

        EmployeeAddress::updateOrCreate(['employee_id' => $employee->id, 'type' => $type], $values);
    }

    /**
     * @param  class-string<Model>  $class
     * @param  list<string>  $columns
     * @param  list<array<string, mixed>>  $rows
     */
    private function syncList(Employee $employee, string $key, string $class, string $relation, array $columns, array $rows): void
    {
        $saved = $employee->{$relation}()->get()->keyBy('id');
        $kept = [];

        foreach (array_values($rows) as $position => $row) {
            if ($key === 'family') {
                // A share belongs to a nominee only.
                $row['is_nominee'] = (bool) ($row['is_nominee'] ?? false);
                $row['nominee_share'] = $row['is_nominee'] ? ($row['nominee_share'] ?? null) : null;
            }

            // A column that is not in the row (a family member's NID, for a role that cannot see it) stays as saved.
            $values = Arr::only($row, $columns) + ['sort' => $position];
            $id = isset($row['id']) ? (int) $row['id'] : null;

            if ($id !== null && $saved->has($id)) {
                $saved[$id]->update($values);
                $kept[] = $id;
            } else {
                $kept[] = $class::create($values + ['employee_id' => $employee->id])->getKey();
            }
        }

        $employee->{$relation}()->whereNotIn('id', $kept)->delete();
    }

    /** @param  array<string, mixed>  $values */
    private function hasValue(array $values): bool
    {
        return collect($values)->contains(fn ($value) => $value !== null && trim((string) $value) !== '');
    }
}
