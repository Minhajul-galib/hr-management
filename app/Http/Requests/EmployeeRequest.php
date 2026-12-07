<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeLifeCycle;
use App\Models\EmployeeSkill;
use App\Support\Employees\EmployeeImporter;
use App\Support\Employees\EmployeePermissions;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The Add Employee / Edit Employee form. The rules are the Excel import's rules (EmployeeImporter), written
 * for a form: the same required fields (Employee Code, Full Name, Department, Designation, Joining Date),
 * the same lists of allowed values, the same code pattern, and every link to a master must be a record that
 * is not in the Trash.
 *
 * NID and the other identification numbers are validated, and so saved, only for a role that may see them
 * (`view employee identification`): a role that cannot see a number cannot write it either. The same goes
 * for a family member's NID.
 */
class EmployeeRequest extends FormRequest
{
    private const MASTERS = [
        'designation_id' => ['designations', true],
        'department_id' => ['departments', true],
        'section_id' => ['sections', false],
        'unit_id' => ['units', false],
        'cost_center_id' => ['cost_centers', false],
        'grade_id' => ['grades', false],
        'employee_category_id' => ['employee_categories', false],
        'employment_type_id' => ['employment_types', false],
    ];

    /** The lists a person fills row by row, and the fields that make a row "filled in". */
    private const ROWS = [
        'family' => ['name', 'occupation', 'mobile', 'nid_no', 'date_of_birth', 'is_nominee', 'nominee_share'],
        'education' => ['degree', 'institution', 'board_university', 'passing_year', 'result', 'result_scale'],
        'experience' => ['organization', 'designation', 'from_date', 'to_date', 'leaving_reason'],
        'skills' => ['name', 'achieved_year', 'level'],
        'life_cycle' => ['from_date', 'to_date', 'designation_id', 'department_id', 'section_id', 'unit_id', 'grade_id', 'ended_by', 'remarks'],
    ];

    public function authorize(): bool
    {
        return EmployeePermissions::allows($this->user(), $this->employee() ? 'edit' : 'create');
    }

    /** The employee being edited, or null when adding one. */
    public function employee(): ?Employee
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee ? $employee : null;
    }

    /**
     * A row left completely empty is not a row: it is dropped, so a person can add a blank row and leave it.
     * A list that is not in the request at all is left alone (and so are the saved rows).
     */
    protected function prepareForValidation(): void
    {
        $filled = fn (mixed $value) => ! ($value === null || $value === false || (is_string($value) && trim($value) === ''));
        $merge = [];

        foreach (self::ROWS as $key => $fields) {
            if (! $this->has($key)) {
                continue;
            }
            $merge[$key] = array_values(array_filter(
                (array) $this->input($key),
                fn ($row) => is_array($row) && collect($fields)->contains(fn (string $field) => $filled($row[$field] ?? null)),
            ));
        }

        $this->merge($merge);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $employee = $this->employee();
        $date = ['date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'];
        $short = fn (int $max = 255) => ['nullable', 'string', 'max:'.$max];
        $own = fn (string $table) => Rule::exists($table, 'id')->where('employee_id', $employee?->id ?? 0);

        $rules = [
            'employee_code' => ['required', 'string', 'max:50', 'regex:'.EmployeeImporter::CODE_PATTERN, fn ($a, $value, Closure $fail) => $this->checkCode((string) $value, $fail)],
            'full_name' => ['required', 'string', 'max:255'],
            'name_bn' => $short(),
            'father_name' => $short(),
            'mother_name' => $short(),
            'date_of_birth' => ['nullable', ...$date, 'before_or_equal:today'],
            'gender' => ['nullable', Rule::in(Employee::GENDERS)],
            'blood_group' => ['nullable', Rule::in(Employee::BLOOD_GROUPS)],
            'marital_status' => ['nullable', Rule::in(Employee::MARITAL_STATUSES)],
            'religion' => $short(50),
            'nationality' => $short(60),

            'reporting_to_id' => ['nullable', 'integer'],
            'employment_nature' => ['nullable', Rule::in(Employee::NATURES)],
            'joining_date' => ['required', ...$date],
            'confirmation_date' => ['nullable', ...$date],
            'status' => ['required', Rule::in(Employee::STATUSES)],

            'present_address' => ['nullable', 'array'],
            'permanent_address' => ['nullable', 'array'],

            'family' => ['nullable', 'array', 'max:30'],
            'family.*.id' => ['nullable', 'integer', $own('employee_family_members')],
            'family.*.relation' => ['required', Rule::in(EmployeeFamilyMember::RELATIONS)],
            'family.*.name' => ['required', 'string', 'max:255'],
            'family.*.occupation' => $short(),
            'family.*.mobile' => $short(30),
            'family.*.date_of_birth' => ['nullable', ...$date, 'before_or_equal:today'],
            'family.*.is_nominee' => ['nullable', 'boolean'],
            'family.*.nominee_share' => ['nullable', 'numeric', 'between:0,100'],

            'education' => ['nullable', 'array', 'max:30'],
            'education.*.id' => ['nullable', 'integer', $own('employee_educations')],
            'education.*.degree' => ['required', 'string', 'max:255'],
            'education.*.institution' => $short(),
            'education.*.board_university' => $short(),
            'education.*.passing_year' => ['nullable', 'integer', 'between:1900,2100'],
            'education.*.result' => $short(30),
            'education.*.result_scale' => ['nullable', 'numeric', 'between:0,99.99'],

            'experience' => ['nullable', 'array', 'max:30'],
            'experience.*.id' => ['nullable', 'integer', $own('employee_experiences')],
            'experience.*.organization' => ['required', 'string', 'max:255'],
            'experience.*.designation' => $short(),
            'experience.*.from_date' => ['nullable', ...$date],
            'experience.*.to_date' => ['nullable', ...$date],
            'experience.*.leaving_reason' => $short(),

            // A skill: its name, the year it was achieved (not in the future) and the level reached.
            'skills' => ['nullable', 'array', 'max:50'],
            'skills.*.id' => ['nullable', 'integer', $own('employee_skills')],
            'skills.*.name' => ['required', 'string', 'max:255'],
            'skills.*.achieved_year' => ['nullable', 'integer', 'between:1900,'.now()->year],
            'skills.*.level' => ['nullable', Rule::in(EmployeeSkill::LEVELS)],

            // The stages that have ended. The stage the employee is in now is made from their own post, so a
            // stage here is over: it has both dates, and the end is not in the future.
            'life_cycle' => ['nullable', 'array', 'max:30'],
            'life_cycle.*.id' => ['nullable', 'integer', $own('employee_life_cycles')],
            'life_cycle.*.from_date' => ['required', ...$date],
            'life_cycle.*.to_date' => ['required', ...$date, 'before_or_equal:today'],
            'life_cycle.*.ended_by' => ['nullable', Rule::in(EmployeeLifeCycle::ENDED_BY)],
            'life_cycle.*.remarks' => $short(),
            'life_cycle.*.designation_id' => $this->stageMaster('designations', 'designation_id'),
            'life_cycle.*.department_id' => $this->stageMaster('departments', 'department_id'),
            'life_cycle.*.section_id' => $this->stageMaster('sections', 'section_id'),
            'life_cycle.*.unit_id' => $this->stageMaster('units', 'unit_id'),
            'life_cycle.*.grade_id' => $this->stageMaster('grades', 'grade_id'),
        ];

        foreach (self::MASTERS as $field => [$table, $required]) {
            $rules[$field] = $this->master($table, $employee?->{$field}, $required);
        }

        foreach (['village_road', 'post_office', 'police_station', 'district', 'country'] as $part) {
            $rules["present_address.{$part}"] = $short();
            $rules["permanent_address.{$part}"] = $short();
        }

        // Only a role that may see these numbers may write them.
        if (EmployeePermissions::mayViewIdentification($this->user())) {
            $rules['identification'] = ['nullable', 'array'];
            foreach (['nid_no', 'birth_certificate_no', 'passport_no', 'tin_no', 'driving_license_no'] as $number) {
                $rules["identification.{$number}"] = $short(50);
            }
            $rules['family.*.nid_no'] = $short(50);
        }

        return $rules;
    }

    /** The checks that compare one field with another. */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->checkRelations($validator)];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'employee_code' => 'employee code',
            'full_name' => 'full name',
            'name_bn' => 'Bangla name',
            'date_of_birth' => 'date of birth',
            'blood_group' => 'blood group',
            'marital_status' => 'marital status',
            'designation_id' => 'designation',
            'department_id' => 'department',
            'section_id' => 'section',
            'unit_id' => 'unit',
            'cost_center_id' => 'cost center',
            'grade_id' => 'grade',
            'employee_category_id' => 'employee category',
            'employment_type_id' => 'employment type',
            'reporting_to_id' => 'reporting to',
            'employment_nature' => 'employment nature',
            'joining_date' => 'joining date',
            'confirmation_date' => 'confirmation date',
            'identification.nid_no' => 'NID number',
            'identification.birth_certificate_no' => 'birth certificate number',
            'identification.passport_no' => 'passport number',
            'identification.tin_no' => 'TIN number',
            'identification.driving_license_no' => 'driving license number',
            'family.*.name' => 'name',
            'family.*.date_of_birth' => 'date of birth',
            'family.*.nid_no' => 'NID number',
            'family.*.nominee_share' => 'nominee share',
            'education.*.board_university' => 'board / university',
            'education.*.passing_year' => 'passing year',
            'education.*.result_scale' => 'result scale',
            'experience.*.from_date' => 'from date',
            'experience.*.to_date' => 'to date',
            'experience.*.leaving_reason' => 'leaving reason',
            'skills.*.name' => 'skill name',
            'skills.*.achieved_year' => 'achieved year',
            'life_cycle.*.from_date' => 'from date',
            'life_cycle.*.to_date' => 'to date',
            'life_cycle.*.ended_by' => 'ended by',
            'life_cycle.*.designation_id' => 'designation',
            'life_cycle.*.department_id' => 'department',
            'life_cycle.*.section_id' => 'section',
            'life_cycle.*.unit_id' => 'unit',
            'life_cycle.*.grade_id' => 'grade',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $messages = [
            'employee_code.regex' => 'The employee code may use letters, numbers and - _ . / only (no spaces).',
            'family.*.relation.in' => 'Choose a relation from the list.',
            'family.*.nominee_share.between' => 'The nominee share must be from 0 to 100.',
            'education.*.result_scale.between' => 'The result scale must be from 0 to 99.99, e.g. 4 or 5.',
            'skills.*.achieved_year.between' => 'The achieved year must be from 1900 to this year ('.now()->year.').',
            'skills.*.achieved_year.integer' => 'The achieved year must be a year, e.g. '.now()->year.'.',
            'skills.*.level.in' => 'Choose a level from the list.',
        ];

        foreach (['date_of_birth', 'joining_date', 'confirmation_date', 'family.*.date_of_birth', 'experience.*.from_date', 'experience.*.to_date', 'life_cycle.*.from_date', 'life_cycle.*.to_date'] as $field) {
            $messages["{$field}.date_format"] = 'Choose a valid date.';
        }
        $messages['life_cycle.*.to_date.before_or_equal'] = 'A finished stage cannot end in the future. The stage the employee is in now is filled in from their current post.';
        foreach (['designation_id', 'department_id', 'section_id', 'unit_id', 'grade_id'] as $field) {
            $messages["life_cycle.*.{$field}.integer"] = 'Choose one of the listed options.';
        }
        foreach ([...array_keys(self::MASTERS), 'reporting_to_id'] as $field) {
            $messages["{$field}.integer"] = 'Choose one of the listed options.';
        }

        return $messages;
    }

    // ----- the rules that need the database or more than one field ----------------------------

    /**
     * A link to a master record: required or not, and it must not be in the Trash, unless it is the very
     * record this employee already has (an employee keeps a department that was trashed later).
     *
     * @return list<mixed>
     */
    private function master(string $table, ?int $current, bool $required): array
    {
        return [
            'bail',
            $required ? 'required' : 'nullable',
            'integer',
            function (string $attribute, mixed $value, Closure $fail) use ($table, $current) {
                if ((int) $value !== $current && ! DB::table($table)->where('id', $value)->whereNull('deleted_at')->exists()) {
                    $fail('Choose one of the listed options.');
                }
            },
        ];
    }

    /**
     * A link to a master record from one stage of the life cycle: optional, and not in the Trash, unless it is
     * the very record that stage already has (a stage keeps a post that was trashed later).
     *
     * @return list<mixed>
     */
    private function stageMaster(string $table, string $column): array
    {
        return [
            'bail', 'nullable', 'integer',
            function (string $attribute, mixed $value, Closure $fail) use ($table, $column) {
                $row = (int) (explode('.', $attribute)[1] ?? -1);
                $stageId = (int) $this->input("life_cycle.{$row}.id");
                $saved = $stageId > 0 && $this->employee()
                    ? DB::table('employee_life_cycles')->where('id', $stageId)->where('employee_id', $this->employee()->id)->value($column)
                    : null;

                if ((int) $value !== (int) $saved && ! DB::table($table)->where('id', $value)->whereNull('deleted_at')->exists()) {
                    $fail('Choose one of the listed options.');
                }
            },
        ];
    }

    /** "E125" and "e125" are the same code; one in the Trash still holds its code. */
    private function checkCode(string $code, Closure $fail): void
    {
        $other = DB::table('employees')
            ->whereRaw('LOWER(employee_code) = ?', [mb_strtolower($code)])
            ->when($this->employee(), fn ($query, Employee $employee) => $query->where('id', '!=', $employee->id))
            ->first(['id', 'deleted_at']);

        if ($other !== null) {
            $fail($other->deleted_at !== null
                ? 'This code belongs to an employee in the Trash. Restore that employee instead.'
                : 'Another employee already has this code.');
        }
    }

    private function checkRelations(Validator $validator): void
    {
        $errors = $validator->errors();
        $employee = $this->employee();

        // A section belongs to one department.
        $sectionId = (int) $this->input('section_id');
        if ($sectionId > 0 && ! $errors->has('section_id') && ! $errors->has('department_id')) {
            $department = DB::table('sections')->where('id', $sectionId)->value('department_id');
            if ($department !== null && (int) $department !== (int) $this->input('department_id')) {
                $validator->errors()->add('section_id', 'This section belongs to another department. Choose one of this department.');
            }
        }

        // The manager exists, is not the employee, and does not make a loop (A under B under A).
        $managerId = (int) $this->input('reporting_to_id');
        if ($managerId > 0 && ! $errors->has('reporting_to_id') && $managerId !== $employee?->reporting_to_id) {
            if (! DB::table('employees')->where('id', $managerId)->whereNull('deleted_at')->exists()) {
                $validator->errors()->add('reporting_to_id', 'Choose an employee from the list.');
            } elseif ($employee !== null && $this->reportsUnder($managerId, $employee->id)) {
                $validator->errors()->add('reporting_to_id', $managerId === $employee->id
                    ? 'An employee cannot report to themself.'
                    : 'That would make a loop: that person already reports, directly or not, to this employee.');
            }
        }

        $joined = $this->input('joining_date');
        $confirmed = $this->input('confirmation_date');
        if ($joined && $confirmed && ! $errors->has('joining_date') && ! $errors->has('confirmation_date') && $confirmed < $joined) {
            $validator->errors()->add('confirmation_date', 'The confirmation date is before the joining date.');
        }

        foreach ((array) $this->input('experience', []) as $i => $row) {
            $from = $row['from_date'] ?? null;
            $to = $row['to_date'] ?? null;
            if ($from && $to && ! $errors->has("experience.{$i}.from_date") && ! $errors->has("experience.{$i}.to_date") && $to < $from) {
                $validator->errors()->add("experience.{$i}.to_date", 'The to date is before the from date.');
            }
        }

        // One skill is listed once: "Excel" twice would only repeat itself ("excel" is the same skill).
        $seen = [];
        foreach (array_values((array) $this->input('skills', [])) as $i => $row) {
            $name = mb_strtolower(trim((string) ($row['name'] ?? '')));
            if ($name === '' || $errors->has("skills.{$i}.name")) {
                continue;
            }
            if (isset($seen[$name])) {
                $validator->errors()->add("skills.{$i}.name", 'This skill is already in the list (skill '.$seen[$name].'). Change that one instead.');
            } else {
                $seen[$name] = $i + 1;
            }
        }

        $this->checkStages($validator);

        // The nominees' shares are parts of one whole.
        $total = 0.0;
        foreach ((array) $this->input('family', []) as $row) {
            if (! empty($row['is_nominee']) && is_numeric($row['nominee_share'] ?? null)) {
                $total += (float) $row['nominee_share'];
            }
        }
        if ($total > 100.0 && ! $errors->has('family')) {
            $validator->errors()->add('family', 'The nominees\' shares add up to '.rtrim(rtrim(number_format($total, 2, '.', ''), '0'), '.').'%. They cannot be more than 100%.');
        }
    }

    /**
     * The stages of the life cycle: each starts on or before it ends, none starts before the person joined, a
     * section is one of its own department, and no two overlap (a person holds one post at a time).
     */
    private function checkStages(Validator $validator): void
    {
        $errors = $validator->errors();
        $joined = $this->input('joining_date');
        $rows = array_values((array) $this->input('life_cycle', []));
        $dated = [];

        foreach ($rows as $i => $row) {
            $from = $row['from_date'] ?? null;
            $to = $row['to_date'] ?? null;
            $clean = $from && $to && ! $errors->has("life_cycle.{$i}.from_date") && ! $errors->has("life_cycle.{$i}.to_date");

            if ($clean && $to < $from) {
                $validator->errors()->add("life_cycle.{$i}.to_date", 'The to date is before the from date.');
                $clean = false;
            }
            if ($from && $joined && ! $errors->has("life_cycle.{$i}.from_date") && ! $errors->has('joining_date') && $from < $joined) {
                $validator->errors()->add("life_cycle.{$i}.from_date", 'This stage starts before the joining date. The life cycle begins when the employee joined.');
            }
            if ($clean) {
                $dated[$i] = [$from, $to];
            }

            $section = (int) ($row['section_id'] ?? 0);
            $department = (int) ($row['department_id'] ?? 0);
            if ($section > 0 && $department > 0 && ! $errors->has("life_cycle.{$i}.section_id") && ! $errors->has("life_cycle.{$i}.department_id")) {
                $owner = DB::table('sections')->where('id', $section)->value('department_id');
                if ($owner !== null && (int) $owner !== $department) {
                    $validator->errors()->add("life_cycle.{$i}.section_id", 'This section belongs to another department. Choose one of this department.');
                }
            }
        }

        // Oldest first, then each against the one before it.
        uasort($dated, fn (array $a, array $b) => strcmp($a[0], $b[0]));
        $previous = null;
        foreach ($dated as $i => [$from, $to]) {
            if ($previous !== null && $from <= $previous && ! $validator->errors()->has("life_cycle.{$i}.from_date")) {
                $validator->errors()->add("life_cycle.{$i}.from_date", 'This stage overlaps another one. A person holds one post at a time, so each stage starts after the one before it ended.');
            }
            $previous = max($previous ?? $to, $to);
        }
    }

    /** Whether $managerId is $employeeId, or reports up to them. A step limit stops a loop already in the data. */
    private function reportsUnder(int $managerId, int $employeeId): bool
    {
        $at = $managerId;
        for ($step = 0; $at !== 0 && $step < 100; $step++) {
            if ($at === $employeeId) {
                return true;
            }
            $at = (int) DB::table('employees')->where('id', $at)->value('reporting_to_id');
        }

        return false;
    }
}
