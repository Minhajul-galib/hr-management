<?php

namespace App\Http\Controllers;

use App\Models\AcrAppraisal;
use App\Models\AcrAppraisalEvent;
use App\Models\AcrTemplate;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\User;
use App\Support\Acr\AcrAccess;
use App\Support\Acr\AcrEmployeeSnapshot;
use App\Support\Acr\AcrForm;
use App\Support\Acr\AcrPermissions;
use App\Support\Acr\AcrScorer;
use App\Support\Employees\EmployeePermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ACR (Performance Appraisal) of employees, under Employee Information.
 *
 * The authorized person of the employee's department (department head) or HR (`appraise acr`) starts an ACR on one of
 * the ACR templates for a period, fills it in like the paper form, and recommends it (submit). The board's decision
 * (`approve acr`) approves it or sends it back with a reason. Who reaches which employees and ACRs is App\Support\Acr\AcrAccess;
 * the points are always worked out by App\Support\Acr\AcrScorer. Every step is kept in the ACR's history.
 */
class AcrAppraisalController extends Controller
{
    private const PER_PAGE_OPTIONS = [25, 50, 100];

    public const STATUS_LABELS = [
        AcrAppraisal::DRAFT => 'Draft',
        AcrAppraisal::SUBMITTED => 'Awaiting approval',
        AcrAppraisal::APPROVED => 'Approved',
    ];

    private const EVENT_LABELS = [
        'created' => 'Started',
        'submitted' => 'Recommended (submitted)',
        'returned' => 'Sent back for correction',
        'approved' => 'Approved',
        'reopened' => 'Reopened',
    ];

    // ----- the list ---------------------------------------------------------------------------

    public function index(Request $request): Response
    {
        $user = $request->user();
        $perPage = (int) $request->query('per_page');
        $filters = [
            'search' => mb_substr(trim((string) $request->query('search')), 0, 100),
            'status' => in_array($request->query('status'), AcrAppraisal::STATUSES, true) ? $request->query('status') : '',
            'department_id' => (string) (int) $request->query('department_id') === '0' ? '' : (string) (int) $request->query('department_id'),
            'year' => preg_match('/^\d{4}$/', (string) $request->query('year')) ? (string) $request->query('year') : '',
            'template_id' => (string) (int) $request->query('template_id') === '0' ? '' : (string) (int) $request->query('template_id'),
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_OPTIONS[0],
        ];

        $query = AcrAccess::scopeAppraisals(AcrAppraisal::query(), $user)
            ->with(['employee:id,employee_code,full_name,deleted_at', 'department:id,name', 'template:id,name']);

        foreach (preg_split('/\s+/u', $filters['search'], -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%'.addcslashes(mb_strtolower($word), '\\%_').'%';
            $query->whereHas('employee', fn (Builder $e) => $e->where(fn (Builder $any) => $any
                ->orWhereRaw('LOWER(employee_code) LIKE ?', [$like])
                ->orWhereRaw('LOWER(full_name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(employee_id) LIKE ?', [$like])));
        }
        if ($filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }
        if ($filters['department_id'] !== '') {
            $query->where('department_id', (int) $filters['department_id']);
        }
        if ($filters['year'] !== '') {
            $query->whereYear('period_to', (int) $filters['year']);
        }
        if ($filters['template_id'] !== '') {
            $query->where('acr_template_id', (int) $filters['template_id']);
        }

        $page = $query->orderByDesc('period_to')->orderByDesc('id')->paginate($filters['per_page'])->withQueryString();

        // The counts and the year's coverage are of everything the person reaches, whatever the filters.
        $year = (int) ($filters['year'] ?: Carbon::today()->year);
        $counts = AcrAccess::scopeAppraisals(AcrAppraisal::query(), $user)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $appraised = AcrAccess::scopeAppraisals(AcrAppraisal::query(), $user)->whereYear('period_to', $year)->distinct()->count('employee_id');
        $employees = AcrAccess::scopeEmployees(Employee::query(), $user)->whereIn('status', ['active', 'inactive'])->count();

        $departments = AcrAccess::seesAll($user)
            ? Department::query()->orderBy('name')->get(['id', 'name', 'code'])
            : Department::query()->whereIn('id', AcrAccess::departmentIds($user))->orderBy('name')->get(['id', 'name', 'code']);

        $years = AcrAccess::scopeAppraisals(AcrAppraisal::query(), $user)->selectRaw('DISTINCT EXTRACT(YEAR FROM period_to) AS y')->pluck('y')
            ->map(fn ($y) => (int) $y)->push(Carbon::today()->year)->unique()->sortDesc()->values();

        return Inertia::render('Acr/Index', [
            'rows' => collect($page->items())->map(fn (AcrAppraisal $a) => [
                'id' => $a->id,
                'employee' => ['id' => $a->employee_id, 'code' => $a->employee?->employee_code, 'name' => $a->employee?->full_name, 'trashed' => (bool) $a->employee?->deleted_at],
                'department' => $a->department?->name,
                'template' => $a->template?->name ?? ($a->form['name'] ?? null),
                'period' => $a->period_from->format('d-m-Y').' – '.$a->period_to->format('d-m-Y'),
                'status' => $a->status,
                'total' => $a->total_points !== null ? (float) $a->total_points : null,
                'final_grade' => $a->final_grade,
                'updated_at' => $a->updated_at?->format('d-m-Y'),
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
            'filters' => $filters,
            'options' => [
                'statuses' => collect(self::STATUS_LABELS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
                'departments' => $departments->map(fn ($d) => ['value' => (string) $d->id, 'label' => "{$d->name} ({$d->code})"])->values(),
                'templates' => AcrTemplate::query()->orderBy('name')->get(['id', 'name'])->map(fn ($t) => ['value' => (string) $t->id, 'label' => $t->name])->values(),
                'years' => $years->map(fn ($y) => ['value' => (string) $y, 'label' => (string) $y])->values(),
            ],
            'stats' => [
                'draft' => (int) ($counts[AcrAppraisal::DRAFT] ?? 0),
                'submitted' => (int) ($counts[AcrAppraisal::SUBMITTED] ?? 0),
                'approved' => (int) ($counts[AcrAppraisal::APPROVED] ?? 0),
                'year' => $year,
                'employees' => $employees,
                'appraised' => $appraised,
            ],
            'scope' => AcrAccess::seesAll($user) ? null : $departments->pluck('name')->values(),
            'can' => [
                'appraise' => AcrPermissions::allows($user, 'appraise'),
                'manage' => AcrPermissions::manages($user),
            ],
        ]);
    }

    /** Employees the person may start an ACR for, a few at a time, for the employee picker. */
    public function lookup(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = AcrAccess::scopeEmployees(Employee::query(), $user)->with('designation:id,title')->orderBy('full_name')->limit(15);

        foreach (preg_split('/\s+/u', mb_substr(trim((string) $request->query('q')), 0, 100), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%'.addcslashes(mb_strtolower($word), '\\%_').'%';
            $query->where(fn (Builder $any) => $any->orWhereRaw('LOWER(employee_code) LIKE ?', [$like])->orWhereRaw('LOWER(full_name) LIKE ?', [$like]));
        }
        // Nobody writes their own ACR.
        $query->where(fn (Builder $q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $user->id));

        return response()->json($query->get(['id', 'employee_code', 'full_name', 'designation_id'])->map(fn (Employee $e) => [
            'id' => $e->id,
            'label' => "{$e->full_name} ({$e->employee_code})",
            'designation_id' => $e->designation_id,
            'designation' => $e->designation?->title,
        ])->values());
    }

    // ----- starting one -----------------------------------------------------------------------

    public function create(Request $request): Response
    {
        $user = $request->user();
        $employee = null;
        if (($id = (int) $request->query('employee')) > 0) {
            $found = Employee::query()->with('designation:id,title')->find($id);
            if ($found && AcrAccess::reachesEmployee($user, $found) && ! AcrAccess::isSelf($user, $found)) {
                $employee = ['id' => $found->id, 'label' => "{$found->full_name} ({$found->employee_code})", 'designation_id' => $found->designation_id, 'designation' => $found->designation?->title];
            }
        }

        $year = Carbon::today()->year;

        return Inertia::render('Acr/Create', [
            'employee' => $employee,
            'templates' => AcrTemplate::query()->where('is_active', true)->with('designations:id')->orderBy('name')->get()->map(fn (AcrTemplate $t) => [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'summary' => $t->summary(),
                'designation_ids' => $t->designations->pluck('id')->all(),
            ])->values(),
            'period' => ['from' => "{$year}-01-01", 'to' => "{$year}-12-31"],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'acr_template_id' => ['required', 'integer', Rule::exists('acr_templates', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'period_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1990-01-01'],
            'period_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_from', 'before_or_equal:2100-12-31'],
        ], [
            'acr_template_id.exists' => 'Choose one of the listed forms.',
            'period_to.after_or_equal' => 'The period ends before it starts.',
        ], ['acr_template_id' => 'form', 'period_from' => 'period from', 'period_to' => 'period to']);

        $employee = Employee::query()->find($data['employee_id']);
        if (! $employee || ! AcrAccess::reachesEmployee($user, $employee)) {
            throw ValidationException::withMessages(['employee_id' => 'Choose one of the employees listed. You can write ACRs only for the departments you are authorized for.']);
        }
        if (AcrAccess::isSelf($user, $employee)) {
            throw ValidationException::withMessages(['employee_id' => 'You cannot write your own ACR.']);
        }
        if (Carbon::parse($data['period_from'])->diffInDays(Carbon::parse($data['period_to'])) > 731) {
            throw ValidationException::withMessages(['period_to' => 'An ACR covers two years at the most.']);
        }

        // One ACR per stretch of time: a period may not overlap another ACR of the same employee.
        $overlap = AcrAppraisal::query()->where('employee_id', $employee->id)
            ->where('period_from', '<=', $data['period_to'])->where('period_to', '>=', $data['period_from'])->first();
        if ($overlap) {
            throw ValidationException::withMessages(['period_from' => 'This employee already has an ACR for '.$overlap->period_from->format('d-m-Y').' – '.$overlap->period_to->format('d-m-Y').'. Periods may not overlap.']);
        }

        $template = AcrTemplate::query()->findOrFail($data['acr_template_id']);

        $appraisal = DB::transaction(function () use ($employee, $template, $data, $user) {
            $appraisal = AcrAppraisal::create([
                'employee_id' => $employee->id,
                'department_id' => $employee->department_id,
                'acr_template_id' => $template->id,
                'period_from' => $data['period_from'],
                'period_to' => $data['period_to'],
                'status' => AcrAppraisal::DRAFT,
                'form' => $template->form(),
                'part_points' => [],
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $appraisal->record('created', null, AcrAppraisal::DRAFT, $user->id);

            return $appraisal;
        });

        return redirect()->route('acr.edit', $appraisal)->with('success', "ACR started for {$employee->full_name}. Fill it in, save as you go, and submit it when it is ready.");
    }

    // ----- one ACR --------------------------------------------------------------------------

    public function show(Request $request, AcrAppraisal $appraisal): Response
    {
        $user = $request->user();
        $this->reach($user, $appraisal);

        return Inertia::render('Acr/Show', [
            'acr' => $this->sheet($appraisal, $user),
            'history' => $appraisal->events()->with('user:id,name')->get()->map(fn (AcrAppraisalEvent $e) => [
                'id' => $e->id,
                'action' => $e->action,
                'label' => self::EVENT_LABELS[$e->action] ?? ucfirst($e->action),
                'to' => $e->to_status,
                'user' => $e->user?->name,
                'remarks' => $e->remarks,
                'at' => $e->created_at?->format('d-m-Y h:i A'),
            ])->values(),
            'can' => $this->abilities($user, $appraisal),
        ]);
    }

    public function print(Request $request, AcrAppraisal $appraisal): Response
    {
        $this->reach($request->user(), $appraisal);

        return Inertia::render('Acr/Print', ['acr' => $this->sheet($appraisal, $request->user())]);
    }

    public function edit(Request $request, AcrAppraisal $appraisal): Response|RedirectResponse
    {
        $user = $request->user();
        $this->reach($user, $appraisal);
        if (! $appraisal->isDraft()) {
            return redirect()->route('acr.show', $appraisal)->with('error', 'Only a draft can be changed. This ACR is '.strtolower(self::STATUS_LABELS[$appraisal->status]).'.');
        }
        abort_if(AcrAccess::isSelf($user, $appraisal->employee), 403, 'You cannot write your own ACR.');

        return Inertia::render('Acr/Edit', [
            'acr' => $this->sheet($appraisal, $user),
            'can' => $this->abilities($user, $appraisal),
        ]);
    }

    /** Saves the draft, and with `action: submit` also recommends it (it must then be complete). */
    public function update(Request $request, AcrAppraisal $appraisal): RedirectResponse
    {
        $user = $request->user();
        $this->reach($user, $appraisal);
        abort_if(AcrAccess::isSelf($user, $appraisal->employee), 403, 'You cannot write your own ACR.');
        if (! $appraisal->isDraft()) {
            return redirect()->route('acr.show', $appraisal)->with('error', 'Only a draft can be changed. This ACR is '.strtolower(self::STATUS_LABELS[$appraisal->status]).'.');
        }

        $form = $appraisal->form;
        $submit = $request->input('action') === 'submit';
        $maySalary = EmployeePermissions::mayViewSalary($user);
        $data = $this->validateSheet($request, $form, $submit, $maySalary);

        DB::transaction(function () use ($appraisal, $form, $data, $submit, $maySalary, $user) {
            $entries = [];
            foreach ($form['parts'] as $part) {
                foreach ($part['items'] as $item) {
                    $entry = $data['scores'][$item['key']] ?? [];
                    $entries[$item['key']] = [
                        'grade' => $item['kind'] === 'grade' ? (self::blank($entry['grade'] ?? null) ? null : strtoupper((string) $entry['grade'])) : null,
                        'value' => $item['kind'] === 'ratio' && is_numeric($entry['value'] ?? null) ? (float) $entry['value'] : null,
                        'out_of' => $item['kind'] === 'ratio' && is_numeric($entry['out_of'] ?? null) ? (float) $entry['out_of'] : null,
                        'points' => $item['kind'] === 'points' && is_numeric($entry['points'] ?? null) ? (float) $entry['points'] : null,
                        'note' => self::blank($entry['note'] ?? null) ? null : trim((string) $entry['note']),
                    ];
                }
            }
            $score = AcrScorer::score($form, $entries);

            // `points` kept with each entry is what the item EARNED (the form's Point column), whatever the kind.
            foreach ($entries as $key => $entry) {
                $appraisal->scores()->updateOrCreate(['item_key' => $key], array_merge($entry, ['points' => $score['items'][$key]]));
            }
            $appraisal->scores()->whereNotIn('item_key', array_keys($entries))->delete();

            $partNotes = [];
            foreach ($form['parts'] as $part) {
                $note = $data['part_notes'][$part['key']] ?? null;
                if (! self::blank($note)) {
                    $partNotes[$part['key']] = trim((string) $note);
                }
            }

            $values = [
                'part_notes' => $partNotes,
                'comments' => self::blank($data['comments'] ?? null) ? null : trim((string) $data['comments']),
                'recommend_promotion' => $data['recommend_promotion'] ?? null,
                'proposed_promotion' => ($data['recommend_promotion'] ?? null) ? (self::blank($data['proposed_promotion'] ?? null) ? null : trim((string) $data['proposed_promotion'])) : null,
                'recommend_increment' => $data['recommend_increment'] ?? null,
                'proposed_increment' => ($data['recommend_increment'] ?? null) ? (self::blank($data['proposed_increment'] ?? null) ? null : trim((string) $data['proposed_increment'])) : null,
                // The total and grade are kept only once every item is scored, so a list never shows a half-done
                // form's grade. The page shows the running sum as the appraiser types.
                'part_points' => array_map(fn ($p) => $p['points'], $score['parts']),
                'total_points' => $score['missing'] ? null : $score['total'],
                'final_grade' => $score['missing'] ? null : $score['grade'],
                'updated_by' => $user->id,
            ];
            // Salary is written only by a role that may see it; otherwise what is saved stays.
            if ($maySalary) {
                $values += [
                    'last_increment_date' => $data['last_increment_date'] ?? null,
                    'last_increment_amount' => $data['last_increment_amount'] ?? null,
                    'current_gross' => $data['current_gross'] ?? null,
                ];
            }
            if ($submit) {
                $values += [
                    'status' => AcrAppraisal::SUBMITTED,
                    'employee_snapshot' => AcrEmployeeSnapshot::for($appraisal->employee, $appraisal->asOf()),
                    'submitted_by' => $user->id,
                    'submitted_at' => now(),
                ];
            }
            $appraisal->update($values);

            if ($submit) {
                $appraisal->record('submitted', AcrAppraisal::DRAFT, AcrAppraisal::SUBMITTED, $user->id);
            }
        });

        return $submit
            ? redirect()->route('acr.show', $appraisal)->with('success', 'ACR recommended and sent for the board\'s decision.')
            : redirect()->route('acr.edit', $appraisal)->with('success', 'Draft saved.');
    }

    // ----- the board's decision, and after ----------------------------------------------------

    public function approve(Request $request, AcrAppraisal $appraisal): RedirectResponse
    {
        $user = $request->user();
        $this->decidable($user, $appraisal);
        $data = $request->validate(['board_decision' => ['nullable', 'string', 'max:5000']], [], ['board_decision' => "board's decision"]);

        DB::transaction(function () use ($appraisal, $data, $user) {
            $decision = self::blank($data['board_decision'] ?? null) ? null : trim((string) $data['board_decision']);
            $appraisal->update(['status' => AcrAppraisal::APPROVED, 'board_decision' => $decision, 'decided_by' => $user->id, 'decided_at' => now()]);
            $appraisal->record('approved', AcrAppraisal::SUBMITTED, AcrAppraisal::APPROVED, $user->id, $decision);
        });

        return redirect()->route('acr.show', $appraisal)->with('success', 'ACR approved.');
    }

    public function sendBack(Request $request, AcrAppraisal $appraisal): RedirectResponse
    {
        $user = $request->user();
        $this->decidable($user, $appraisal);
        $data = $request->validate(['remarks' => ['required', 'string', 'max:2000']], ['remarks.required' => 'Say what needs correcting.']);

        DB::transaction(function () use ($appraisal, $data, $user) {
            // Back to a draft: the personal information is read afresh again until it is recommended once more.
            $appraisal->update(['status' => AcrAppraisal::DRAFT, 'employee_snapshot' => null, 'submitted_by' => null, 'submitted_at' => null]);
            $appraisal->record('returned', AcrAppraisal::SUBMITTED, AcrAppraisal::DRAFT, $user->id, trim($data['remarks']));
        });

        return redirect()->route('acr.show', $appraisal)->with('success', 'ACR sent back to the authorized person for correction.');
    }

    public function reopen(Request $request, AcrAppraisal $appraisal): RedirectResponse
    {
        $user = $request->user();
        $this->reach($user, $appraisal);
        if ($appraisal->status !== AcrAppraisal::APPROVED) {
            return back()->with('error', 'Only an approved ACR can be reopened.');
        }
        $data = $request->validate(['remarks' => ['required', 'string', 'max:2000']], ['remarks.required' => 'Say why it is reopened.']);

        DB::transaction(function () use ($appraisal, $data, $user) {
            $appraisal->update([
                'status' => AcrAppraisal::DRAFT, 'employee_snapshot' => null, 'submitted_by' => null, 'submitted_at' => null,
                'board_decision' => null, 'decided_by' => null, 'decided_at' => null,
            ]);
            $appraisal->record('reopened', AcrAppraisal::APPROVED, AcrAppraisal::DRAFT, $user->id, trim($data['remarks']));
        });

        return redirect()->route('acr.show', $appraisal)->with('success', 'ACR reopened as a draft. The earlier decision is kept in its history.');
    }

    public function destroy(Request $request, AcrAppraisal $appraisal): RedirectResponse
    {
        $this->reach($request->user(), $appraisal);
        if (! $appraisal->isDraft()) {
            return back()->with('error', 'Only a draft can be deleted.');
        }

        $name = $appraisal->employee?->full_name;
        $appraisal->delete();

        return redirect()->route('acr.index')->with('success', "Draft ACR of {$name} deleted.");
    }

    // ----- helpers ------------------------------------------------------------------------------

    private function reach(User $user, AcrAppraisal $appraisal): void
    {
        abort_unless(AcrAccess::reachesAppraisal($user, $appraisal), 403, 'This ACR is of a department you are not authorized for.');
    }

    /** The board decides on a recommended ACR: not the person's own, and not by the one who recommended it. */
    private function decidable(User $user, AcrAppraisal $appraisal): void
    {
        $this->reach($user, $appraisal);
        abort_if(AcrAccess::isSelf($user, $appraisal->employee), 403, 'You cannot decide on your own ACR.');
        if ($appraisal->status !== AcrAppraisal::SUBMITTED) {
            throw ValidationException::withMessages(['status' => 'Only an ACR awaiting approval can be decided on.']);
        }
        if ((int) $appraisal->submitted_by === (int) $user->id && ! AcrPermissions::manages($user)) {
            throw ValidationException::withMessages(['status' => 'You recommended this ACR, so someone else records the board\'s decision.']);
        }
    }

    /** What the person may do with this ACR, for the buttons. @return array<string, bool> */
    private function abilities(User $user, AcrAppraisal $appraisal): array
    {
        $self = AcrAccess::isSelf($user, $appraisal->employee);
        $decide = $appraisal->status === AcrAppraisal::SUBMITTED && AcrPermissions::allows($user, 'approve') && ! $self
            && ((int) $appraisal->submitted_by !== (int) $user->id || AcrPermissions::manages($user));

        return [
            'edit' => $appraisal->isDraft() && AcrPermissions::allows($user, 'appraise') && ! $self,
            'decide' => $decide,
            'recommendedBySelf' => $appraisal->status === AcrAppraisal::SUBMITTED && (int) $appraisal->submitted_by === (int) $user->id && ! AcrPermissions::manages($user),
            'reopen' => $appraisal->status === AcrAppraisal::APPROVED && AcrPermissions::allows($user, 'reopen'),
            'delete' => $appraisal->isDraft() && AcrPermissions::allows($user, 'delete'),
            'salary' => EmployeePermissions::mayViewSalary($user),
        ];
    }

    /**
     * Everything the form shows: the form copy, the personal and official information, the entries and the points.
     *
     * @return array<string, mixed>
     */
    private function sheet(AcrAppraisal $appraisal, User $user): array
    {
        $appraisal->loadMissing(['scores', 'employee', 'department', 'template', 'submitter:id,name', 'decider:id,name']);
        $entries = $appraisal->entries();
        $maySalary = EmployeePermissions::mayViewSalary($user);
        $money = fn ($v) => $v !== null ? (float) $v : null;

        return [
            'id' => $appraisal->id,
            // The heading of the printed form, as on the paper one.
            'company' => Setting::get('acr_company_name', 'Clifton Group'),
            'status' => $appraisal->status,
            'status_label' => self::STATUS_LABELS[$appraisal->status] ?? $appraisal->status,
            'period' => ['from' => $appraisal->period_from->format('d-m-Y'), 'to' => $appraisal->period_to->format('d-m-Y')],
            'form' => $appraisal->form,
            'employee' => ['id' => $appraisal->employee_id, 'trashed' => (bool) $appraisal->employee?->deleted_at] + $appraisal->employeeInfo(),
            'department' => $appraisal->department?->name,
            'template' => ['id' => $appraisal->acr_template_id, 'name' => $appraisal->template?->name ?? ($appraisal->form['name'] ?? null)],
            // Salary is null for a role that may not see it: the form shows "Restricted".
            'official' => $maySalary ? [
                'last_increment_date' => $appraisal->last_increment_date?->format('Y-m-d') ?? '',
                'last_increment_amount' => $money($appraisal->last_increment_amount),
                'current_gross' => $money($appraisal->current_gross),
            ] : null,
            'entries' => (object) $entries,
            'part_notes' => (object) ($appraisal->part_notes ?? []),
            'comments' => $appraisal->comments,
            'recommend_promotion' => $appraisal->recommend_promotion,
            'proposed_promotion' => $appraisal->proposed_promotion,
            'recommend_increment' => $appraisal->recommend_increment,
            'proposed_increment' => $appraisal->proposed_increment,
            'score' => AcrScorer::score($appraisal->form, $entries),
            'board_decision' => $appraisal->board_decision,
            'submitted' => $appraisal->submitted_at ? ['by' => $appraisal->submitter?->name, 'at' => $appraisal->submitted_at->format('d-m-Y h:i A')] : null,
            'decided' => $appraisal->decided_at ? ['by' => $appraisal->decider?->name, 'at' => $appraisal->decided_at->format('d-m-Y h:i A')] : null,
        ];
    }

    /**
     * The entries must be valid whenever they are saved; to submit, every item must be scored and both
     * recommendations answered.
     *
     * @return array<string, mixed>
     */
    private function validateSheet(Request $request, array $form, bool $submit, bool $maySalary): array
    {
        $scale = $form['grade_scale'];
        $letters = array_column($scale, 'letter');
        $rules = [
            'action' => ['nullable', Rule::in(['save', 'submit'])],
            'scores' => ['nullable', 'array'],
            'part_notes' => ['nullable', 'array'],
            'comments' => ['nullable', 'string', 'max:5000'],
            'recommend_promotion' => [$submit ? 'required' : 'nullable', 'boolean'],
            'proposed_promotion' => [$submit && $request->boolean('recommend_promotion') ? 'required' : 'nullable', 'string', 'max:255'],
            'recommend_increment' => [$submit ? 'required' : 'nullable', 'boolean'],
            'proposed_increment' => [$submit && $request->boolean('recommend_increment') ? 'required' : 'nullable', 'string', 'max:255'],
        ];
        $attributes = [];
        foreach ($form['parts'] as $part) {
            $rules["part_notes.{$part['key']}"] = ['nullable', 'string', 'max:2000'];
            foreach ($part['items'] as $item) {
                $at = "scores.{$item['key']}";
                $rules["{$at}.note"] = ['nullable', 'string', 'max:500'];
                $label = $item['label'];
                match ($item['kind']) {
                    'grade' => $rules["{$at}.grade"] = ['nullable', Rule::in($letters)],
                    'ratio' => $rules += ["{$at}.value" => ['nullable', 'numeric', 'min:0', 'max:100000'], "{$at}.out_of" => ['nullable', 'numeric', 'gt:0', 'max:100000']],
                    'points' => $rules["{$at}.points"] = ['nullable', 'numeric', 'min:'.AcrForm::itemMin($item, $scale), 'max:'.AcrForm::itemMax($item, $scale)],
                };
                $attributes += ["{$at}.grade" => $label, "{$at}.value" => $label, "{$at}.out_of" => 'out of', "{$at}.points" => "points of {$label}", "{$at}.note" => 'note'];
            }
        }
        if ($maySalary) {
            $rules += [
                'last_increment_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1990-01-01', 'before_or_equal:today'],
                'last_increment_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
                'current_gross' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            ];
        }

        $validator = Validator::make($request->all(), $rules, [
            'recommend_promotion.required' => 'Answer Yes or No.',
            'recommend_increment.required' => 'Answer Yes or No.',
            'proposed_promotion.required' => 'Write the proposed promotion.',
            'proposed_increment.required' => 'Write the proposed increment.',
            'scores.*.grade.in' => 'Choose one of the grades.',
        ], $attributes + [
            'proposed_promotion' => 'proposed promotion', 'proposed_increment' => 'proposed increment',
            'last_increment_date' => 'last increment date', 'last_increment_amount' => 'last increment amount', 'current_gross' => 'current gross',
        ]);

        $validator->after(function ($validator) use ($request, $form, $submit, $scale) {
            foreach ($form['parts'] as $part) {
                foreach ($part['items'] as $item) {
                    $at = "scores.{$item['key']}";
                    $entry = (array) $request->input($at, []);
                    if ($item['kind'] === 'ratio' && ! $validator->errors()->has("{$at}.value") && ! $validator->errors()->has("{$at}.out_of")) {
                        $value = $entry['value'] ?? null;
                        $outOf = $entry['out_of'] ?? null;
                        if (! self::blank($value) && ! self::blank($outOf) && (float) $value > (float) $outOf) {
                            $validator->errors()->add("{$at}.value", "It cannot be more than the total ({$outOf}).");
                        } elseif (self::blank($value) !== self::blank($outOf)) {
                            $validator->errors()->add(self::blank($value) ? "{$at}.value" : "{$at}.out_of", 'Enter both numbers: the count and the total it is out of.');
                        }
                    }
                    if ($submit && ! $validator->errors()->has($at) && AcrScorer::itemPoints($item, $entry, $scale) === null
                        && ! $validator->errors()->hasAny(["{$at}.grade", "{$at}.value", "{$at}.out_of", "{$at}.points"])) {
                        $validator->errors()->add($at, match ($item['kind']) {
                            'grade' => 'Tick a grade.',
                            'ratio' => 'Enter the count and the total.',
                            default => 'Enter the points.',
                        });
                    }
                }
            }
        });

        return $validator->validate();
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }
}
