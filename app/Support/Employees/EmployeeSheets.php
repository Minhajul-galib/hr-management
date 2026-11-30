<?php

namespace App\Support\Employees;

use App\Models\Employee;
use App\Models\EmployeeFamilyMember;

/**
 * The layout of the employee import workbook, in ONE place: which sheets there are, which columns each
 * has, which of them are required, what they accept and how the template's sample rows look. The
 * importer, the template and its instructions sheet all read this, so they cannot disagree.
 *
 * One upload carries everything: the Employees sheet (one row per employee) and, optionally, Family,
 * Education and Experience (several rows per employee, tied to the employee by Employee Code). Every
 * link to a master is written as a NAME (Department, Designation, Unit ...). A sheet or column that is not there is simply skipped, so whatever the old system
 * has can be imported now and the rest added later.
 *
 * "Required" means required to ADD an employee. A blank cell on an existing employee keeps what is
 * saved. Anything not marked required is optional.
 *
 * Column types: text, date, enum (`values`), lookup (`lookup`: a master record), employee (another employee),
 * yesno, int, decimal.
 *
 * Links to master data are written as the NAME people know (Human Resources, Senior Executive), never as the
 * system's own code: the importer matches the text to a master record (by name, short name, or a code if one is
 * given), and whatever it cannot match is shown for the person to fix before anything is saved (see
 * MasterMatcher). `lookup.names` are the master's columns a name is compared with.
 */
final class EmployeeSheets
{
    public const EMPLOYEES = 'Employees';

    public const FAMILY = 'Family';

    public const EDUCATION = 'Education';

    public const EXPERIENCE = 'Experience';

    /** Template rows whose Employee Code starts with this are examples: skipped on import. */
    public const SAMPLE_PREFIX = 'SAMPLE';

    /** Sheets other than Employees need an employee to hang their rows on. */
    public const CHILDREN = [self::FAMILY, self::EDUCATION, self::EXPERIENCE];

    /** @return list<string> */
    public static function names(): array
    {
        return [self::EMPLOYEES, ...self::CHILDREN];
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            self::EMPLOYEES => [
                'description' => 'One row per employee: who they are, where they work and their ID numbers and addresses.',
                'columns' => [
                    self::col('employee_code', 'Employee Code', 'code', required: true, aliases: ['code', 'emp_code', 'employee_no', 'emp_no', 'employee_number'],
                        help: 'The code the employee has in the old system. Letters, numbers and - _ . / only, no spaces. It is how rows are matched: a new code adds an employee, an existing code updates that employee.',
                        examples: ['SAMPLE-1', 'SAMPLE-2']),
                    self::col('full_name', 'Full Name', 'text', required: true, aliases: ['name', 'employee_name', 'name_english'], examples: ['Md. Rashedul Islam', 'Fatema Akter']),
                    self::col('name_bn', 'Name (Bangla)', 'text', aliases: ['bangla_name', 'name_bangla', 'name_bn'], examples: ['মোঃ রাশেদুল ইসলাম', '']),
                    self::col('father_name', "Father's Name", 'text', aliases: ['father', 'fathers_name'], examples: ['Md. Abdul Karim', '']),
                    self::col('mother_name', "Mother's Name", 'text', aliases: ['mother', 'mothers_name'], examples: ['Mrs. Rashida Begum', '']),
                    self::col('date_of_birth', 'Date of Birth', 'date', aliases: ['dob', 'birth_date', 'birthday'], examples: ['15-06-1992', '']),
                    self::col('gender', 'Gender', 'enum', values: Employee::GENDERS, aliases: ['sex'], examples: ['Male', 'Female']),
                    self::col('blood_group', 'Blood Group', 'enum', values: Employee::BLOOD_GROUPS, examples: ['B+', '']),
                    self::col('marital_status', 'Marital Status', 'enum', values: Employee::MARITAL_STATUSES, aliases: ['marital'], examples: ['Married', '']),
                    self::col('religion', 'Religion', 'text', examples: ['Islam', '']),
                    self::col('nationality', 'Nationality', 'text', examples: ['Bangladeshi', '']),

                    self::col('department', 'Department', 'lookup', required: true, aliases: ['department_code', 'department_name', 'dept', 'dept_code', 'dept_name'],
                        lookup: ['table' => 'departments', 'column' => 'code', 'names' => ['name', 'short_name'], 'label' => 'department', 'page' => 'Master Data > Departments'], examples: ['Human Resources', 'Merchandising']),
                    self::col('designation', 'Designation', 'lookup', required: true, aliases: ['designation_code', 'designation_title', 'designation_name', 'job_title', 'position'],
                        lookup: ['table' => 'designations', 'column' => 'code', 'names' => ['title'], 'label' => 'designation', 'page' => 'Master Data > Designations'], examples: ['Senior Executive', 'Merchandiser']),
                    self::col('section', 'Section', 'lookup', aliases: ['section_code', 'section_name'],
                        lookup: ['table' => 'sections', 'column' => 'code', 'names' => ['name'], 'label' => 'section', 'page' => 'Master Data > Sections'], examples: ['HR Operations', '']),
                    self::col('unit', 'Unit', 'lookup', aliases: ['unit_code', 'unit_name', 'branch', 'unit_branch', 'branch_code'],
                        lookup: ['table' => 'units', 'column' => 'unit_code', 'names' => ['name', 'short_form'], 'label' => 'unit', 'page' => 'Master Data > Units'], examples: ['Head Office', 'Chittagong Factory']),
                    self::col('cost_center', 'Cost Center', 'lookup', aliases: ['cost_center_code', 'cost_center_name', 'cc_code'],
                        lookup: ['table' => 'cost_centers', 'column' => 'code', 'names' => ['name'], 'label' => 'cost center', 'page' => 'Master Data > Cost Centers'], examples: ['Head Office Administration', '']),
                    self::col('grade', 'Grade', 'lookup', aliases: ['grade_code', 'grade_no'],
                        help: 'The grade number, e.g. 301.',
                        lookup: ['table' => 'grades', 'column' => 'code', 'names' => ['name'], 'label' => 'grade', 'page' => 'Master Data > Grades & Pay Scales'], examples: ['301', '']),
                    self::col('employee_category', 'Employee Category', 'lookup', aliases: ['employee_category_code', 'category', 'category_code'],
                        lookup: ['table' => 'employee_categories', 'column' => 'code', 'names' => ['name'], 'label' => 'employee category', 'page' => 'Master Data > Employee Categories'], examples: ['Officer', '']),
                    self::col('employment_type', 'Employment Type', 'lookup', aliases: ['employment_type_code', 'type', 'type_code'],
                        lookup: ['table' => 'employment_types', 'column' => 'code', 'names' => ['name'], 'label' => 'employment type', 'page' => 'Master Data > Employment Types'], examples: ['Full Time', '']),
                    self::col('reporting_to', 'Reporting To', 'employee', aliases: ['reporting_to_employee_code', 'reports_to', 'supervisor', 'manager', 'manager_code', 'manager_name'],
                        help: 'The manager: their Employee Code or their full name. The manager may be in the same file.', examples: ['SAMPLE-2', '']),

                    self::col('employment_nature', 'Employment Nature', 'enum', values: Employee::NATURES, aliases: ['nature'], examples: ['Permanent', '']),
                    self::col('joining_date', 'Joining Date', 'date', required: true, aliases: ['doj', 'date_of_joining', 'join_date'], examples: ['25-01-2025', '']),
                    self::col('confirmation_date', 'Confirmation Date', 'date', aliases: ['confirm_date', 'date_of_confirmation'], examples: ['25-07-2025', '']),
                    self::col('status', 'Status', 'enum', values: Employee::STATUSES, help: 'Empty means active for a new employee.', examples: ['Active', '']),

                    self::col('nid_no', 'NID Number', 'text', aliases: ['nid', 'national_id', 'nid_no'], text: true, examples: ['1992345678901', '']),
                    self::col('birth_certificate_no', 'Birth Certificate No', 'text', aliases: ['birth_certificate', 'birth_cert_no'], text: true, examples: ['', '']),
                    self::col('passport_no', 'Passport Number', 'text', aliases: ['passport'], text: true, examples: ['A01234567', '']),
                    self::col('tin_no', 'TIN Number', 'text', aliases: ['tin'], text: true, examples: ['987654321234', '']),
                    self::col('driving_license_no', 'Driving License No', 'text', aliases: ['driving_license', 'license_no'], text: true, examples: ['', '']),

                    ...self::addressColumns('present', 'Present'),
                    ...self::addressColumns('permanent', 'Permanent'),
                ],
            ],

            self::FAMILY => [
                'description' => 'One row per family member. An employee may have several rows. Skip the sheet if the old system has none.',
                'columns' => [
                    self::col('employee_code', 'Employee Code', 'employee', required: true, aliases: ['code', 'emp_code'], help: 'Whose family member this is.', examples: ['SAMPLE-1', 'SAMPLE-1']),
                    self::col('relation', 'Relation', 'enum', required: true, values: EmployeeFamilyMember::RELATIONS, aliases: ['relationship'], examples: ['Spouse', 'Child']),
                    self::col('name', 'Name', 'text', required: true, aliases: ['member_name', 'full_name'], examples: ['Mrs. Sultana Islam', 'Ayan Islam']),
                    self::col('occupation', 'Occupation', 'text', examples: ['Teacher', '']),
                    self::col('mobile', 'Mobile Number', 'text', aliases: ['mobile', 'phone'], text: true, examples: ['01712345678', '']),
                    self::col('nid_no', 'NID Number', 'text', aliases: ['nid'], text: true, examples: ['', '']),
                    self::col('date_of_birth', 'Date of Birth', 'date', aliases: ['dob'], examples: ['', '12-03-2019']),
                    self::col('is_nominee', 'Nominee', 'yesno', aliases: ['is_nominee'], help: 'Yes if this person is named as a nominee.', examples: ['Yes', 'No']),
                    self::col('nominee_share', 'Nominee Share %', 'decimal', aliases: ['share', 'nominee_share', 'share_percent'], help: 'Only for nominees: a number from 0 to 100.', examples: ['100', '']),
                ],
            ],

            self::EDUCATION => [
                'description' => 'One row per degree or certificate. An employee may have several rows.',
                'columns' => [
                    self::col('employee_code', 'Employee Code', 'employee', required: true, aliases: ['code', 'emp_code'], examples: ['SAMPLE-1', 'SAMPLE-1']),
                    self::col('degree', 'Degree', 'text', required: true, aliases: ['exam', 'degree_name', 'qualification'], examples: ['MBA', 'BBA']),
                    self::col('institution', 'Institution', 'text', aliases: ['school_college', 'college'], examples: ['University of Dhaka', 'National University']),
                    self::col('board_university', 'Board/University', 'text', aliases: ['board', 'university', 'board_university'], examples: ['DU', 'NU']),
                    self::col('passing_year', 'Passing Year', 'int', aliases: ['year', 'passing_year'], examples: ['2018', '2014']),
                    self::col('result', 'Result', 'text', aliases: ['gpa', 'cgpa', 'grade_result'], examples: ['3.60', '3.25']),
                    self::col('result_scale', 'Result Out Of', 'decimal', aliases: ['out_of', 'scale', 'result_scale'], help: 'The top of the scale when the result is a GPA, e.g. 4.00 or 5.00. Empty for a division or class.', examples: ['4.00', '4.00']),
                ],
            ],

            self::EXPERIENCE => [
                'description' => 'One row per previous employer. An employee may have several rows. Service at this company comes from the Joining Date, so do not repeat it here.',
                'columns' => [
                    self::col('employee_code', 'Employee Code', 'employee', required: true, aliases: ['code', 'emp_code'], examples: ['SAMPLE-1', 'SAMPLE-1']),
                    self::col('organization', 'Organization', 'text', required: true, aliases: ['company', 'employer', 'organisation'], examples: ['ABC Ltd.', 'XYZ Group']),
                    self::col('designation', 'Designation', 'text', aliases: ['position', 'job_title'], examples: ['Executive (HR)', 'HR Officer']),
                    self::col('from_date', 'From', 'date', aliases: ['from_date', 'start_date', 'joined'], examples: ['01-01-2022', '01-07-2019']),
                    self::col('to_date', 'To', 'date', aliases: ['to_date', 'end_date', 'left'], examples: ['24-01-2025', '31-12-2021']),
                    self::col('leaving_reason', 'Leaving Reason', 'text', aliases: ['reason', 'reason_for_leaving'], examples: ['', 'Better opportunity']),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function sheet(string $name): array
    {
        return self::all()[$name];
    }

    /**
     * @param  list<string>  $values  The accepted values of an enum, as stored.
     * @param  list<string>  $aliases  Other headings the old system may use (compared without case, spaces or symbols).
     * @param  array{table: string, column: string, label: string, page: string}|null  $lookup
     * @param  list<string>  $examples  The two sample rows' cells.
     * @return array<string, mixed>
     */
    private static function col(
        string $key,
        string $heading,
        string $type,
        bool $required = false,
        array $values = [],
        array $aliases = [],
        ?array $lookup = null,
        ?string $help = null,
        bool $text = false,
        array $examples = ['', ''],
    ): array {
        return compact('key', 'heading', 'type', 'required', 'values', 'aliases', 'lookup', 'help', 'text', 'examples');
    }

    /** @return list<array<string, mixed>> */
    private static function addressColumns(string $prefix, string $label): array
    {
        $examples = $prefix === 'present'
            ? ['House # 12, Road # 3', 'Mirpur', 'Mirpur', 'Dhaka', 'Bangladesh']
            : ['House # 12, Road # 3', 'Mirpur', 'Mirpur', 'Dhaka', 'Bangladesh'];

        $parts = [
            ['village_road', 'Village/Road'],
            ['post_office', 'Post Office'],
            ['police_station', 'Police Station'],
            ['district', 'District'],
            ['country', 'Country'],
        ];

        return array_map(
            fn (array $part, int $i) => self::col("{$prefix}_{$part[0]}", "{$label} {$part[1]}", 'text', examples: [$examples[$i], '']),
            $parts,
            array_keys($parts),
        );
    }

    /** A heading without case, spaces or symbols, so "Father's Name" and "fathers name" are the same. */
    public static function normalise(string $heading): string
    {
        return preg_replace('/[^a-z0-9]+/', '', mb_strtolower(trim($heading, " \t\n\r\0\x0B*"))) ?? '';
    }
}
