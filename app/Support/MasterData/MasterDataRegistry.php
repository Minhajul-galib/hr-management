<?php

namespace App\Support\MasterData;

use App\Models\AcrTemplate;
use App\Models\CostCenter;
use App\Models\Department;
use App\Models\Designation;
use App\Models\DesignationCategory;
use App\Models\DocumentType;
use App\Models\EmployeeCategory;
use App\Models\EmploymentType;
use App\Models\Grade;
use App\Models\LeaveType;
use App\Models\OffenceType;
use App\Models\PayScale;
use App\Models\Section;
use App\Models\Unit;
use App\Support\Payroll\Formula;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Describes every HR master-data screen: its model, form fields, table
 * columns, validation and deletion guards. One generic controller and one
 * generic Vue page render all of them from these definitions, so adding a
 * master means adding an entry here (plus a table and a model).
 *
 * A text field may set `text` (Excel keeps its column as text, for digits that are not a number).
 * Field types: text, number, textarea, select (static `options`, or a `lookup` of another
 * master), boolean, multiselect, repeater.
 * Column types: text, number, badge, boolean, count, tags, list, calculations, rate.
 *
 * A multiselect's `lookup` may add `extra` (option data for the page), and the
 * field may set `preselect_active` (tick every active option on a new record).
 * A field may set `variants` (['by' => other field's key, 'options' => [value => overrides]]):
 * the form then relabels it, and changes its limits and hints, by what the other field holds.
 * A master may set `computed`: a closure returning extra values to send with each row (a
 * `list` column shows such a list of names, a `calculations` column becomes one column per
 * calculation title), and `with`: relations to load for them.
 * `pay_scales`: the page also lists, adds and edits the salary formulas (their own controller, same
 * permissions as the master).
 * `children` / `hosted_by`: a master whose records belong to another's (Sections belong to Departments) is also managed
 * inside the owner's page. The owner names it in `children` (its rows then carry the child records, and each row opens to
 * show them, with add / edit / delete under the CHILD's own permissions); the child names the owner in `hosted_by`, so a
 * save made from the owner's page (`?return=<owner>`) comes back to it instead of the child's own screen.
 *
 * Uniqueness: every master's `code` (numbers and small letters only, see Code)
 * (or its `import.match` fields) identifies a record, has a unique index in the
 * database and is how other records will refer to it later (an employee's department code, a grade's grade type code).
 * `unique` lists any other column sets that must not repeat, compared ignoring
 * case; the form rules enforce them against saved data and the import also
 * checks them between the rows of one file. Tests check each has a unique index.
 *
 * Trash: every master's model uses SoftDeletes, so deleting moves a record to the Trash (MasterDataController
 * lists it with `?trash=1`; bulk() trashes, restores or deletes ticked rows). A trashed record keeps its code and
 * name, `in_use` blocks trashing and deleting for good, and the import refuses a code that is in the Trash.
 *
 * Optional, for masters that grow large:
 *  - `paginate`: search, filter and page on the server instead of sending every row.
 *    ['per_page' => default page size, 'search' => columns the search box looks in]
 *  - `import`: Excel import/export of the scalar fields (see MasterDataImporter).
 *    ['match' => field(s) that identify a row, 'sheet' => sheet name,
 *     'aliases' => [field => other accepted headings],
 *     'examples' => two sample rows, written into the template (and skipped on import while unchanged),
 *     'warn_duplicates' => fields that usually differ per record; a repeat is flagged but allowed]
 *    A select with a `lookup` is imported by the other master's code; a multiselect by a
 *    comma-separated list of codes (e.g. an ACR template's designations).
 */
final class MasterDataRegistry
{
    public const ACCRUAL = [
        ['value' => 'yearly', 'label' => 'Yearly (credited upfront)'],
        ['value' => 'monthly', 'label' => 'Monthly (1/12 each month)'],
        ['value' => 'none', 'label' => 'None (no periodic credit)'],
    ];

    public const SEVERITY = [
        ['value' => 'minor', 'label' => 'Minor', 'color' => 'yellow'],
        ['value' => 'major', 'label' => 'Major', 'color' => 'orange'],
        ['value' => 'gross', 'label' => 'Gross misconduct', 'color' => 'red'],
    ];

    public const MODULES = [
        ['value' => 'employee_profile', 'label' => 'Employee Profile', 'color' => 'blue'],
        ['value' => 'recruitment', 'label' => 'Recruitment', 'color' => 'purple'],
        ['value' => 'leave', 'label' => 'Leave', 'color' => 'green'],
        ['value' => 'disciplinary', 'label' => 'Disciplinary', 'color' => 'red'],
        ['value' => 'acr', 'label' => 'ACR / Performance', 'color' => 'yellow'],
        ['value' => 'payroll', 'label' => 'Payroll', 'color' => 'orange'],
        ['value' => 'separation', 'label' => 'Separation', 'color' => 'gray'],
    ];

    /** Validation messages shared by the form and the Excel import. */
    public const MESSAGES = [
        'code.regex' => Code::MESSAGE,
        'unit_code.regex' => Code::UNIT_MESSAGE,
    ];

    /** The type of a grade: whose pay scale it is. "65 Ages" covers employees aged 65 or over. */
    public const GRADE_TYPES = [
        ['value' => Grade::GROUP_MALE, 'label' => 'Group - Male', 'color' => 'blue'],
        ['value' => Grade::GROUP_FEMALE_65, 'label' => 'Group - Female or 65 Ages', 'color' => 'purple'],
        ['value' => Grade::VBL_MALE, 'label' => 'VBL - Male', 'color' => 'green'],
        ['value' => Grade::VBL_FEMALE_65, 'label' => 'VBL - Female or 65 Ages', 'color' => 'orange'],
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $definitions = null;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$definitions ??= self::build();
    }

    /** @return array<string, mixed>|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? self::standalone()[$key] ?? null;
    }

    /**
     * Masters with their own screen, routes and permissions, outside the generic page
     * (so not in all(): no generated routes, no role-matrix entry), that still use the
     * generic reviewed Excel import. Units: its page also shows each unit's users.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function standalone(): array
    {
        return ['units' => self::units()];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * What a role can be allowed to do on a master. `manage` is full access and
     * stands in for every one of these; the rest are ticked one by one in the
     * role matrix. Import and export exist only on masters with Excel support.
     */
    public const ACTIONS = ['view', 'create', 'edit', 'delete', 'import', 'export'];

    /** Holidays have their own screen, not a registry entry, but the same permissions. */
    public const HOLIDAYS = 'holidays';

    /**
     * Permission names for one master, `manage` last.
     *
     * @param  list<string>  $without  actions the master does not have
     * @return list<string>
     */
    public static function permissionsOf(string $permission, array $without = []): array
    {
        $actions = array_diff(self::ACTIONS, $without);

        return [...array_map(fn (string $action) => "{$action} {$permission}", $actions), "manage {$permission}"];
    }

    /**
     * The permissions that let someone do $action on a master: its own, or full
     * access. Route middleware and controllers both use this, so they agree.
     *
     * @return list<string>
     */
    public static function allowing(string $permission, string $action): array
    {
        return ["{$action} {$permission}", "manage {$permission}"];
    }

    /**
     * Any permission on the master at all: enough to open its screen.
     *
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    public static function opening(array $definition): array
    {
        return self::permissionsOf($definition['permission'], isset($definition['import']) ? [] : ['import', 'export']);
    }

    /** @return list<string> */
    public static function permissionNames(): array
    {
        $names = [];
        foreach (self::all() as $definition) {
            array_push($names, ...self::opening($definition));
        }

        return $names;
    }

    /** Holidays can be imported from Excel but not exported. @return list<string> */
    public static function holidayPermissionNames(): array
    {
        return self::permissionsOf(self::HOLIDAYS, without: ['export']);
    }

    /** Every master-data permission, the registry's and Holidays'. @return list<string> */
    public static function allPermissionNames(): array
    {
        return [...self::permissionNames(), ...self::holidayPermissionNames()];
    }

    /** @return list<string> */
    public static function viewPermissionNames(): array
    {
        return array_values(array_filter(
            self::permissionNames(),
            fn (string $name) => str_starts_with($name, 'view '),
        ));
    }

    /** @return array<string, mixed> */
    private static function build(): array
    {
        return [
            'departments' => [
                'label' => 'Departments',
                'singular' => 'Department',
                'description' => 'Every department of the company with its short name and code. Employees will be assigned to these.',
                'permission' => 'departments',
                'model' => Department::class,
                'title_key' => 'name',
                // Its sections are managed here too: each row opens to show them.
                'children' => 'sections',
                'with' => ['sections'],
                'order' => [['code', 'asc']],
                'paginate' => ['per_page' => 25, 'search' => ['code', 'name', 'short_name']],
                'import' => [
                    'match' => 'code',
                    'sheet' => 'Departments',
                    'aliases' => [
                        'code' => ['department_code', 'dept_code'],
                        'name' => ['name', 'department', 'dept_name'],
                        'short_name' => ['short_form', 'short', 'abbreviation'],
                        'designation_category_id' => ['designation_category', 'category', 'designation_ladder', 'ladder'],
                        'is_active' => ['status'],
                    ],
                    'examples' => [
                        ['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR', 'designation_category_id' => '', 'description' => 'Recruitment, payroll and employee relations', 'is_active' => true],
                        ['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER', 'designation_category_id' => '', 'description' => '', 'is_active' => true],
                    ],
                    'warn_duplicates' => ['short_name'],
                ],
                'unique' => [['name']],
                'columns' => [
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                    ['key' => 'name', 'label' => 'Department Name', 'type' => 'text'],
                    ['key' => 'short_name', 'label' => 'Short Name', 'type' => 'text'],
                    ['key' => 'designation_category_id', 'label' => 'Designation Category', 'type' => 'badge'],
                    // How many sections it has: only for those who may open Sections (`child`).
                    ['key' => 'sections', 'label' => 'Sections', 'type' => 'count', 'suffix' => 'sections', 'child' => true],
                    ['key' => 'description', 'label' => 'Description', 'type' => 'text', 'muted' => true],
                    self::statusColumn(),
                ],
                'fields' => [
                    self::codeField(),
                    ['key' => 'name', 'label' => 'Department Name', 'type' => 'text', 'required' => true, 'maxlength' => 255, 'placeholder' => 'e.g. Human Resources'],
                    ['key' => 'short_name', 'label' => 'Short Name', 'type' => 'text', 'required' => true, 'uppercase' => true, 'maxlength' => 50, 'placeholder' => 'e.g. HR'],
                    [
                        'key' => 'designation_category_id',
                        'label' => 'Designation Category',
                        'plural' => 'Designation Categories',
                        // The sheet's column takes the category's name (Merchandising, ...).
                        'heading' => 'Designation Category',
                        'type' => 'select',
                        'help' => 'The ladder of job titles this department follows. Its employees are counted under this category. Ladders are arranged on Designations > Categories set.',
                        'lookup' => [
                            'model' => DesignationCategory::class,
                            'label' => fn (Model $m) => $m->name,
                            'code' => 'name',
                            'order' => 'id',
                            'page' => 'Designations (Categories set)',
                            'extra' => fn (Model $m) => ['color' => $m->color()],
                        ],
                    ],
                    ['key' => 'description', 'label' => 'Description', 'type' => 'textarea', 'full' => true],
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => self::codeRules('departments', $id),
                    'name' => ['required', 'string', 'max:255', self::uniqueName(Department::class, $id, 'Department')],
                    'short_name' => ['required', 'string', 'max:50'],
                    'designation_category_id' => ['nullable', 'integer', Rule::exists('designation_categories', 'id')],
                    'description' => ['nullable', 'string', 'max:2000'],
                    'is_active' => ['boolean'],
                ],
                // Its sections, for the rows to open. Only for those who may open Sections, so the names are not sent to anyone else.
                'computed' => function (Model $department): array {
                    $may = auth()->user()?->canAny(self::opening(self::all()['sections'])) ?? false;

                    return ['sections' => $may
                        ? $department->sections->sortBy('code', SORT_NATURAL)->map(fn (Model $section) => [
                            'id' => $section->id,
                            'code' => $section->code,
                            'name' => $section->name,
                            'is_active' => (bool) $section->is_active,
                        ])->values()->all()
                        : []];
                },
                'in_use' => function (Model $department): ?string {
                    $users = $department->users()->count();
                    if ($users) {
                        return "{$users} user(s) are assigned to it";
                    }

                    $sections = $department->sections()->count();

                    return $sections ? "{$sections} section(s) belong to it" : null;
                },
            ],

            'designations' => [
                'label' => 'Designations',
                'singular' => 'Designation',
                'description' => '', // no text under the page title
                'permission' => 'designations',
                'model' => Designation::class,
                'title_key' => 'title',
                'order' => [['serial', 'asc'], ['code', 'asc']],
                'import' => [
                    'match' => 'code',
                    'sheet' => 'Designations',
                    'aliases' => [
                        'code' => ['designation_code'],
                        'title' => ['designation', 'name', 'job_title'],
                        'serial' => ['serial_no', 'sl', 'order', 'seniority'],
                        'is_active' => ['status'],
                    ],
                    'examples' => [
                        ['code' => '201', 'title' => 'Managing Director', 'serial' => 1, 'is_active' => true],
                        ['code' => '202', 'title' => 'Senior Executive', 'serial' => 12, 'is_active' => true],
                    ],
                    'warn_duplicates' => ['title'],
                ],
                'columns' => [
                    ['key' => 'serial', 'label' => 'Serial', 'type' => 'number'],
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                    ['key' => 'title', 'label' => 'Title', 'type' => 'text'],
                    self::statusColumn(),
                ],
                'fields' => [
                    self::codeField(),
                    ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true],
                    ['key' => 'serial', 'label' => 'Serial', 'type' => 'number', 'required' => true, 'default' => 0, 'min' => 0, 'step' => 1, 'help' => 'Its place in this master list: 1, 2, 3 ... Lower is more senior. Each category keeps its own order, set by dragging on the Categories set page.'],
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => self::codeRules('designations', $id),
                    'title' => ['required', 'string', 'max:255'],
                    'serial' => ['required', 'integer', 'min:0', 'max:65535'],
                    'is_active' => ['boolean'],
                ],
                'in_use' => function (Model $designation): ?string {
                    $count = $designation->acrTemplates()->count();

                    return $count ? "it is used by {$count} ACR template(s)" : null;
                },
            ],

            'grades' => [
                'label' => 'Grades & Pay Scales',
                'singular' => 'Grade',
                'description' => 'Pay grades and the salary formulas they are paid by. A grade is a number, its type and its formula. A formula is a set of components such as Basic, Gross and House Rent, each worked out the way you write it; add as many formulas as grades need.',
                'permission' => 'grades',
                'model' => Grade::class,
                'title_key' => 'code',
                'order' => [['code', 'asc']],
                'filters' => ['type', 'pay_scale_id'],
                // The page also lists, adds and edits the salary formulas (see GradePayScaleController).
                'pay_scales' => true,
                'with' => ['payScale.lines'],
                'import' => [
                    'match' => 'code',
                    'sheet' => 'Grades',
                    'aliases' => [
                        'code' => ['grade_code', 'grade', 'grade_number'],
                        'type' => ['grade_type', 'pay_scale_type', 'category'],
                        'pay_scale_id' => ['formula', 'salary_formula', 'formula_name', 'pay_scale'],
                        'is_active' => ['status'],
                    ],
                    'examples' => [
                        ['code' => '301', 'type' => Grade::GROUP_MALE, 'pay_scale_id' => 'Group', 'is_active' => true],
                        ['code' => '305', 'type' => Grade::VBL_FEMALE_65, 'pay_scale_id' => 'VBL', 'is_active' => true],
                    ],
                ],
                'columns' => [
                    ['key' => 'code', 'label' => 'Grade', 'type' => 'text', 'strong' => true],
                    ['key' => 'type', 'label' => 'Type', 'type' => 'badge'],
                    ['key' => 'pay_scale_id', 'label' => 'Formula', 'type' => 'badge'],
                    // One column per component title in use (Basic, Gross, House Rent, ...); the page expands it.
                    ['key' => 'calculations', 'label' => 'Salary', 'type' => 'calculations'],
                    self::statusColumn(),
                ],
                'fields' => [
                    array_merge(self::codeField(), ['label' => 'Grade', 'placeholder' => 'e.g. 400', 'help' => 'Unique. The grade number, such as 400. Salary formulas use it as [Grade], so it must be a plain number.']),
                    ['key' => 'type', 'label' => 'Type', 'type' => 'select', 'required' => true, 'options' => self::GRADE_TYPES, 'help' => 'Group or VBL, and male or female / 65 ages. The male / female or 65 part will decide the tax.'],
                    [
                        'key' => 'pay_scale_id',
                        'label' => 'Formula',
                        // The sheet's column takes the formula's name (Group, VBL, ...), so it is called just "Formula".
                        'heading' => 'Formula',
                        'type' => 'select',
                        'required' => true,
                        'help' => 'The salary formula this grade is paid by. Formulas are set up under Salary Formulas on this page.',
                        'lookup' => [
                            'model' => PayScale::class,
                            'label' => fn (Model $m) => $m->name,
                            'code' => 'name',
                            'order' => 'id',
                            'page' => 'Grades & Pay Scales (Salary Formulas)',
                        ],
                    ],
                    // Status is optional: a grade is Active unless it is unticked, and a blank Status in an import
                    // means Active for a new grade and "keep what is saved" for an existing one (the sheet's
                    // instructions say so themselves, from this field's default).
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => [
                        ...self::codeRules('grades', $id),
                        // A formula with [Grade] multiplies the grade number, so it has to be a number.
                        function (string $attribute, mixed $value, \Closure $fail) use ($input) {
                            $id = $input['pay_scale_id'] ?? null;
                            $payScale = is_numeric($id) ? PayScale::with('lines')->find((int) $id) : null;

                            if ($payScale?->usesGradeNumber() && is_string($value) && $value !== '' && ! ctype_digit($value)) {
                                $fail("The {$payScale->name} formula uses the grade number, so the grade must be a number such as 400.");
                            }
                        },
                    ],
                    'type' => ['required', Rule::in(array_column(self::GRADE_TYPES, 'value'))],
                    'pay_scale_id' => ['required', 'integer', Rule::exists('pay_scales', 'id')],
                    'is_active' => ['boolean'],
                ],
                'computed' => fn (Model $grade) => [
                    // Amount per component title (as formulas name it, to match the page's columns),
                    // e.g. ['basic' => 10950, 'house rent' => 5475, 'gross' => 18425].
                    'calculations' => collect($grade->calculations())->mapWithKeys(fn (array $c) => [Formula::key($c['title']) => $c['value']])->all(),
                ],
            ],

            'leave-types' => [
                'label' => 'Leave Types',
                'singular' => 'Leave Type',
                'description' => 'Leave categories with their entitlement, accrual and carry-forward rules.',
                'permission' => 'leave types',
                'model' => LeaveType::class,
                'title_key' => 'name',
                'order' => [['code', 'asc']],
                'import' => [
                    'match' => 'code',
                    'sheet' => 'Leave Types',
                    'aliases' => [
                        'code' => ['leave_code'],
                        'name' => ['leave_type', 'leave_name'],
                        'is_paid' => ['paid'],
                        'entitlement_days' => ['entitlement', 'days', 'days_per_year'],
                        'carry_forward' => ['carry_forward_allowed'],
                        'carry_forward_limit_days' => ['carry_forward_limit', 'max_carry_forward'],
                        'attachment_required' => ['attachment'],
                        'is_active' => ['status'],
                    ],
                    'examples' => [
                        ['code' => '401', 'name' => 'Casual Leave', 'is_paid' => true, 'entitlement_days' => 10, 'accrual' => 'yearly', 'carry_forward' => false, 'carry_forward_limit_days' => '', 'attachment_required' => false, 'is_active' => true],
                        ['code' => '402', 'name' => 'Earned Leave', 'is_paid' => true, 'entitlement_days' => 14, 'accrual' => 'monthly', 'carry_forward' => true, 'carry_forward_limit_days' => 40, 'attachment_required' => false, 'is_active' => true],
                    ],
                    'warn_duplicates' => ['name'],
                ],
                'columns' => [
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text'],
                    ['key' => 'is_paid', 'label' => 'Pay', 'type' => 'boolean', 'labels' => ['Paid', 'Unpaid'], 'colors' => ['green', 'gray']],
                    ['key' => 'entitlement_days', 'label' => 'Entitlement (days/yr)', 'type' => 'number'],
                    ['key' => 'accrual', 'label' => 'Accrual', 'type' => 'badge'],
                    ['key' => 'carry_forward', 'label' => 'Carry-forward', 'type' => 'boolean', 'labels' => ['Yes', 'No'], 'colors' => ['blue', 'gray']],
                    ['key' => 'attachment_required', 'label' => 'Attachment', 'type' => 'boolean', 'labels' => ['Required', 'Not required'], 'colors' => ['yellow', 'gray']],
                    self::statusColumn(),
                ],
                'fields' => [
                    self::codeField(),
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                    ['key' => 'is_paid', 'label' => 'Paid leave', 'type' => 'boolean', 'default' => true],
                    ['key' => 'entitlement_days', 'label' => 'Entitlement (days per year)', 'type' => 'number', 'required' => true, 'default' => 0, 'min' => 0, 'step' => 0.5, 'help' => 'Use 0 when there is no fixed yearly entitlement.'],
                    ['key' => 'accrual', 'label' => 'Accrual', 'type' => 'select', 'required' => true, 'default' => 'yearly', 'options' => self::ACCRUAL],
                    ['key' => 'carry_forward', 'label' => 'Unused days carry forward', 'type' => 'boolean', 'default' => false],
                    ['key' => 'carry_forward_limit_days', 'label' => 'Max carry-forward days', 'type' => 'number', 'min' => 0, 'step' => 0.5, 'show_if' => ['carry_forward' => true], 'help' => 'Leave blank for no cap.'],
                    ['key' => 'attachment_required', 'label' => 'Supporting attachment required', 'type' => 'boolean', 'default' => false],
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => self::codeRules('leave_types', $id),
                    'name' => ['required', 'string', 'max:255'],
                    'is_paid' => ['boolean'],
                    'entitlement_days' => ['required', 'numeric', 'min:0', 'max:366'],
                    'accrual' => ['required', Rule::in(array_column(self::ACCRUAL, 'value'))],
                    'carry_forward' => ['boolean'],
                    'carry_forward_limit_days' => ['nullable', 'numeric', 'min:0', 'max:366'],
                    'attachment_required' => ['boolean'],
                    'is_active' => ['boolean'],
                ],
                'prepare' => function (array $data): array {
                    // A cap only means something while carry-forward is on.
                    if (empty($data['carry_forward'])) {
                        $data['carry_forward_limit_days'] = null;
                    }

                    return $data;
                },
            ],

            'offence-types' => [
                'label' => 'Offence Types',
                'singular' => 'Offence Type',
                'description' => 'Disciplinary offences and how severe each one is.',
                'permission' => 'offence types',
                'model' => OffenceType::class,
                'title_key' => 'name',
                'order' => [['code', 'asc']],
                'import' => [
                    'match' => 'code',
                    'sheet' => 'Offence Types',
                    'aliases' => [
                        'code' => ['offence_code'],
                        'name' => ['offence_type', 'name'],
                        'is_active' => ['status'],
                    ],
                    'examples' => [
                        ['code' => '501', 'name' => 'Habitual late attendance', 'severity' => 'minor', 'description' => 'Late more than three times in a month', 'is_active' => true],
                        ['code' => '502', 'name' => 'Theft or fraud', 'severity' => 'gross', 'description' => 'Taking company or colleagues\' property', 'is_active' => true],
                    ],
                    'warn_duplicates' => ['name'],
                ],
                'columns' => [
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                    ['key' => 'name', 'label' => 'Offence', 'type' => 'text'],
                    ['key' => 'severity', 'label' => 'Severity', 'type' => 'badge'],
                    self::statusColumn(),
                ],
                'fields' => [
                    self::codeField(),
                    ['key' => 'name', 'label' => 'Offence', 'type' => 'text', 'required' => true],
                    ['key' => 'severity', 'label' => 'Severity', 'type' => 'select', 'required' => true, 'default' => 'minor', 'options' => self::SEVERITY],
                    ['key' => 'description', 'label' => 'Description', 'type' => 'textarea', 'full' => true],
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => self::codeRules('offence_types', $id),
                    'name' => ['required', 'string', 'max:255'],
                    'severity' => ['required', Rule::in(array_column(self::SEVERITY, 'value'))],
                    'description' => ['nullable', 'string', 'max:2000'],
                    'is_active' => ['boolean'],
                ],
            ],

            'acr-templates' => [
                'label' => 'ACR Templates',
                'singular' => 'ACR Template',
                'description' => 'Performance Appraisal (ACR) forms: their parts and items (Design form), the final grade bands over the 100-point total, and the designations they are for.',
                'permission' => 'acr templates',
                'model' => AcrTemplate::class,
                'title_key' => 'name',
                'order' => [['code', 'asc']],
                // Each row also opens its form designer (App\Http\Controllers\AcrTemplateDesignController).
                'row_link' => ['route' => 'acr-templates.design', 'label' => 'Design form'],
                'columns' => [
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text'],
                    ['key' => 'form_summary', 'label' => 'Form', 'type' => 'text'],
                    ['key' => 'rating_scale', 'label' => 'Final Grades', 'type' => 'count', 'suffix' => 'bands'],
                    ['key' => 'designation_ids', 'label' => 'Applies To', 'type' => 'tags'],
                    self::statusColumn(),
                ],
                'computed' => fn (Model $template) => ['form_summary' => $template->summary()],
                // An ACR keeps a copy of its form, but the template stays the one it was written on.
                'in_use' => function (Model $template): ?string {
                    $count = $template->appraisals()->count();

                    return $count ? "{$count} ACR(s) were written on it. Untick Active to stop using it" : null;
                },
                'fields' => [
                    self::codeField(),
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'placeholder' => 'e.g. General Staff (Non Production Head Office)'],
                    [
                        'key' => 'rating_scale',
                        'label' => 'Final Grade Bands',
                        'type' => 'repeater',
                        'full' => true,
                        'required' => true,
                        'help' => 'The final grade from the total points (0 to 100). Bands must not overlap. The parts and items of the form are set on its Design form page; a new template starts as the company\'s paper form.',
                        'add_label' => 'Add band',
                        'item_default' => ['label' => '', 'min_score' => '', 'max_score' => ''],
                        'item_fields' => [
                            ['key' => 'label', 'label' => 'Grade', 'type' => 'text', 'placeholder' => 'e.g. A. Excellent'],
                            ['key' => 'min_score', 'label' => 'From', 'type' => 'number', 'min' => 0, 'max' => 100, 'step' => 0.01],
                            ['key' => 'max_score', 'label' => 'To', 'type' => 'number', 'min' => 0, 'max' => 100, 'step' => 0.01],
                        ],
                    ],
                    [
                        'key' => 'designation_ids',
                        'label' => 'Applicable Designations',
                        'type' => 'multiselect',
                        'full' => true,
                        'relation' => 'designations',
                        'lookup' => [
                            'model' => Designation::class,
                            'label' => fn (Model $m) => "{$m->code} — {$m->title}",
                            'order' => ['serial', 'code'],
                        ],
                    ],
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => self::codeRules('acr_templates', $id),
                    'name' => ['required', 'string', 'max:255'],
                    'rating_scale' => [
                        'bail', 'required', 'array', 'min:1', 'max:20',
                        function (string $attribute, mixed $value, \Closure $fail) {
                            $bands = [];
                            foreach ($value as $band) {
                                if (! is_numeric($band['min_score'] ?? null) || ! is_numeric($band['max_score'] ?? null)) {
                                    return; // the per-row rules report the real problem
                                }
                                if ($band['min_score'] > $band['max_score']) {
                                    $fail("Band \"{$band['label']}\": 'From' cannot be higher than 'To'.");

                                    return;
                                }
                                $bands[] = [(float) $band['min_score'], (float) $band['max_score'], $band['label'] ?? ''];
                            }
                            usort($bands, fn ($a, $b) => $a[0] <=> $b[0]);
                            for ($i = 1; $i < count($bands); $i++) {
                                if ($bands[$i][0] <= $bands[$i - 1][1]) {
                                    $fail("The grade bands \"{$bands[$i - 1][2]}\" and \"{$bands[$i][2]}\" overlap.");

                                    return;
                                }
                            }
                        },
                    ],
                    'rating_scale.*.label' => ['required', 'string', 'max:100'],
                    'rating_scale.*.min_score' => ['required', 'numeric', 'min:0', 'max:100'],
                    'rating_scale.*.max_score' => ['required', 'numeric', 'min:0', 'max:100'],
                    'designation_ids' => ['nullable', 'array'],
                    'designation_ids.*' => ['integer', 'distinct', Rule::exists('designations', 'id')],
                    'is_active' => ['boolean'],
                ],
            ],

            'document-types' => [
                'label' => 'Document Types',
                'singular' => 'Document Type',
                'description' => 'Documents collected by the system, which module they belong to and whether they are mandatory.',
                'permission' => 'document types',
                'model' => DocumentType::class,
                'title_key' => 'name',
                'order' => [['module', 'asc'], ['name', 'asc']],
                'import' => [
                    'match' => 'code',
                    'sheet' => 'Document Types',
                    'aliases' => [
                        'code' => ['document_code', 'doc_code'],
                        'name' => ['document', 'document_type', 'document_name'],
                        'is_mandatory' => ['mandatory', 'required'],
                        'is_active' => ['status'],
                    ],
                    'examples' => [
                        ['code' => '601', 'name' => 'National ID Card', 'module' => 'employee_profile', 'is_mandatory' => true, 'is_active' => true],
                        ['code' => '602', 'name' => 'Curriculum Vitae (CV)', 'module' => 'recruitment', 'is_mandatory' => false, 'is_active' => true],
                    ],
                ],
                // The same document may be collected by two modules, but only once per module.
                'unique' => [['module', 'name']],
                'columns' => [
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text'],
                    ['key' => 'module', 'label' => 'Module', 'type' => 'badge'],
                    ['key' => 'is_mandatory', 'label' => 'Mandatory', 'type' => 'boolean', 'labels' => ['Yes', 'No'], 'colors' => ['red', 'gray']],
                    self::statusColumn(),
                ],
                'fields' => [
                    self::codeField(),
                    ['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
                    ['key' => 'module', 'label' => 'Module', 'type' => 'select', 'required' => true, 'default' => 'employee_profile', 'options' => self::MODULES],
                    ['key' => 'is_mandatory', 'label' => 'Mandatory', 'type' => 'boolean', 'default' => false],
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => self::codeRules('document_types', $id),
                    'name' => [
                        'required', 'string', 'max:255',
                        Rule::unique('document_types', 'name')
                            ->where('module', $input['module'] ?? null)
                            ->ignore($id),
                    ],
                    'module' => ['required', Rule::in(array_column(self::MODULES, 'value'))],
                    'is_mandatory' => ['boolean'],
                    'is_active' => ['boolean'],
                ],
            ],

            // The lists the Employee Personal File points to. Employees will refer to each by code.
            'sections' => [
                'label' => 'Sections',
                'singular' => 'Section',
                'description' => 'The sections inside each department, for example HR Operations inside Human Resources. An employee is placed in one of them.',
                'permission' => 'sections',
                'model' => Section::class,
                'title_key' => 'name',
                // Also managed inside the Departments page (see `children`).
                'hosted_by' => 'departments',
                'order' => [['department_id', 'asc'], ['code', 'asc']],
                'filters' => ['department_id'],
                'import' => [
                    'match' => 'code',
                    'sheet' => 'Sections',
                    'aliases' => [
                        'code' => ['section_code'],
                        'name' => ['section', 'section_name'],
                        'department_id' => ['department', 'department_code', 'dept', 'dept_code'],
                        'is_active' => ['status'],
                    ],
                    'examples' => [
                        ['code' => '701', 'name' => 'HR Operations', 'department_id' => '101', 'is_active' => true],
                        ['code' => '702', 'name' => 'Recruitment', 'department_id' => '101', 'is_active' => true],
                    ],
                ],
                // A section name is unique within its department, not company-wide.
                'unique' => [['department_id', 'name']],
                'columns' => [
                    ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                    ['key' => 'name', 'label' => 'Section Name', 'type' => 'text'],
                    ['key' => 'department_id', 'label' => 'Department', 'type' => 'badge'],
                    self::statusColumn(),
                ],
                'fields' => [
                    self::codeField(),
                    ['key' => 'name', 'label' => 'Section Name', 'type' => 'text', 'required' => true, 'maxlength' => 255, 'placeholder' => 'e.g. HR Operations'],
                    [
                        'key' => 'department_id',
                        'label' => 'Department',
                        'plural' => 'Departments',
                        'type' => 'select',
                        'required' => true,
                        'help' => 'The department this section belongs to. The sheet takes the department\'s code.',
                        'lookup' => [
                            'model' => Department::class,
                            'label' => fn (Model $m) => "{$m->code} - {$m->name}",
                            'code' => 'code',
                            'order' => 'code',
                            'page' => 'Departments',
                        ],
                    ],
                    self::activeField(),
                ],
                'rules' => fn (?int $id, array $input) => [
                    'code' => self::codeRules('sections', $id),
                    'name' => [
                        'required', 'string', 'max:255',
                        function (string $attribute, mixed $value, \Closure $fail) use ($id, $input) {
                            if (! is_string($value) || ! is_numeric($input['department_id'] ?? null)) {
                                return;
                            }

                            // A section in the Trash still holds its name in that department.
                            $holder = Section::withTrashed()
                                ->where('department_id', (int) $input['department_id'])
                                ->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])
                                ->when($id, fn ($q) => $q->whereKeyNot($id))
                                ->first();

                            if ($holder?->trashed()) {
                                $fail('A section with this name is in the Trash for this department. Restore it, or delete it permanently, first.');
                            } elseif ($holder) {
                                $fail('This department already has a section with this name.');
                            }
                        },
                    ],
                    'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->whereNull('deleted_at')],
                    'is_active' => ['boolean'],
                ],
            ],

            'cost-centers' => self::nameList(
                label: 'Cost Centers',
                singular: 'Cost Center',
                description: 'The accounting cost centers employees are charged to.',
                permission: 'cost centers',
                model: CostCenter::class,
                table: 'cost_centers',
                sheet: 'Cost Centers',
                aliases: [
                    'code' => ['cost_center_code', 'cc_code'],
                    'name' => ['cost_center', 'cost_center_name'],
                ],
                examples: [
                    ['code' => '801', 'name' => 'Head Office Administration', 'is_active' => true],
                    ['code' => '802', 'name' => 'Factory Production', 'is_active' => true],
                ],
            ),

            'employee-categories' => self::nameList(
                label: 'Employee Categories',
                singular: 'Employee Category',
                description: 'The kinds of employee, such as Officer, Staff or Worker. This is not the same as Designation Categories, which group job titles.',
                permission: 'employee categories',
                model: EmployeeCategory::class,
                table: 'employee_categories',
                sheet: 'Employee Categories',
                aliases: [
                    'code' => ['category_code', 'employee_category_code'],
                    'name' => ['category', 'employee_category', 'category_name'],
                ],
                examples: [
                    ['code' => '901', 'name' => 'Officer', 'is_active' => true],
                    ['code' => '902', 'name' => 'Worker', 'is_active' => true],
                ],
            ),

            'employment-types' => self::nameList(
                label: 'Employment Types',
                singular: 'Employment Type',
                description: 'How an employee is employed, such as Full Time, Part Time or Contract.',
                permission: 'employment types',
                model: EmploymentType::class,
                table: 'employment_types',
                sheet: 'Employment Types',
                aliases: [
                    'code' => ['employment_type_code', 'type_code'],
                    'name' => ['employment_type', 'type', 'type_name'],
                ],
                examples: [
                    ['code' => '1001', 'name' => 'Full Time', 'is_active' => true],
                    ['code' => '1002', 'name' => 'Part Time', 'is_active' => true],
                ],
            ),
        ];
    }

    /**
     * A master that is only a code, a unique name and a status (cost centers, employee categories,
     * employment types), with Excel import and export.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, list<string>>  $aliases  other accepted headings per field
     * @param  list<array<string, mixed>>  $examples  the two sample rows of the template
     * @return array<string, mixed>
     */
    private static function nameList(
        string $label,
        string $singular,
        string $description,
        string $permission,
        string $model,
        string $table,
        string $sheet,
        array $aliases,
        array $examples,
    ): array {
        return [
            'label' => $label,
            'singular' => $singular,
            'description' => $description,
            'permission' => $permission,
            'model' => $model,
            'title_key' => 'name',
            'order' => [['code', 'asc']],
            'import' => [
                'match' => 'code',
                'sheet' => $sheet,
                'aliases' => $aliases + ['is_active' => ['status']],
                'examples' => $examples,
            ],
            'unique' => [['name']],
            'columns' => [
                ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'strong' => true],
                ['key' => 'name', 'label' => "{$singular} Name", 'type' => 'text'],
                self::statusColumn(),
            ],
            'fields' => [
                self::codeField(),
                ['key' => 'name', 'label' => "{$singular} Name", 'type' => 'text', 'required' => true, 'maxlength' => 255],
                self::activeField(),
            ],
            'rules' => fn (?int $id, array $input) => [
                'code' => self::codeRules($table, $id),
                'name' => ['required', 'string', 'max:255', self::uniqueName($model, $id, $singular)],
                'is_active' => ['boolean'],
            ],
        ];
    }

    /**
     * Units: the factories and offices, identified by a code like F02-PDD. The Units screen
     * (UnitController) lists and edits them; only the Excel import goes through the generic
     * importer, so this has no columns. Its import is part of adding units (`create units`) and its export of viewing them (`view units`).
     *
     * @return array<string, mixed>
     */
    private static function units(): array
    {
        return [
            'label' => 'Units',
            'singular' => 'Unit',
            'description' => 'Factories and offices, each identified by a unit code.',
            'permission' => 'units',
            'permissions' => ['import' => 'create', 'export' => 'view'],
            'model' => Unit::class,
            'title_key' => 'name',
            'order' => [['unit_code', 'asc']],
            'import' => [
                'match' => 'unit_code',
                'code' => 'unit_code',
                'code_format' => 'unit',
                'sheet' => 'Units',
                'aliases' => [
                    'unit_code' => ['code', 'unit_no', 'unit_number'],
                    'short_form' => ['short_name', 'short'],
                    'name' => ['unit', 'unit_name'],
                    'location' => ['address'],
                    'contact_person' => ['contact', 'contact_name'],
                    'phone_number' => ['phone', 'mobile', 'contact_number'],
                    'email' => ['e_mail', 'email_address'],
                    'is_active' => ['status'],
                ],
                'examples' => [
                    ['unit_code' => 'F01-HO', 'short_form' => 'HO', 'name' => 'Head Office', 'location' => 'Dhaka, Bangladesh', 'contact_person' => 'John Doe', 'phone_number' => '01712345678', 'email' => 'headoffice@example.com', 'is_active' => true],
                    ['unit_code' => 'F02-CTG', 'short_form' => 'CTG', 'name' => 'Chittagong Factory', 'location' => 'Chittagong, Bangladesh', 'contact_person' => 'Jane Smith', 'phone_number' => '01798765432', 'email' => '', 'is_active' => true],
                ],
                'warn_duplicates' => ['short_form'],
            ],
            'fields' => [
                ['key' => 'unit_code', 'label' => 'Unit Code', 'type' => 'text', 'text' => true, 'required' => true, 'maxlength' => Code::MAX_LENGTH, 'placeholder' => 'e.g. F02-PDD', 'help' => 'Letters, numbers and hyphens, with at least one number (e.g. F02-PDD). Capitals stay as typed, and capitals and small letters count as the same code.'],
                ['key' => 'short_form', 'label' => 'Short Form', 'type' => 'text', 'maxlength' => 50],
                ['key' => 'name', 'label' => 'Unit Name', 'type' => 'text', 'required' => true, 'maxlength' => 255],
                ['key' => 'location', 'label' => 'Location', 'type' => 'text', 'maxlength' => 255],
                ['key' => 'contact_person', 'label' => 'Contact Person', 'type' => 'text', 'maxlength' => 255],
                ['key' => 'phone_number', 'label' => 'Phone Number', 'type' => 'text', 'text' => true, 'maxlength' => 20],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text', 'maxlength' => 255],
                self::activeField(),
            ],
            'rules' => fn (?int $id, array $input) => Unit::rules($id),
        ];
    }

    /** @return array<string, mixed> */
    private static function codeField(): array
    {
        return ['key' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true, 'lowercase' => true, 'maxlength' => Code::MAX_LENGTH, 'placeholder' => 'e.g. 101', 'help' => 'Unique. Numbers and small letters only, with at least one number.'];
    }

    /** @return array<string, mixed> */
    private static function activeField(): array
    {
        return ['key' => 'is_active', 'label' => 'Active', 'type' => 'boolean', 'default' => true];
    }

    /** @return array<string, mixed> */
    private static function statusColumn(): array
    {
        return ['key' => 'is_active', 'label' => 'Status', 'type' => 'boolean', 'labels' => ['Active', 'Inactive'], 'colors' => ['green', 'red']];
    }

    /**
     * "Human Resources" and "human resources" are the same name.
     *
     * @param  class-string<Model>  $model
     */
    private static function uniqueName(string $model, ?int $id, string $singular): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($model, $id, $singular) {
            // A record in the Trash still holds its name (the table keeps it unique).
            $holder = is_string($value) ? $model::withTrashed()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])
                ->when($id, fn ($q) => $q->whereKeyNot($id))
                ->first() : null;
            if ($holder?->trashed()) {
                $fail('A '.mb_strtolower($singular).' with this name is in the Trash. Restore it, or delete it permanently, first.');
            } elseif ($holder) {
                $fail('A '.mb_strtolower($singular).' with this name already exists.');
            }
        };
    }

    /**
     * @param  array<string, mixed>  $scope  extra columns the code must be unique within
     * @return list<mixed>
     */
    private static function codeRules(string $table, ?int $id, array $scope = []): array
    {
        $unique = Rule::unique($table, 'code')->ignore($id);
        foreach ($scope as $column => $value) {
            $unique->where($column, $value); // e.g. a grade code is unique within its grade type
        }

        return ['required', 'string', 'max:'.Code::MAX_LENGTH, 'regex:'.Code::PATTERN, $unique];
    }
}
