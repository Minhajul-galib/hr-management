<?php

namespace App\Http\Controllers;

use App\Exports\EmployeeTemplateExport;
use App\Http\Requests\EmployeeRequest;
use App\Models\CostCenter;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\EmployeeCategory;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeLifeCycle;
use App\Models\EmployeeSkill;
use App\Models\AcrAppraisal;
use App\Support\Acr\AcrAccess;
use App\Support\Acr\AcrPermissions;
use App\Models\EmploymentType;
use App\Models\Grade;
use App\Models\Section;
use App\Models\Unit;
use App\Models\User;
use App\Support\Employees\EmployeeImporter;
use App\Support\Employees\EmployeePermissions;
use App\Support\Employees\EmployeeSheets;
use App\Support\Employees\EmployeeWriter;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Employee Information: the employee list, an employee's personal file, the Add / Edit form, and the
 * Excel import that fills them too (see EmployeeImporter). Who may do what is in EmployeePermissions; NID and the like are
 * sent to the page only to roles ticked for `view employee identification`.
 */
class EmployeeController extends Controller
{
    private const PER_PAGE_OPTIONS = [25, 50, 100];

    /** Problem rows sent to the review screen; the full count is always sent. */
    private const PROBLEM_LIST_LIMIT = 300;

    /** Red values sent to the review screen. */
    private const UNRESOLVED_LIST_LIMIT = 300;

    /** The uploaded workbook waits here between the preview and the confirmation. */
    private const IMPORT_DIR = 'employee-imports';

    private const IMPORT_TTL_MINUTES = 60;

    public function index(Request $request): Response|RedirectResponse
    {
        $perPage = (int) $request->query('per_page');
        $status = (string) $request->query('status');
        $filters = [
            'search' => mb_substr(trim((string) $request->query('search')), 0, 100),
            'status' => in_array($status, Employee::STATUSES, true) ? $status : '',
            'department_id' => (int) $request->query('department_id') ?: null,
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_OPTIONS[0],
        ];

        $query = Employee::query()->with(['designation', 'department', 'unit'])->orderBy('employee_code');
        $this->filter($query, $filters);
        $page = $query->paginate($filters['per_page'])->withQueryString();

        // Past the last page (its last row was just removed): show the last page instead.
        if ($page->isEmpty() && $page->currentPage() > 1 && $page->total() > 0) {
            return redirect()->route('employees.index', array_merge($request->query(), ['page' => $page->lastPage()]));
        }

        $user = $request->user();

        return Inertia::render('Employees/Index', [
            'employees' => collect($page->items())->map(fn (Employee $e) => [
                'id' => $e->id,
                'employee_code' => $e->employee_code,
                'employee_id' => $e->employee_id,
                'full_name' => $e->full_name,
                'designation' => $e->designation?->title,
                'department' => $e->department?->name,
                'unit' => $e->unit?->name,
                'joining_date' => $e->joining_date?->format('d-m-Y'),
                'employment_nature' => $e->employment_nature,
                'status' => $e->status,
            ])->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'per_page_options' => self::PER_PAGE_OPTIONS,
            ],
            'query' => $filters,
            'stats' => [
                'total' => Employee::query()->count(),
                'active' => Employee::query()->where('status', 'active')->count(),
            ],
            'departments' => Department::query()->orderBy('name')->get(['id', 'name', 'code'])->map(fn ($d) => ['value' => $d->id, 'label' => "{$d->name} ({$d->code})"])->values(),
            'statuses' => Employee::STATUSES,
            'can' => ['import' => EmployeePermissions::allows($user, 'import'), 'create' => EmployeePermissions::allows($user, 'create')],
            'importLimits' => EmployeeImporter::limits(),
            'importSheets' => $this->sheetSummary(),
            // Flashed once, right after an import.
            'importResult' => session('import_result'),
        ]);
    }

    public function show(Request $request, Employee $employee): Response
    {
        $employee->load(['designation', 'department.designationCategory', 'section', 'unit', 'costCenter', 'grade', 'employeeCategory', 'employmentType', 'reportingTo', 'addresses', 'familyMembers', 'educations', 'experiences', 'skills']);

        $user = $request->user();
        $mayViewIdentification = EmployeePermissions::mayViewIdentification($user);
        $now = Carbon::now();

        $address = fn (string $type) => $employee->addresses->firstWhere('type', $type)?->only(['village_road', 'post_office', 'police_station', 'district', 'country']);

        $experienceMonths = 0;
        $experiences = $employee->experiences->map(function ($x) use (&$experienceMonths) {
            $months = $x->from_date && $x->to_date && $x->to_date >= $x->from_date ? $x->from_date->diffInMonths($x->to_date->copy()->addDay()) : null;
            $experienceMonths += (int) $months;

            return [
                'id' => $x->id,
                'organization' => $x->organization,
                'designation' => $x->designation,
                'from_date' => $x->from_date?->format('d-m-Y'),
                'to_date' => $x->to_date?->format('d-m-Y'),
                'duration' => $months !== null ? self::duration((int) $months) : null,
                'leaving_reason' => $x->leaving_reason,
            ];
        })->values();

        $identification = $mayViewIdentification
            ? ($employee->identification?->only(['nid_no', 'birth_certificate_no', 'passport_no', 'tin_no', 'driving_license_no'])
                ?? ['nid_no' => null, 'birth_certificate_no' => null, 'passport_no' => null, 'tin_no' => null, 'driving_license_no' => null])
            : null;

        return Inertia::render('Employees/Show', [
            'employee' => [
                'id' => $employee->id,
                'employee_id' => $employee->employee_id,
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'name_bn' => $employee->name_bn,
                'father_name' => $employee->father_name,
                'mother_name' => $employee->mother_name,
                'date_of_birth' => $employee->date_of_birth?->format('d-m-Y'),
                'age' => $employee->date_of_birth ? self::duration((int) $employee->date_of_birth->diffInMonths($now)) : null,
                'gender' => $employee->gender,
                'blood_group' => $employee->blood_group,
                'marital_status' => $employee->marital_status,
                'religion' => $employee->religion,
                'nationality' => $employee->nationality,
                'designation' => $employee->designation?->title,
                // A designation can sit in several categories, so this follows the department's ladder.
                'designation_category' => $employee->department?->designationCategory?->name,
                'department' => $employee->department?->name,
                'section' => $employee->section?->name,
                'unit' => $employee->unit?->name,
                'cost_center' => $employee->costCenter?->name,
                'grade' => $employee->grade?->code,
                'employee_category' => $employee->employeeCategory?->name,
                'employment_type' => $employee->employmentType?->name,
                'reporting_to' => $employee->reportingTo
                    ? ['id' => $employee->reportingTo->id, 'name' => $employee->reportingTo->full_name, 'code' => $employee->reportingTo->employee_code]
                    : null,
                'employment_nature' => $employee->employment_nature,
                'joining_date' => $employee->joining_date?->format('d-m-Y'),
                'confirmation_date' => $employee->confirmation_date?->format('d-m-Y'),
                'status' => $employee->status,
                'total_service' => $employee->joining_date ? self::duration((int) $employee->joining_date->diffInMonths($now)) : null,
                'total_experience' => $experienceMonths > 0 ? self::duration($experienceMonths) : null,
                'hr_verified' => $employee->hr_verified_at !== null,
                'admin_verified' => $employee->admin_verified_at !== null,
                'created_at' => $employee->created_at?->format('d-m-Y h:i A'),
                'updated_at' => $employee->updated_at?->format('d-m-Y h:i A'),
                'present_address' => $address('present'),
                'permanent_address' => $address('permanent'),
                'family' => $employee->familyMembers->map(fn ($f) => [
                    'id' => $f->id,
                    'relation' => $f->relation,
                    'name' => $f->name,
                    'occupation' => $f->occupation,
                    'mobile' => $f->mobile,
                    // A family member's NID is identification too.
                    'nid_no' => $mayViewIdentification ? $f->nid_no : null,
                    'date_of_birth' => $f->date_of_birth?->format('d-m-Y'),
                    'is_nominee' => $f->is_nominee,
                    'nominee_share' => $f->nominee_share,
                ])->values(),
                'educations' => $employee->educations->map(fn ($e) => [
                    'id' => $e->id,
                    'degree' => $e->degree,
                    'institution' => $e->institution,
                    'board_university' => $e->board_university,
                    'passing_year' => $e->passing_year,
                    'result' => $e->result,
                    'result_scale' => $e->result_scale,
                ])->values(),
                'experiences' => $experiences,
                // In the order they were entered.
                'skills' => $employee->skills->map(fn ($skill) => [
                    'id' => $skill->id,
                    'name' => $skill->name,
                    'achieved_year' => $skill->achieved_year,
                    'level' => $skill->level,
                ])->values(),
            ],
            // The tab to open on: the "view all" pages link to the matching one. Family & Nominee is a part of the
            // Personal Information tab, so a link to `family` opens that tab and says what to scroll to.
            'tab' => in_array($request->query('tab'), ['personal', 'employment', 'education', 'experience', 'lifecycle', 'acr'], true) ? $request->query('tab') : 'personal',
            'focus' => $request->query('tab') === 'family' ? 'family' : null,
            // After joining the company: the stage the employee is in now, then the ones that ended (newest first).
            // Experience is before joining. The name is the company's own (System Settings).
            'lifeCycle' => $this->lifeCycleStages($employee, $now),
            'lifeCycleLabel' => EmployeeLifeCycle::label(),
            // The employee's ACRs that this person reaches; null (no tab) for a role without any ACR permission.
            'acr' => $this->acrSummary($user, $employee),
            // Null (not empty) when this role may not see identification: the page shows a locked notice.
            'identification' => $identification,
            'can' => ['identification' => $mayViewIdentification, 'edit' => EmployeePermissions::allows($user, 'edit')],
        ]);
    }

    // ----- add / edit by hand ---------------------------------------------------------------

    public function create(Request $request): Response
    {
        return $this->form($request, null);
    }

    public function store(EmployeeRequest $request, EmployeeWriter $writer): RedirectResponse
    {
        try {
            $employee = $writer->save(null, $request->validated(), $request->user()->id);
        } catch (UniqueConstraintViolationException) {
            // Someone saved the same code a moment ago.
            throw ValidationException::withMessages(['employee_code' => 'Another employee already has this code.']);
        }

        return $this->saved($request, $writer, $employee, "Added {$employee->full_name} ({$employee->employee_code}).", 'employees.create');
    }

    public function edit(Request $request, Employee $employee): Response
    {
        return $this->form($request, $employee);
    }

    public function update(EmployeeRequest $request, Employee $employee, EmployeeWriter $writer): RedirectResponse
    {
        try {
            $employee = $writer->save($employee, $request->validated(), $request->user()->id);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['employee_code' => 'Another employee already has this code.']);
        }

        return $this->saved($request, $writer, $employee, "Saved the changes to {$employee->full_name} ({$employee->employee_code}).", 'employees.edit');
    }

    /** The "Reporting To" box of the form: employees matching what was typed, a few at a time. */
    public function lookup(Request $request): JsonResponse
    {
        $query = Employee::query()->orderBy('full_name')->limit(15);
        $this->filter($query, ['search' => mb_substr(trim((string) $request->query('q')), 0, 100), 'status' => '', 'department_id' => null]);

        // The employee being edited cannot be their own manager.
        if ($except = (int) $request->query('except')) {
            $query->where('id', '!=', $except);
        }

        return response()->json($query->get(['id', 'employee_code', 'full_name'])->map(fn (Employee $e) => [
            'id' => $e->id,
            'label' => "{$e->full_name} ({$e->employee_code})",
        ])->values());
    }

    // ----- import -------------------------------------------------------------------------

    public function template(): BinaryFileResponse
    {
        return (new EmployeeTemplateExport)->download('employee-import-template.xlsx');
    }

    /** Reads and checks the workbook; nothing is saved. The file waits for the confirmation. */
    public function importPreview(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:'.EmployeeImporter::MAX_UPLOAD_KB],
        ], [
            'file.required' => 'Choose an Excel file to upload.',
            'file.extensions' => 'Upload an Excel file (.xlsx or .xls) or a .csv file.',
            'file.max' => 'The file is too large: '.(EmployeeImporter::MAX_UPLOAD_KB / 1024).' MB at most.',
        ]);

        $this->allowBigImport();
        $file = $request->file('file');

        $analysis = $this->analyse($file->getRealPath(), $file->getClientOriginalExtension());
        if (is_string($analysis)) {
            return response()->json(['message' => $analysis], 422);
        }
        if ($analysis['fatal'] !== null) {
            return response()->json(['message' => $analysis['fatal']], 422);
        }

        $token = (string) Str::uuid();
        $extension = strtolower($file->getClientOriginalExtension());
        $this->forgetOldUploads();
        Storage::disk('local')->putFileAs(self::IMPORT_DIR, $file, "{$token}.{$extension}");
        Cache::put($this->cacheKey($token), ['user' => $request->user()->id, 'extension' => $extension, 'file' => $file->getClientOriginalName()], now()->addMinutes(self::IMPORT_TTL_MINUTES));

        return response()->json($this->presentation($analysis, $token, $file->getClientOriginalName()));
    }

    /**
     * The same review again, after the person fixed some of the red values: the stored file is read once more
     * with their fixes applied. Nothing is saved.
     */
    public function importRecheck(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'uuid']] + $this->correctionRules());
        $upload = $this->upload($request, $data['token']);

        $this->allowBigImport();
        $analysis = $this->analyse(Storage::disk('local')->path($upload['path']), $upload['extension'], $this->corrections($data));
        if (is_string($analysis) || $analysis['fatal'] !== null) {
            return response()->json(['message' => is_string($analysis) ? $analysis : $analysis['fatal']], 422);
        }

        return response()->json($this->presentation($analysis, $data['token'], $upload['file']));
    }

    /** Saves what the preview showed as importable. The file is read and checked again first. */
    public function importConfirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'uuid']] + $this->correctionRules());
        $token = $data['token'];

        $upload = $this->upload($request, $token, false);
        if ($upload === null) {
            return back()->with('error', 'That upload has expired. Upload the file again.');
        }
        $path = $upload['path'];

        $this->allowBigImport();
        $analysis = $this->analyse(Storage::disk('local')->path($path), $upload['extension'], $this->corrections($data));

        if (is_string($analysis) || $analysis['fatal'] !== null) {
            return back()->with('error', is_string($analysis) ? $analysis : $analysis['fatal']);
        }

        $result = (new EmployeeImporter)->commit($analysis, $request->user()->id);

        Storage::disk('local')->delete($path);
        Cache::forget($this->cacheKey($token));

        $imported = $result['created'] + $result['updated'];
        $summary = [
            'file' => $upload['file'],
            'created' => $result['created'],
            'updated' => $result['updated'],
            'skipped' => $result['skipped'],
            'family' => $result['family'],
            'education' => $result['education'],
            'experience' => $result['experience'],
            'failed' => $result['failed'],
            'warnings' => array_slice($result['warnings'], 0, 50),
            'problems' => array_slice(array_values(array_filter($analysis['problems'], fn ($p) => $p['level'] !== 'warning')), 0, self::PROBLEM_LIST_LIMIT),
            // Employees left waiting because a name was never matched, and how many values that is.
            'waiting' => $analysis['employees']['waiting'],
            'unmatched' => count($analysis['unresolved']),
        ];

        $flash = $imported > 0 || $result['family'] + $result['education'] + $result['experience'] > 0 ? 'success' : 'error';
        $message = $imported > 0
            ? "Imported {$result['created']} new and updated {$result['updated']} employees".($result['skipped'] ? "; {$result['skipped']} had problems and were not imported." : '.')
            : 'No employee was imported.';

        return redirect()->route('employees.index')->with($flash, $message)->with('import_result', $summary);
    }

    // ----- helpers ------------------------------------------------------------------------

    /**
     * @return array<string, mixed>|string The analysis, or why the file cannot be read.
     */
    private function analyse(string $path, string $extension, array $corrections = []): array|string
    {
        try {
            $sheets = EmployeeImporter::read($path, $extension);
        } catch (\RuntimeException $e) {
            Log::info('Employee import: unreadable upload.', ['error' => $e->getMessage()]);

            return str_contains($e->getMessage(), 'rows') ? $e->getMessage() : 'That file could not be read. Upload an .xlsx, .xls or .csv file made from the template.';
        } catch (\Throwable $e) {
            Log::warning('Employee import: could not read the uploaded workbook.', ['error' => $e->getMessage()]);

            return 'That file could not be read. Upload an .xlsx, .xls or .csv file made from the template.';
        }

        return (new EmployeeImporter)->analyse($sheets, $corrections);
    }

    /**
     * What the review screen shows: the counts, what needs attention, the red values with the closest records
     * from the database, and what the person has already matched. The importer's internal plan stays here.
     *
     * @param  array<string, mixed>  $analysis
     * @return array<string, mixed>
     */
    private function presentation(array $analysis, string $token, string $file): array
    {
        $problems = $analysis['problems'];
        $counts = array_count_values(array_column($problems, 'level'));
        $unresolved = $analysis['unresolved'];

        return [
            'token' => $token,
            'file' => $file,
            'sheets' => $analysis['sheets'],
            'employees' => $analysis['employees'],
            'preview' => $analysis['preview'],
            'problems' => array_slice($problems, 0, self::PROBLEM_LIST_LIMIT),
            'problem_counts' => ['error' => $counts['error'] ?? 0, 'blocked' => $counts['blocked'] ?? 0, 'warning' => $counts['warning'] ?? 0],
            // Values that matched no record: each is shown once, in red, with recommendations.
            'unresolved' => array_slice($unresolved, 0, self::UNRESOLVED_LIST_LIMIT),
            'unresolved_total' => count($unresolved),
            'resolved' => array_slice($analysis['resolved'], 0, self::UNRESOLVED_LIST_LIMIT),
            'options' => $analysis['options'],
            'can_import' => ($analysis['employees']['new'] + $analysis['employees']['update']) > 0,
        ];
    }

    /** @return array<string, mixed> */
    private function correctionRules(): array
    {
        $key = '/^(department|designation|section|unit|cost_center|grade|employee_category|employment_type|reporting_to)\|\d{1,12}\|.{0,255}$/su';

        return [
            'corrections' => ['nullable', 'array', 'max:2000'],
            'corrections.*.key' => ['required', 'string', 'max:300', 'regex:'.$key],
            'corrections.*.text' => ['nullable', 'string', 'max:255'],
            // A record's id, or an employee's code for Reporting To.
            'corrections.*.target_id' => ['nullable', 'regex:/^[A-Za-z0-9._\/-]{1,50}$/'],
            'corrections.*.empty' => ['nullable', 'boolean'],
            'corrections.*.remember' => ['nullable', 'boolean'],
        ];
    }

    /**
     * The person's fixes as the importer takes them, by the key of the value they are about.
     *
     * @param  array<string, mixed>  $data  The validated request.
     * @return array<string, array<string, mixed>>
     */
    private function corrections(array $data): array
    {
        $corrections = [];
        foreach ($data['corrections'] ?? [] as $fix) {
            $target = $fix['target_id'] ?? null;
            $corrections[$fix['key']] = [
                'text' => isset($fix['text']) ? trim((string) $fix['text']) : null,
                'target_id' => $target !== null && ctype_digit((string) $target) ? (int) $target : $target,
                'empty' => (bool) ($fix['empty'] ?? false),
                'remember' => (bool) ($fix['remember'] ?? false),
            ];
        }

        return $corrections;
    }

    /**
     * The person's own stored upload. Anyone else's, or one that expired, is refused (403) unless
     * $abort is false, which returns null for an expired one.
     *
     * @return array{path: string, extension: string, file: string}|null
     */
    private function upload(Request $request, string $token, bool $abort = true): ?array
    {
        $upload = Cache::get($this->cacheKey($token));
        abort_unless($upload && $upload['user'] === $request->user()->id, 403);

        $path = self::IMPORT_DIR."/{$token}.{$upload['extension']}";
        if (! Storage::disk('local')->exists($path)) {
            abort_if($abort, 410, 'That upload has expired. Upload the file again.');

            return null;
        }

        return ['path' => $path, 'extension' => $upload['extension'], 'file' => $upload['file']];
    }

    private function filter(Builder $query, array $filters): void
    {
        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
        if ($filters['department_id']) {
            $query->where('department_id', $filters['department_id']);
        }

        foreach (preg_split('/\s+/u', $filters['search'], -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%'.addcslashes(mb_strtolower($word), '\\%_').'%';
            $query->where(function (Builder $q) use ($like) {
                foreach (['employee_code', 'employee_id', 'full_name', 'name_bn'] as $column) {
                    $q->orWhereRaw("LOWER({$column}) LIKE ?", [$like]);
                }
            });
        }
    }

    /**
     * After a save: say what happened, and warn (not refuse) when the NID is also another employee's. The person
     * goes to the file when their role may open it, or else back to the form, which they can always open.
     */
    private function saved(Request $request, EmployeeWriter $writer, Employee $employee, string $message, string $fallback): RedirectResponse
    {
        $redirect = EmployeePermissions::allows($request->user(), 'view')
            ? redirect()->route('employees.show', $employee->id)
            : redirect()->route($fallback, $fallback === 'employees.edit' ? $employee->id : []);

        $redirect->with('success', $message);

        if (EmployeePermissions::mayViewIdentification($request->user()) && ($same = $writer->sameNid($employee)) !== []) {
            $redirect->with('warning', 'The NID number is also used by '.implode(', ', array_slice($same, 0, 3)).(count($same) > 3 ? ' and others' : '').'. Check that it is right.');
        }

        return $redirect;
    }

    /** The Add / Edit page: every value to start from, and the lists to choose from. */
    private function form(Request $request, ?Employee $employee): Response
    {
        $employee?->load(['reportingTo', 'identification', 'addresses', 'familyMembers', 'educations', 'experiences', 'skills', 'lifeCycles']);
        $mayViewIdentification = EmployeePermissions::mayViewIdentification($request->user());

        $date = fn ($value) => $value?->format('Y-m-d') ?? '';
        $text = fn ($value) => $value ?? '';
        $address = function (string $type) use ($employee, $text) {
            $row = $employee?->addresses->firstWhere('type', $type);

            return [
                'village_road' => $text($row?->village_road),
                'post_office' => $text($row?->post_office),
                'police_station' => $text($row?->police_station),
                'district' => $text($row?->district),
                // A new employee starts with the country most of them live in; it is only a starting value.
                'country' => $employee ? $text($row?->country) : 'Bangladesh',
            ];
        };

        $initial = [
            'employee_code' => $text($employee?->employee_code),
            'full_name' => $text($employee?->full_name),
            'name_bn' => $text($employee?->name_bn),
            'father_name' => $text($employee?->father_name),
            'mother_name' => $text($employee?->mother_name),
            'date_of_birth' => $date($employee?->date_of_birth),
            'gender' => $text($employee?->gender),
            'blood_group' => $text($employee?->blood_group),
            'marital_status' => $text($employee?->marital_status),
            'religion' => $text($employee?->religion),
            'nationality' => $employee ? $text($employee->nationality) : 'Bangladeshi',

            'designation_id' => $text($employee?->designation_id),
            'department_id' => $text($employee?->department_id),
            'section_id' => $text($employee?->section_id),
            'unit_id' => $text($employee?->unit_id),
            'cost_center_id' => $text($employee?->cost_center_id),
            'grade_id' => $text($employee?->grade_id),
            'employee_category_id' => $text($employee?->employee_category_id),
            'employment_type_id' => $text($employee?->employment_type_id),
            'reporting_to_id' => $text($employee?->reporting_to_id),
            'employment_nature' => $text($employee?->employment_nature),
            'joining_date' => $date($employee?->joining_date),
            'confirmation_date' => $date($employee?->confirmation_date),
            'status' => $employee?->status ?? 'active',

            'present_address' => $address(EmployeeAddress::PRESENT),
            'permanent_address' => $address(EmployeeAddress::PERMANENT),

            'family' => $employee?->familyMembers->map(fn ($f) => [
                'id' => $f->id,
                'relation' => $f->relation,
                'name' => $f->name,
                'occupation' => $text($f->occupation),
                'mobile' => $text($f->mobile),
                'date_of_birth' => $date($f->date_of_birth),
                'is_nominee' => (bool) $f->is_nominee,
                'nominee_share' => $f->nominee_share !== null ? (float) $f->nominee_share : '',
            ] + ($mayViewIdentification ? ['nid_no' => $text($f->nid_no)] : []))->values()->all() ?? [],
            'education' => $employee?->educations->map(fn ($e) => [
                'id' => $e->id,
                'degree' => $e->degree,
                'institution' => $text($e->institution),
                'board_university' => $text($e->board_university),
                'passing_year' => $text($e->passing_year),
                'result' => $text($e->result),
                'result_scale' => $e->result_scale !== null ? (float) $e->result_scale : '',
            ])->values()->all() ?? [],
            'experience' => $employee?->experiences->map(fn ($x) => [
                'id' => $x->id,
                'organization' => $x->organization,
                'designation' => $text($x->designation),
                'from_date' => $date($x->from_date),
                'to_date' => $date($x->to_date),
                'leaving_reason' => $text($x->leaving_reason),
            ])->values()->all() ?? [],
            'skills' => $employee?->skills->map(fn ($skill) => [
                'id' => $skill->id,
                'name' => $skill->name,
                'achieved_year' => $text($skill->achieved_year),
                'level' => $text($skill->level),
            ])->values()->all() ?? [],
            'life_cycle' => $employee?->lifeCycles->map(fn ($stage) => [
                'id' => $stage->id,
                'from_date' => $date($stage->from_date),
                'to_date' => $date($stage->to_date),
                'designation_id' => $text($stage->designation_id),
                'department_id' => $text($stage->department_id),
                'section_id' => $text($stage->section_id),
                'unit_id' => $text($stage->unit_id),
                'grade_id' => $text($stage->grade_id),
                'ended_by' => $text($stage->ended_by),
                'remarks' => $text($stage->remarks),
            ])->values()->all() ?? [],
        ];

        // The ID numbers are in the form only for a role that may see them.
        if ($mayViewIdentification) {
            $identification = $employee?->identification;
            $initial['identification'] = [
                'nid_no' => $text($identification?->nid_no),
                'birth_certificate_no' => $text($identification?->birth_certificate_no),
                'passport_no' => $text($identification?->passport_no),
                'tin_no' => $text($identification?->tin_no),
                'driving_license_no' => $text($identification?->driving_license_no),
            ];
        }

        return Inertia::render('Employees/Form', [
            'employee' => $employee ? ['id' => $employee->id, 'full_name' => $employee->full_name, 'employee_code' => $employee->employee_code, 'employee_id' => $employee->employee_id] : null,
            'initial' => $initial,
            'reportingTo' => $employee?->reportingTo ? ['id' => $employee->reportingTo->id, 'label' => "{$employee->reportingTo->full_name} ({$employee->reportingTo->employee_code})"] : null,
            'options' => $this->formOptions($employee),
            'enums' => [
                'genders' => Employee::GENDERS,
                'bloodGroups' => Employee::BLOOD_GROUPS,
                'maritalStatuses' => Employee::MARITAL_STATUSES,
                'natures' => Employee::NATURES,
                'statuses' => Employee::STATUSES,
                'relations' => EmployeeFamilyMember::RELATIONS,
                'endedBy' => EmployeeLifeCycle::ENDED_BY,
                'skillLevels' => EmployeeSkill::LEVELS,
            ],
            'lifeCycleLabel' => EmployeeLifeCycle::label(),
            'can' => ['identification' => $mayViewIdentification, 'view' => EmployeePermissions::allows($request->user(), 'view')],
        ]);
    }

    /**
     * The lists the form chooses from: every master record that is not in the Trash, plus the one this employee
     * has now (marked, so it is still shown if it was trashed after they were given it).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function formOptions(?Employee $employee): array
    {
        // $map turns a record into its label (and anything else the form needs); a trashed one is marked.
        // A stage of the life cycle may still point at a record that was trashed later: it stays in the list too.
        $stageIds = fn (string $column): array => $employee
            ? $employee->lifeCycles->pluck($column)->filter()->unique()->values()->all()
            : [];

        $list = function (string $model, string $field, Closure $map, ?string $stageColumn = null) use ($employee, $stageIds): array {
            $current = $employee?->{$field};
            $inStages = $stageColumn ? $stageIds($stageColumn) : [];

            return $model::query()->withTrashed()
                ->where(fn (Builder $query) => $query->whereNull('deleted_at')
                    ->when($current, fn ($q) => $q->orWhere('id', $current))
                    ->when($inStages, fn ($q, $ids) => $q->orWhereIn('id', $ids)))
                ->get()
                ->map(function ($record) use ($map) {
                    $option = $map($record);
                    $option['label'] .= $record->trashed() ? ' (deleted)' : '';

                    return ['id' => $record->id] + $option;
                })
                ->sortBy(fn (array $option) => mb_strtolower($option['label']), SORT_NATURAL)
                ->values()->all();
        };

        // Designations keep their own order: the master list's serial, most senior first. Each also
        // carries its place in every category it is in (`ladders`: category id => place), so the form
        // can offer the department's own ladder, in that ladder's order.
        $designations = Designation::query()->withTrashed()->with('categories:id')
            ->where(fn (Builder $query) => $query->whereNull('deleted_at')
                ->when($employee?->designation_id, fn ($q, $id) => $q->orWhere('id', $id))
                ->when($stageIds('designation_id'), fn ($q, $ids) => $q->orWhereIn('id', $ids)))
            ->get()
            ->sortBy(fn (Designation $d) => [$d->serial ?? 0, mb_strtolower($d->title)])
            ->map(fn (Designation $d) => [
                'id' => $d->id,
                'label' => $d->title.($d->trashed() ? ' (deleted)' : ''),
                'ladders' => $d->categories->mapWithKeys(fn ($c) => [$c->id => $c->pivot->serial])->all(),
            ])
            ->values()->all();

        return [
            'designations' => $designations,
            // Each department carries the ladder it follows, which decides its designations.
            'departments' => $list(Department::class, 'department_id', fn ($d) => [
                'label' => "{$d->name} ({$d->code})",
                'designation_category_id' => $d->designation_category_id,
            ], 'department_id'),
            'sections' => $list(Section::class, 'section_id', fn ($s) => ['label' => $s->name, 'department_id' => $s->department_id], 'section_id'),
            'units' => $list(Unit::class, 'unit_id', fn ($u) => ['label' => $u->name], 'unit_id'),
            'costCenters' => $list(CostCenter::class, 'cost_center_id', fn ($c) => ['label' => $c->name]),
            'grades' => $list(Grade::class, 'grade_id', fn ($g) => ['label' => (string) $g->code], 'grade_id'),
            'employeeCategories' => $list(EmployeeCategory::class, 'employee_category_id', fn ($c) => ['label' => $c->name]),
            'employmentTypes' => $list(EmploymentType::class, 'employment_type_id', fn ($t) => ['label' => $t->name]),
        ];
    }

    /** What the import dialog lists: each sheet and its columns, required ones first. @return list<array<string, mixed>> */
    private function sheetSummary(): array
    {
        return collect(EmployeeSheets::all())->map(fn ($sheet, $name) => [
            'name' => $name,
            'description' => $sheet['description'],
            'required' => collect($sheet['columns'])->where('required', true)->pluck('heading')->values()->all(),
            'optional' => collect($sheet['columns'])->where('required', false)->pluck('heading')->values()->all(),
        ])->values()->all();
    }

    private function cacheKey(string $token): string
    {
        return "employee-import:{$token}";
    }

    /** A large workbook needs more room than a normal request. */
    private function allowBigImport(): void
    {
        @set_time_limit(300);
        @ini_set('memory_limit', '1024M');
    }

    /** Uploads nobody confirmed are not kept for long. */
    private function forgetOldUploads(): void
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::IMPORT_DIR) as $file) {
            if ($disk->lastModified($file) < now()->subDay()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }

    /**
     * The life cycle as the personal file shows it, newest first: the stage the employee is in now (made from their
     * own post, so every employee has one), then the stages that ended.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * The ACR tab of the file: this employee's ACRs that the person reaches, and whether they may start one.
     *
     * @return array{rows: list<array<string, mixed>>, canCreate: bool}|null
     */
    private function acrSummary(?User $user, Employee $employee): ?array
    {
        if (! $user?->canAny(AcrPermissions::opening())) {
            return null;
        }

        $rows = AcrAccess::scopeAppraisals(AcrAppraisal::query()->where('employee_id', $employee->id), $user)
            ->with('template:id,name')->orderByDesc('period_from')->orderByDesc('id')->get()
            ->map(fn (AcrAppraisal $a) => [
                'id' => $a->id,
                'period' => $a->period_from->format('d-m-Y').' – '.$a->period_to->format('d-m-Y'),
                'template' => $a->template?->name ?? ($a->form['name'] ?? null),
                'status' => $a->status,
                'status_label' => AcrAppraisalController::STATUS_LABELS[$a->status] ?? $a->status,
                'total' => $a->total_points !== null ? (float) $a->total_points : null,
                'final_grade' => $a->final_grade,
            ])->values()->all();

        return [
            'rows' => $rows,
            'canCreate' => AcrPermissions::allows($user, 'appraise') && AcrAccess::reachesEmployee($user, $employee) && ! AcrAccess::isSelf($user, $employee),
        ];
    }

    private function lifeCycleStages(Employee $employee, Carbon $now): array
    {
        ['current' => $current, 'history' => $history] = $employee->lifeCycle();

        $post = fn ($designation, $department, $section, $unit, $grade) => [
            'designation' => $designation?->title,
            'department' => $department?->name,
            'section' => $section?->name,
            'unit' => $unit?->name,
            'grade' => $grade?->code,
        ];

        $stages = [[
            'id' => 'current',
            'current' => true,
            'from_date' => $current['from_date']?->format('d-m-Y'),
            'to_date' => null,
            'duration' => $current['from_date'] ? self::duration((int) $current['from_date']->diffInMonths($now)) : null,
            'ended_by' => null,
            'remarks' => null,
        ] + $post($current['designation'], $current['department'], $current['section'], $current['unit'], $current['grade'])];

        foreach ($history as $stage) {
            $stages[] = [
                'id' => $stage->id,
                'current' => false,
                'from_date' => $stage->from_date->format('d-m-Y'),
                'to_date' => $stage->to_date->format('d-m-Y'),
                'duration' => $stage->to_date >= $stage->from_date ? self::duration((int) $stage->from_date->diffInMonths($stage->to_date->copy()->addDay())) : null,
                'ended_by' => $stage->ended_by,
                'remarks' => $stage->remarks,
            ] + $post($stage->designation, $stage->department, $stage->section, $stage->unit, $stage->grade);
        }

        return $stages;
    }

    /** "6 Years 3 Months" from a number of months. */
    private static function duration(int $months): string
    {
        $years = intdiv($months, 12);
        $rest = $months % 12;

        return match (true) {
            $years > 0 && $rest > 0 => "{$years} ".Str::plural('Year', $years)." {$rest} ".Str::plural('Month', $rest),
            $years > 0 => "{$years} ".Str::plural('Year', $years),
            default => "{$rest} ".Str::plural('Month', $rest),
        };
    }
}
