<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeEducation;
use App\Models\EmployeeExperience;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeSkill;
use App\Support\Employees\EmployeePermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The "view all" pages behind the Employee Information links of the sidebar: one table across ALL employees
 * for what an employee's file only shows one person of (employment, family, education, experience, skills).
 * A row opens that employee's file on the matching tab. Needs `view employees`; a family member's NID is
 * sent only to roles given `view employee identification`, as on the employee's file.
 *
 * The same pages, with `?employee=<id>`, show ONE employee's own rows in full: that is where the "View all ..."
 * links at the foot of each tab of an employee's file go. The search, the filters and the other employees are
 * left out then, and an employee that does not exist or is in the Trash is not found (404).
 *
 * Salary, documents, promotions and the rest get their link here when their tables exist.
 */
class EmployeeDetailController extends Controller
{
    private const PER_PAGE_OPTIONS = [25, 50, 100];

    public const SECTIONS = ['employment', 'family', 'education', 'experience', 'skills'];

    public function index(Request $request, string $section): Response|RedirectResponse
    {
        abort_unless(in_array($section, self::SECTIONS, true), 404);

        $definition = $this->definition($section, EmployeePermissions::mayViewIdentification($request->user()));

        // One employee's own rows, when the link came from their file. An id that is not a live employee is a 404,
        // not a quiet fall back to everyone's rows.
        $employee = null;
        if (($employeeId = (int) $request->query('employee')) > 0) {
            $employee = Employee::query()->with('department')->findOrFail($employeeId);
        }

        // One person has few rows, so they come on one page unless someone asks for less.
        $perPage = (int) $request->query('per_page');
        $query = [
            'search' => $employee ? '' : mb_substr(trim((string) $request->query('search')), 0, 100),
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : ($employee ? max(self::PER_PAGE_OPTIONS) : self::PER_PAGE_OPTIONS[0]),
        ];
        foreach ($definition['filters'] as $filter) {
            $query[$filter['key']] = (string) $request->query($filter['key'], '');
            if ($employee || ! in_array($query[$filter['key']], array_map(fn ($o) => (string) $o['value'], $filter['options']), true)) {
                $query[$filter['key']] = '';
            }
        }

        $builder = $definition['query']();
        if ($employee) {
            $definition['scope']($builder, $employee->id);
        } else {
            $this->search($builder, $query['search'], $definition['search'], $definition['employee_path']);
            foreach ($definition['filters'] as $filter) {
                if ($query[$filter['key']] !== '') {
                    $filter['apply']($builder, $query[$filter['key']]);
                }
            }
        }

        $page = $builder->paginate($query['per_page'])->withQueryString();

        if ($page->isEmpty() && $page->currentPage() > 1 && $page->total() > 0) {
            return redirect()->route("employee-details.{$section}", array_merge($request->query(), ['page' => $page->lastPage()]));
        }

        return Inertia::render('Employees/Details', [
            'section' => $section,
            'title' => $definition['title'],
            'description' => $definition['description'],
            'columns' => $definition['columns'],
            'rows' => collect($page->items())->map($definition['row'])->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'per_page_options' => self::PER_PAGE_OPTIONS,
            ],
            'query' => $query,
            'filters' => $employee ? [] : array_map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'all' => $f['all'], 'options' => $f['options']], $definition['filters']),
            // Set when the page shows one employee's own rows: who, so the page can say so and link back to the file.
            'employee' => $employee ? $this->who($employee) : null,
            'searchHint' => $definition['search_hint'],
            'identificationHidden' => $section === 'family' && ! EmployeePermissions::mayViewIdentification($request->user()),
        ]);
    }

    /**
     * What each page lists, in one place: its query, the columns and a row's cells, what the search looks
     * in, and its filters.
     *
     * @return array<string, mixed>
     */
    private function definition(string $section, bool $mayViewIdentification): array
    {
        $who = fn (Employee $e) => $this->who($e);
        $date = fn ($d) => $d?->format('d-m-Y');

        return match ($section) {
            'employment' => [
                'title' => 'Employment Information',
                'description' => 'Where every employee works now: designation, department, unit, grade and how they are employed.',
                'search_hint' => 'Search by code, ID or name...',
                'employee_path' => null,
                'search' => ['employee_code', 'employee_id', 'full_name', 'name_bn'],
                'query' => fn () => Employee::query()->with(['designation', 'department.designationCategory', 'section', 'unit', 'grade', 'employeeCategory', 'employmentType', 'reportingTo'])->orderBy('employee_code'),
                // One employee's own row, for the page behind "View all employment information" on their file.
                'scope' => fn (Builder $q, int $id) => $q->whereKey($id),
                'columns' => [
                    ['key' => 'employee', 'label' => 'Employee', 'type' => 'employee'],
                    ['key' => 'designation', 'label' => 'Designation'],
                    ['key' => 'designation_category', 'label' => 'Designation Category'],
                    ['key' => 'section', 'label' => 'Section'],
                    ['key' => 'unit', 'label' => 'Unit / Branch'],
                    ['key' => 'grade', 'label' => 'Grade'],
                    ['key' => 'employee_category', 'label' => 'Employee Category'],
                    ['key' => 'employment_type', 'label' => 'Employment Type'],
                    ['key' => 'employment_nature', 'label' => 'Nature', 'type' => 'badge'],
                    ['key' => 'joining_date', 'label' => 'Joined', 'type' => 'nowrap'],
                    ['key' => 'confirmation_date', 'label' => 'Confirmed', 'type' => 'nowrap'],
                    ['key' => 'reporting_to', 'label' => 'Reporting To'],
                    ['key' => 'status', 'label' => 'Status', 'type' => 'badge'],
                ],
                'row' => fn (Employee $e) => [
                    'id' => $e->id,
                    'employee_id' => $e->id,
                    'employee' => $who($e),
                    'designation' => $e->designation?->title,
                    'designation_category' => $e->department?->designationCategory?->name,
                    'section' => $e->section?->name,
                    'unit' => $e->unit?->name,
                    'grade' => $e->grade?->code,
                    'employee_category' => $e->employeeCategory?->name,
                    'employment_type' => $e->employmentType?->name,
                    'employment_nature' => $e->employment_nature,
                    'joining_date' => $date($e->joining_date),
                    'confirmation_date' => $date($e->confirmation_date),
                    'reporting_to' => $e->reportingTo ? "{$e->reportingTo->full_name} ({$e->reportingTo->employee_code})" : null,
                    'status' => $e->status,
                ],
                'filters' => [
                    [
                        'key' => 'department_id', 'label' => 'Department', 'all' => 'All departments',
                        'options' => Department::query()->orderBy('name')->get(['id', 'name', 'code'])->map(fn ($d) => ['value' => $d->id, 'label' => "{$d->name} ({$d->code})"])->all(),
                        'apply' => fn (Builder $q, string $value) => $q->where('department_id', (int) $value),
                    ],
                    [
                        'key' => 'status', 'label' => 'Status', 'all' => 'All statuses',
                        'options' => array_map(fn ($s) => ['value' => $s, 'label' => ucfirst($s)], Employee::STATUSES),
                        'apply' => fn (Builder $q, string $value) => $q->where('status', $value),
                    ],
                ],
            ],

            'family' => [
                'title' => 'Family Information',
                'description' => 'Parents, spouses, children and nominees of every employee.',
                'search_hint' => 'Search by family member, or employee code or name...',
                'employee_path' => 'employee',
                'search' => ['name', 'occupation', 'mobile'],
                'query' => fn () => EmployeeFamilyMember::query()->whereHas('employee')->with('employee.department')->orderBy('employee_id')->orderBy('sort')->orderBy('id'),
                'scope' => fn (Builder $q, int $id) => $q->where('employee_id', $id),
                'columns' => [
                    ['key' => 'employee', 'label' => 'Employee', 'type' => 'employee'],
                    ['key' => 'relation', 'label' => 'Relation', 'type' => 'badge'],
                    ['key' => 'name', 'label' => 'Name'],
                    ['key' => 'occupation', 'label' => 'Occupation'],
                    ['key' => 'mobile', 'label' => 'Mobile'],
                    ['key' => 'nid_no', 'label' => 'NID', 'type' => 'restricted'],
                    ['key' => 'date_of_birth', 'label' => 'Date of Birth', 'type' => 'nowrap'],
                    ['key' => 'nominee', 'label' => 'Nominee', 'type' => 'nominee'],
                ],
                'row' => fn (EmployeeFamilyMember $f) => [
                    'id' => $f->id,
                    'employee_id' => $f->employee_id,
                    'employee' => $who($f->employee),
                    'relation' => $f->relation,
                    'name' => $f->name,
                    'occupation' => $f->occupation,
                    'mobile' => $f->mobile,
                    'nid_no' => $mayViewIdentification ? $f->nid_no : null,
                    'date_of_birth' => $date($f->date_of_birth),
                    'nominee' => $f->is_nominee ? ($f->nominee_share ? 'Nominee '.(float) $f->nominee_share.'%' : 'Nominee') : null,
                ],
                'filters' => [
                    [
                        'key' => 'relation', 'label' => 'Relation', 'all' => 'All relations',
                        'options' => array_map(fn ($r) => ['value' => $r, 'label' => ucfirst($r)], EmployeeFamilyMember::RELATIONS),
                        'apply' => fn (Builder $q, string $value) => $q->where('relation', $value),
                    ],
                    [
                        'key' => 'nominee', 'label' => 'Nominee', 'all' => 'Everyone',
                        'options' => [['value' => 'yes', 'label' => 'Nominees only']],
                        'apply' => fn (Builder $q) => $q->where('is_nominee', true),
                    ],
                ],
            ],

            'education' => [
                'title' => 'Education',
                'description' => 'Degrees and certificates of every employee.',
                'search_hint' => 'Search by degree, institution, or employee code or name...',
                'employee_path' => 'employee',
                'search' => ['degree', 'institution', 'board_university', 'result'],
                'query' => fn () => EmployeeEducation::query()->whereHas('employee')->with('employee.department')->orderBy('employee_id')->orderBy('sort')->orderBy('id'),
                'scope' => fn (Builder $q, int $id) => $q->where('employee_id', $id),
                'columns' => [
                    ['key' => 'employee', 'label' => 'Employee', 'type' => 'employee'],
                    ['key' => 'degree', 'label' => 'Degree', 'type' => 'strong'],
                    ['key' => 'institution', 'label' => 'Institution'],
                    ['key' => 'board_university', 'label' => 'Board / University'],
                    ['key' => 'passing_year', 'label' => 'Year'],
                    ['key' => 'result', 'label' => 'Result'],
                ],
                'row' => fn (EmployeeEducation $e) => [
                    'id' => $e->id,
                    'employee_id' => $e->employee_id,
                    'employee' => $who($e->employee),
                    'degree' => $e->degree,
                    'institution' => $e->institution,
                    'board_university' => $e->board_university,
                    'passing_year' => $e->passing_year,
                    'result' => $e->result ? $e->result.($e->result_scale ? ' / '.number_format((float) $e->result_scale, 2) : '') : null,
                ],
                'filters' => [],
            ],

            'experience' => [
                'title' => 'Experience',
                'description' => 'Previous employers of every employee. Service at this company comes from the joining date.',
                'search_hint' => 'Search by organization, designation, or employee code or name...',
                'employee_path' => 'employee',
                'search' => ['organization', 'designation', 'leaving_reason'],
                'query' => fn () => EmployeeExperience::query()->whereHas('employee')->with('employee.department')->orderBy('employee_id')->orderBy('sort')->orderBy('id'),
                'scope' => fn (Builder $q, int $id) => $q->where('employee_id', $id),
                'columns' => [
                    ['key' => 'employee', 'label' => 'Employee', 'type' => 'employee'],
                    ['key' => 'organization', 'label' => 'Organization', 'type' => 'strong'],
                    ['key' => 'designation', 'label' => 'Designation'],
                    ['key' => 'from_date', 'label' => 'From', 'type' => 'nowrap'],
                    ['key' => 'to_date', 'label' => 'To', 'type' => 'nowrap'],
                    ['key' => 'duration', 'label' => 'Experience', 'type' => 'nowrap'],
                    ['key' => 'leaving_reason', 'label' => 'Leaving Reason'],
                ],
                'row' => function (EmployeeExperience $x) use ($who, $date) {
                    $months = $x->from_date && $x->to_date && $x->to_date >= $x->from_date
                        ? (int) $x->from_date->diffInMonths($x->to_date->copy()->addDay()) : null;

                    return [
                        'id' => $x->id,
                        'employee_id' => $x->employee_id,
                        'employee' => $who($x->employee),
                        'organization' => $x->organization,
                        'designation' => $x->designation,
                        'from_date' => $date($x->from_date),
                        'to_date' => $date($x->to_date),
                        'duration' => $months !== null ? self::duration($months) : null,
                        'leaving_reason' => $x->leaving_reason,
                    ];
                },
                'filters' => [],
            ],

            'skills' => [
                'title' => 'Skills',
                'description' => 'Skills of every employee: the year each was achieved and the level reached.',
                'search_hint' => 'Search by skill, or employee code or name...',
                'employee_path' => 'employee',
                'search' => ['name'],
                'query' => fn () => EmployeeSkill::query()->whereHas('employee')->with('employee.department')->orderBy('employee_id')->orderBy('sort')->orderBy('id'),
                'scope' => fn (Builder $q, int $id) => $q->where('employee_id', $id),
                'columns' => [
                    ['key' => 'employee', 'label' => 'Employee', 'type' => 'employee'],
                    ['key' => 'name', 'label' => 'Skill', 'type' => 'strong'],
                    ['key' => 'achieved_year', 'label' => 'Year Achieved', 'type' => 'nowrap'],
                    ['key' => 'level', 'label' => 'Level', 'type' => 'badge'],
                ],
                'row' => fn (EmployeeSkill $skill) => [
                    'id' => $skill->id,
                    'employee_id' => $skill->employee_id,
                    'employee' => $who($skill->employee),
                    'name' => $skill->name,
                    'achieved_year' => $skill->achieved_year,
                    'level' => $skill->level,
                ],
                'filters' => [
                    [
                        'key' => 'level', 'label' => 'Level', 'all' => 'All levels',
                        'options' => array_map(fn ($level) => ['value' => $level, 'label' => ucfirst($level)], EmployeeSkill::LEVELS),
                        'apply' => fn (Builder $q, string $value) => $q->where('level', $value),
                    ],
                ],
            ],
        };
    }

    /** An employee as the page names them: who, and where they work. @return array<string, mixed> */
    private function who(Employee $e): array
    {
        return ['id' => $e->id, 'code' => $e->employee_code, 'name' => $e->full_name, 'department' => $e->department?->name];
    }

    /**
     * Every word must be found in one of the page's own columns or in the employee's code, ID or name.
     *
     * @param  list<string>  $columns
     */
    private function search(Builder $query, string $search, array $columns, ?string $employeePath): void
    {
        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%'.addcslashes(mb_strtolower($word), '\\%_').'%';

            $query->where(function (Builder $q) use ($columns, $like, $employeePath) {
                foreach ($columns as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$like]);
                }
                if ($employeePath !== null) {
                    $q->orWhereHas($employeePath, function (Builder $e) use ($like) {
                        // Grouped, so these ORs cannot loosen the constraint tying the employee to the row.
                        $e->where(function (Builder $any) use ($like) {
                            foreach (['employee_code', 'employee_id', 'full_name'] as $column) {
                                $any->orWhereRaw("LOWER({$column}) LIKE ?", [$like]);
                            }
                        });
                    });
                }
            });
        }
    }

    private static function duration(int $months): string
    {
        $years = intdiv($months, 12);
        $rest = $months % 12;

        return match (true) {
            $years > 0 && $rest > 0 => "{$years} ".($years === 1 ? 'Year' : 'Years')." {$rest} ".($rest === 1 ? 'Month' : 'Months'),
            $years > 0 => "{$years} ".($years === 1 ? 'Year' : 'Years'),
            default => "{$rest} ".($rest === 1 ? 'Month' : 'Months'),
        };
    }
}
