<?php

namespace App\Support\Employees;

use App\Models\Employee;
use App\Models\EmployeeAddress;
use App\Models\EmployeeEducation;
use App\Models\EmployeeExperience;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeImportAlias;
use App\Models\EmployeeIdentification;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Imports employees, with their family, education and experience, from ONE workbook (see
 * EmployeeSheets for the layout). Every link to a master (department, designation, unit ...) is a CODE.
 *
 * Two steps, like the master-data import: analyse() works out what an import would do, row by row,
 * and saves nothing; commit() then saves what analyse() found importable.
 *
 * Links to master data are written as NAMES (Human Resources, Senior Executive); MasterMatcher turns them into
 * records. What it cannot match is not an error in the file: it is listed in `unresolved`, with recommendations
 * from the database, for the person to fix on the review screen (`$corrections`), and an employee with an
 * unmatched value waits until it is fixed. A fix can be remembered for the next import.
 *
 * An employee is imported only as a whole: if its Employees row or ANY of its Family / Education /
 * Experience rows has a problem, none of that employee's rows are saved, and the problems are
 * listed so the file can be fixed and uploaded again. The other employees are imported anyway.
 *
 * - A new Employee Code adds an employee (its required columns must be filled); an existing code
 *   updates that employee, and a blank cell keeps what is saved.
 * - If a child sheet has rows for an employee, they REPLACE that employee's saved rows of that sheet;
 *   an employee with no rows there keeps what it has. So uploading the same file twice is safe.
 * - Rows whose Employee Code starts with SAMPLE are the template's examples and are skipped.
 *
 * It works on plain arrays (read() turns the file into them), so the rules are testable without a file.
 */
final class EmployeeImporter
{
    public const MAX_EMPLOYEES = 3000;

    public const MAX_CHILD_ROWS = 15000;

    public const MAX_COLUMNS = 60;

    /** Largest upload accepted, in kilobytes. */
    public const MAX_UPLOAD_KB = 10240;

    private const HEADING_SEARCH_ROWS = 10;

    public const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/';

    private const MAX_LENGTH = ['nid_no' => 50, 'birth_certificate_no' => 50, 'passport_no' => 50, 'tin_no' => 50, 'driving_license_no' => 50, 'mobile' => 30, 'religion' => 50, 'nationality' => 60];

    private const ENUM_ALIASES = [
        'gender' => ['m' => 'male', 'f' => 'female'],
        'marital_status' => ['unmarried' => 'single', 'separated' => 'divorced'],
        'employment_nature' => ['probationary' => 'probation', 'confirmed' => 'permanent', 'regular' => 'permanent', 'contractual' => 'contract'],
        'status' => ['resign' => 'resigned', 'left' => 'resigned', 'terminate' => 'terminated', 'retire' => 'retired'],
        'relation' => ['son' => 'child', 'daughter' => 'child', 'children' => 'child', 'wife' => 'spouse', 'husband' => 'spouse', 'father' => 'father', 'mother' => 'mother'],
    ];

    private MasterMatcher $matcher;

    /** @var array<string, array<string, mixed>> Values that could not be matched, by MasterMatcher::key(). */
    private array $unresolved = [];

    /** @var array<string, array{id: int, trashed: bool, department_id: ?int}>|null lowercase employee code => saved employee */
    private ?array $saved = null;

    // ----- reading the file ----------------------------------------------------------

    /** @return array{max_employees: int, max_child_rows: int, max_mb: int} */
    public static function limits(): array
    {
        return ['max_employees' => self::MAX_EMPLOYEES, 'max_child_rows' => self::MAX_CHILD_ROWS, 'max_mb' => intdiv(self::MAX_UPLOAD_KB, 1024)];
    }

    /**
     * The rows of each of the workbook's employee sheets (Employees, Family, Education, Experience),
     * by sheet name; a sheet the workbook lacks is left out. A .csv holds the Employees sheet only.
     *
     * @return array<string, list<list<mixed>>> Sheet row 1 first.
     *
     * @throws \RuntimeException When the file is not a readable spreadsheet or has too many rows.
     */
    public static function read(string $path, string $extension): array
    {
        try {
            $type = IOFactory::identify($path, ['Xlsx', 'Xls', 'Csv']);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Not a spreadsheet: '.$e->getMessage(), 0, $e);
        }

        if ($type === 'Csv' && in_array(strtolower($extension), ['xlsx', 'xls'], true)) {
            throw new \RuntimeException("File is named .{$extension} but is plain text, not an Excel workbook.");
        }

        $reader = IOFactory::createReader($type);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class implements IReadFilter
        {
            // Untyped parameters: the installed PhpSpreadsheet's interface declares none.
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= EmployeeImporter::MAX_CHILD_ROWS + EmployeeImporter::MAX_EMPLOYEES
                    && Coordinate::columnIndexFromString($columnAddress) <= EmployeeImporter::MAX_COLUMNS;
            }
        });

        $last = Coordinate::stringFromColumnIndex(self::MAX_COLUMNS);
        $rowsOf = function ($sheet) use ($last): array {
            $rows = $sheet->rangeToArray("A1:{$last}".max(1, $sheet->getHighestRow()), null, true, false, false);

            return array_values($rows);
        };

        if ($type === 'Csv') {
            $book = $reader->load($path);
            $sheets = [EmployeeSheets::EMPLOYEES => $rowsOf($book->getSheet(0))];
            $book->disconnectWorksheets();

            return $sheets;
        }

        $wanted = [];
        $info = [];
        foreach ($reader->listWorksheetInfo($path) as $sheet) {
            $info[$sheet['worksheetName']] = (int) $sheet['totalRows'];
            foreach (EmployeeSheets::names() as $canonical) {
                if (strcasecmp(trim($sheet['worksheetName']), $canonical) === 0) {
                    $wanted[$sheet['worksheetName']] = $canonical;
                }
            }
        }

        foreach ($wanted as $actual => $canonical) {
            $limit = ($canonical === EmployeeSheets::EMPLOYEES ? self::MAX_EMPLOYEES : self::MAX_CHILD_ROWS) + self::HEADING_SEARCH_ROWS;
            if (($info[$actual] ?? 0) > $limit) {
                $max = number_format($canonical === EmployeeSheets::EMPLOYEES ? self::MAX_EMPLOYEES : self::MAX_CHILD_ROWS);
                throw new \RuntimeException("The {$canonical} sheet has more than {$max} rows. Split it into several files.");
            }
        }

        if ($wanted === []) {
            return [];
        }

        $reader->setLoadSheetsOnly(array_keys($wanted));
        $book = $reader->load($path);
        $sheets = [];
        foreach ($wanted as $actual => $canonical) {
            $sheets[$canonical] = $rowsOf($book->getSheetByName($actual));
        }
        $book->disconnectWorksheets();

        return $sheets;
    }

    // ----- step 1: what would an import do? ---------------------------------------------

    /**
     * Works out, row by row, what importing these sheets would do. Saves nothing.
     *
     * @param  array<string, list<list<mixed>>>  $sheets  As read() returns them.
     * @param  array<string, array<string, mixed>>  $corrections  What the person decided on the review screen, by MasterMatcher::key().
     * @return array{
     *     fatal: ?string,
     *     sheets: array<string, array{present: bool, rows: int, new: int, update: int, ok: int, error: int, blocked: int, sample: int}>,
     *     problems: list<array{sheet: string, row: int, code: string, level: string, messages: list<string>}>,
     *     employees: array{new: int, update: int, blocked: int, waiting: int},
     *     unresolved: list<array<string, mixed>>,
     *     resolved: list<array<string, mixed>>,
     *     options: array<string, list<array<string, mixed>>>,
     *     preview: list<array<string, mixed>>,
     *     plan: array<string, array<string, mixed>>
     * }
     */
    public function analyse(array $sheets, array $corrections = []): array
    {
        $this->matcher = new MasterMatcher($corrections);
        $this->unresolved = [];
        $result = [
            'fatal' => null,
            'sheets' => [],
            'problems' => [],
            'employees' => ['new' => 0, 'update' => 0, 'blocked' => 0, 'waiting' => 0],
            'unresolved' => [],
            'resolved' => [],
            'options' => [],
            'remember' => [],
            'preview' => [],
            'plan' => [],
        ];
        foreach (EmployeeSheets::names() as $name) {
            $result['sheets'][$name] = ['present' => isset($sheets[$name]), 'rows' => 0, 'new' => 0, 'update' => 0, 'ok' => 0, 'error' => 0, 'blocked' => 0, 'sample' => 0];
        }

        if ($sheets === []) {
            $result['fatal'] = 'None of the sheets '.implode(', ', EmployeeSheets::names()).' was found. Use the template: it has them all (only the Employees sheet is needed).';

            return $result;
        }

        // 1. Read every sheet into rows of cells by column key.
        $rows = [];
        foreach ($sheets as $name => $raw) {
            $read = $this->readSheet($name, $raw);
            if ($read['fatal'] !== null) {
                $result['fatal'] = $read['fatal'];

                return $result;
            }
            $rows[$name] = $read['rows'];
        }

        // The managers a "Reporting To" text can mean: the file's own employees and the saved ones.
        $this->matcher->addRecords('reporting_to', $this->employeeRecords($rows[EmployeeSheets::EMPLOYEES] ?? []));

        // 2. Employees sheet: one plan per employee.
        $plan = [];
        $fileCodes = [];
        foreach ($rows[EmployeeSheets::EMPLOYEES] ?? [] as $row) {
            $code = $row['cells']['employee_code'] ?? '';
            if (self::isSample($code)) {
                $result['sheets'][EmployeeSheets::EMPLOYEES]['sample']++;

                continue;
            }
            $result['sheets'][EmployeeSheets::EMPLOYEES]['rows']++;

            $lower = mb_strtolower($code);
            $parsed = $this->parseEmployeeRow($row['cells'], isset($fileCodes[$lower]) ? $fileCodes[$lower] : null);
            $fileCodes[$lower] ??= $row['row'];

            $key = $lower !== '' ? $lower : '#'.$row['row'];

            // A repeated code: its problem is attached to the first row's employee, which is then not imported.
            if (isset($plan[$key])) {
                $plan[$key]['errors'][EmployeeSheets::EMPLOYEES.':'.$row['row']] = $parsed['errors'];
                $plan[$key]['soft'][EmployeeSheets::EMPLOYEES.':'.$row['row']] = $parsed['soft'];

                continue;
            }

            $plan[$key] = [
                'code' => $code,
                'employee_row' => $row['row'],
                'exists_id' => $parsed['exists_id'],
                'is_new' => $parsed['exists_id'] === null,
                'data' => $parsed['data'],
                'identification' => $parsed['identification'],
                'addresses' => $parsed['addresses'],
                'reporting_code' => $parsed['reporting_code'],
                'family' => [],
                'education' => [],
                'experience' => [],
                'errors' => [],
                'soft' => [],
                'rows' => [],
            ];
            $plan[$key]['errors'][EmployeeSheets::EMPLOYEES.':'.$row['row']] = $parsed['errors'];
            $plan[$key]['soft'][EmployeeSheets::EMPLOYEES.':'.$row['row']] = $parsed['soft'];
            foreach ($parsed['warnings'] as $field => $message) {
                $result['problems'][] = ['sheet' => EmployeeSheets::EMPLOYEES, 'row' => $row['row'], 'code' => $code, 'level' => 'warning', 'messages' => [$message]];
            }
        }

        // 3. Child sheets: rows tied to an employee in this file or already saved.
        foreach (EmployeeSheets::CHILDREN as $name) {
            foreach ($rows[$name] ?? [] as $row) {
                $code = $row['cells']['employee_code'] ?? '';
                if (self::isSample($code)) {
                    $result['sheets'][$name]['sample']++;

                    continue;
                }
                $result['sheets'][$name]['rows']++;

                $lower = mb_strtolower($code);
                $errors = [];
                $saved = $this->savedEmployee($lower);

                if ($code === '') {
                    $errors['Employee Code'] = 'is required: it says whose row this is.';
                } elseif (! isset($plan[$lower]) && $saved === null) {
                    $errors['Employee Code'] = "\"{$code}\" is not in the Employees sheet of this file, and no saved employee has it.";
                } elseif (! isset($plan[$lower]) && $saved['trashed']) {
                    $errors['Employee Code'] = "\"{$code}\" is in the Trash. Restore the employee first.";
                }

                [$values, $rowErrors] = $this->parseChildRow($name, $row['cells']);
                $errors += $rowErrors;

                $key = $lower !== '' ? $lower : '#'.$row['row'];
                if (! isset($plan[$key]) && $code !== '' && $saved !== null && ! $saved['trashed']) {
                    // Rows for an employee that is saved already, but has no row in the Employees sheet.
                    $plan[$key] = $this->childOnlyPlan($code, $saved);
                }
                if (isset($plan[$key])) {
                    $plan[$key]['errors'][$name.':'.$row['row']] = $errors;
                    $plan[$key]['rows'][$name][] = $row['row'];
                    if ($errors === []) {
                        $plan[$key][strtolower($name)][] = $values;
                    }
                } elseif ($errors !== []) {
                    // An unknown employee: nothing to hang the row on, but the problem is still reported.
                    $result['problems'][] = ['sheet' => $name, 'row' => $row['row'], 'code' => $code, 'level' => 'error', 'messages' => self::messages($errors)];
                    $result['sheets'][$name]['error']++;
                }
            }
        }

        // 4. An employee with any problem is not imported at all.
        foreach ($plan as $key => &$employee) {
            $employee['blocked'] = collect($employee['errors'])->contains(fn (array $e) => $e !== []);
            // Blocked only because some value is still to be matched: it waits for the person, it is not wrong.
            $employee['waiting'] = $employee['blocked'] && collect($employee['errors'])->every(
                fn (array $e, string $at) => array_diff_key($e, array_flip($employee['soft'][$at] ?? [])) === [],
            );
        }
        unset($employee);

        $this->checkIdentifications($plan, $result);

        // 5. Report every row.
        foreach ($plan as $employee) {
            $blocked = $employee['blocked'];
            $result['employees'][$blocked ? 'blocked' : ($employee['is_new'] ? 'new' : 'update')]++;
            $result['employees']['waiting'] += $employee['waiting'] ? 1 : 0;

            foreach ($employee['errors'] as $at => $errors) {
                [$sheet, $rowNo] = explode(':', $at);
                $stats = &$result['sheets'][$sheet];
                $hard = array_diff_key($errors, array_flip($employee['soft'][$at] ?? []));

                if ($hard !== []) {
                    $stats['error']++;
                    $result['problems'][] = ['sheet' => $sheet, 'row' => (int) $rowNo, 'code' => $employee['code'], 'level' => 'error', 'messages' => self::messages($hard)];
                } elseif ($errors !== []) {
                    // Only values still to be matched: they are in the red list, not repeated here.
                    $stats['blocked']++;
                } elseif ($blocked) {
                    $stats['blocked']++;
                    $result['problems'][] = ['sheet' => $sheet, 'row' => (int) $rowNo, 'code' => $employee['code'], 'level' => 'blocked', 'messages' => [$employee['waiting']
                        ? 'Not imported yet: a value of this employee still has to be matched (see the red boxes).'
                        : 'Not imported, because another row of this employee has a problem (see above).']];
                } elseif ($sheet === EmployeeSheets::EMPLOYEES) {
                    $stats[$employee['is_new'] ? 'new' : 'update']++;
                } else {
                    $stats['ok']++;
                }
                unset($stats);
            }
        }

        usort($result['problems'], fn ($a, $b) => [$a['sheet'] !== EmployeeSheets::EMPLOYEES, $a['sheet'], $a['row']] <=> [$b['sheet'] !== EmployeeSheets::EMPLOYEES, $b['sheet'], $b['row']]);

        $result['preview'] = collect($plan)->reject(fn ($e) => $e['blocked'])->take(10)->map(fn ($e) => [
            'code' => $e['code'],
            'name' => $e['data']['full_name'] ?? null,
            'status' => $e['is_new'] ? 'new' : 'update',
            'family' => count($e['family']),
            'education' => count($e['education']),
            'experience' => count($e['experience']),
        ])->values()->all();
        $result['unresolved'] = array_values(collect($this->unresolved)->sortByDesc('count')->all());
        foreach (array_unique(array_column($result['unresolved'], 'field')) as $field) {
            $result['options'][$field] = $this->matcher->options($field);
        }
        $result['resolved'] = array_values(array_map(
            fn (array $a) => ['key' => $a['key'], 'field' => $a['field'], 'heading' => $this->matcher->heading($a['field']), 'text' => $a['original'], 'label' => $a['label'], 'via' => $a['via']],
            array_filter($this->matcher->applied(), fn (array $a) => $a['via'] === 'you' || $a['via'] === 'remembered'),
        ));
        $result['remember'] = array_values(array_filter($this->matcher->applied(), fn (array $a) => $a['remember']));
        $result['plan'] = $plan;

        return $result;
    }

    // ----- step 2: save ----------------------------------------------------------------

    /**
     * Saves every employee analyse() found importable, each in its own transaction.
     *
     * @param  array<string, mixed>  $analysis  What analyse() returned.
     * @return array{created: int, updated: int, skipped: int, family: int, education: int, experience: int, failed: list<array{code: string, message: string}>, warnings: list<string>}
     */
    public function commit(array $analysis, ?int $userId = null): array
    {
        $done = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'family' => 0, 'education' => 0, 'experience' => 0, 'failed' => [], 'warnings' => []];
        $reporting = [];

        foreach ($analysis['plan'] as $employee) {
            if ($employee['blocked']) {
                $done['skipped']++;

                continue;
            }

            try {
                DB::transaction(function () use ($employee, $userId, &$done, &$reporting) {
                    $model = $employee['exists_id'] !== null ? Employee::findOrFail($employee['exists_id']) : null;

                    if ($employee['employee_row'] !== null) {
                        if ($model === null) {
                            $model = Employee::create($employee['data'] + ['created_by' => $userId, 'updated_by' => $userId]);
                            $model->forceFill(['employee_id' => $model->makeEmployeeId()])->saveQuietly();
                            $done['created']++;
                        } else {
                            $model->fill($employee['data'] + ['updated_by' => $userId])->save();
                            $done['updated']++;
                        }
                    }

                    // Rows for an employee that has no row in the Employees sheet only touch the child sheets.
                    $model ??= Employee::findOrFail($employee['exists_id']);

                    if ($employee['identification'] !== []) {
                        EmployeeIdentification::updateOrCreate(['employee_id' => $model->id], $employee['identification']);
                    }
                    foreach ($employee['addresses'] as $type => $values) {
                        EmployeeAddress::updateOrCreate(['employee_id' => $model->id, 'type' => $type], $values);
                    }

                    foreach ([
                        'family' => [EmployeeFamilyMember::class, 'familyMembers'],
                        'education' => [EmployeeEducation::class, 'educations'],
                        'experience' => [EmployeeExperience::class, 'experiences'],
                    ] as $key => [$class, $relation]) {
                        if ($employee[$key] === []) {
                            continue; // nothing in the file: keep what is saved
                        }
                        $model->{$relation}()->delete();
                        foreach (array_values($employee[$key]) as $i => $values) {
                            $class::create($values + ['employee_id' => $model->id, 'sort' => $i]);
                            $done[$key]++;
                        }
                    }

                    if ($employee['reporting_code'] !== null) {
                        $reporting[] = [$model->id, $employee['reporting_code'], $employee['code']];
                    }
                });
            } catch (UniqueConstraintViolationException) {
                $done['failed'][] = ['code' => $employee['code'], 'message' => 'Another employee with this code was saved while the file was being imported.'];
            } catch (\Throwable $e) {
                report($e);
                $done['failed'][] = ['code' => $employee['code'], 'message' => 'Could not be saved. Nothing of this employee was changed.'];
            }
        }

        // What the person asked to be remembered: the same text means the same record next time.
        foreach ($analysis['remember'] ?? [] as $decision) {
            EmployeeImportAlias::updateOrCreate(
                ['field' => $decision['field'], 'scope_id' => $decision['scope'], 'alias' => $decision['alias']],
                ['original' => mb_substr((string) $decision['original'], 0, 255), 'target_id' => $decision['target_id'], 'created_by' => $userId],
            );
        }

        // Managers are linked last, once every employee of the file is saved.
        foreach ($reporting as [$id, $managerCode, $code]) {
            $manager = DB::table('employees')->whereRaw('LOWER(employee_code) = ?', [mb_strtolower($managerCode)])->whereNull('deleted_at')->value('id');
            if ($manager === null || $manager === $id) {
                $done['warnings'][] = "{$code}: Reporting To \"{$managerCode}\" was not saved, so that link is empty.";

                continue;
            }
            DB::table('employees')->where('id', $id)->update(['reporting_to_id' => $manager]);
        }

        return $done;
    }

    // ----- one sheet's rows ---------------------------------------------------------------

    /**
     * Finds the heading row and returns the data rows as cells keyed by column key.
     *
     * @param  list<list<mixed>>  $raw
     * @return array{fatal: ?string, rows: list<array{row: int, cells: array<string, string>}>}
     */
    private function readSheet(string $name, array $raw): array
    {
        $columns = EmployeeSheets::sheet($name)['columns'];
        $wanted = [];
        foreach ($columns as $column) {
            foreach ([$column['heading'], ...$column['aliases']] as $heading) {
                $wanted[EmployeeSheets::normalise($heading)] ??= $column['key'];
            }
        }

        // The heading row: the first of the top rows that names the Employee Code column.
        $headerAt = null;
        $map = [];
        foreach (array_slice($raw, 0, self::HEADING_SEARCH_ROWS) as $i => $cells) {
            $found = [];
            foreach ($cells as $index => $cell) {
                $key = $wanted[EmployeeSheets::normalise((string) $this->clean($cell))] ?? null;
                if ($key !== null && ! isset($found[$key])) {
                    $found[$key] = $index;
                }
            }
            if (isset($found['employee_code'])) {
                $headerAt = $i;
                $map = $found;
                break;
            }
        }

        if ($headerAt === null) {
            return ['fatal' => "The {$name} sheet needs a heading row with \"Employee Code\" in it (rows 1 to ".self::HEADING_SEARCH_ROWS.'). Use the template.', 'rows' => []];
        }

        $missing = [];
        foreach ($columns as $column) {
            if ($column['required'] && ! isset($map[$column['key']])) {
                $missing[] = $column['heading'];
            }
        }
        if ($missing !== []) {
            return ['fatal' => "The {$name} sheet is missing the column".(count($missing) > 1 ? 's' : '').': '.implode(', ', $missing).'.', 'rows' => []];
        }

        $rows = [];
        foreach (array_slice($raw, $headerAt + 1, null, true) as $i => $cells) {
            $row = [];
            foreach ($map as $key => $index) {
                $row[$key] = $this->clean($cells[$index] ?? null);
            }
            if (implode('', $row) === '') {
                continue; // an empty row
            }
            $rows[] = ['row' => $i + 1, 'cells' => $row];
        }

        return ['fatal' => null, 'rows' => $rows];
    }

    // ----- the Employees row ------------------------------------------------------------------

    /**
     * @param  array<string, string>  $cells
     * @return array{exists_id: ?int, data: array<string, mixed>, identification: array<string, string>, addresses: array<string, array<string, string>>, reporting_code: ?string, errors: array<string, string>, warnings: array<string, string>}
     */
    private function parseEmployeeRow(array $cells, ?int $firstRow): array
    {
        $errors = [];
        $warnings = [];
        $data = [];
        $identification = [];
        $addresses = [];
        $reportingCode = null;
        $soft = []; // headings whose value is only waiting to be matched, not wrong

        $code = $cells['employee_code'] ?? '';
        $saved = $this->savedEmployee(mb_strtolower($code));
        $isNew = $saved === null;

        if ($code === '') {
            $errors['Employee Code'] = 'is required.';
        } elseif (! preg_match(self::CODE_PATTERN, $code) || mb_strlen($code) > 50) {
            $errors['Employee Code'] = 'may use letters, numbers and - _ . / only (no spaces), up to 50 characters.';
        } elseif ($firstRow !== null) {
            $errors['Employee Code'] = "appears more than once in this sheet (first on row {$firstRow}).";
        } elseif ($saved !== null && $saved['trashed']) {
            $errors['Employee Code'] = 'belongs to an employee in the Trash. Restore that employee first.';
        }
        // The saved code is the key rows are matched on: an update never rewrites it (E1 stays E1 for a row that says e1).
        if ($code !== '' && $isNew) {
            $data['employee_code'] = $code;
        }

        foreach (EmployeeSheets::sheet(EmployeeSheets::EMPLOYEES)['columns'] as $column) {
            $key = $column['key'];
            if ($key === 'employee_code') {
                continue;
            }
            $text = $cells[$key] ?? '';

            if ($text === '') {
                if ($column['required'] && $isNew) {
                    $errors[$column['heading']] = 'is required to add an employee.';
                }

                continue;
            }

            // A link to master data (or to a manager) is written as a name: match it, or set it aside to be fixed.
            if ($column['type'] === 'lookup' || $key === 'reporting_to') {
                $scope = $key === 'section' ? (int) ($data['department_id'] ?? $saved['department_id'] ?? 0) : 0;
                $match = $this->matcher->resolve($key, $text, $scope);

                if ($match['status'] === 'empty') { // the person chose to leave it empty
                    if ($column['required'] && $isNew) {
                        $errors[$column['heading']] = 'is required to add an employee, so it cannot be left empty.';
                    }
                } elseif ($match['status'] === 'unmatched') {
                    $errors[$column['heading']] = $this->unmatchedMessage($key, $text, $match);
                    $soft[] = $column['heading'];
                    $this->noteUnresolved($column, $text, $scope, $match, $code);
                } elseif ($key === 'reporting_to') {
                    if (mb_strtolower((string) $match['id']) === mb_strtolower($code)) {
                        $errors[$column['heading']] = 'cannot be the employee themself.';
                    } else {
                        $reportingCode = (string) $match['id'];
                    }
                } else {
                    $data[$key.'_id'] = $match['id'];
                }

                continue;
            }

            [$value, $error] = $this->convert($column, $text);
            if ($error !== null) {
                $errors[$column['heading']] = $error;

                continue;
            }

            switch (true) {
                case in_array($key, ['nid_no', 'birth_certificate_no', 'passport_no', 'tin_no', 'driving_license_no'], true):
                    $identification[$key] = $value;
                    break;
                case str_starts_with($key, 'present_') || str_starts_with($key, 'permanent_'):
                    [$type, $field] = explode('_', $key, 2);
                    $addresses[$type][$field] = $value;
                    break;
                default:
                    $data[$key] = $value;
            }
        }

        if (isset($data['confirmation_date'], $data['joining_date']) && $data['confirmation_date'] < $data['joining_date']) {
            $warnings['Confirmation Date'] = 'Confirmation Date is before the Joining Date.';
        }

        if ($isNew && ! isset($data['status'])) {
            $data['status'] = 'active';
        }

        return [
            'exists_id' => $saved !== null && ! $saved['trashed'] ? $saved['id'] : null,
            'data' => $data,
            'identification' => $identification,
            'addresses' => $addresses,
            'reporting_code' => $reportingCode,
            'errors' => $errors,
            'soft' => $soft,
            'warnings' => $warnings,
        ];
    }

    private function unmatchedMessage(string $field, string $text, array $match): string
    {
        $label = $this->matcher->label($field);

        return match ($match['reason'] ?? 'unknown') {
            'ambiguous' => "\"{$text}\" matches more than one {$label}: choose which.",
            'trashed' => "\"{$text}\" is a {$label} in the Trash.",
            'other_department' => "\"{$text}\" is a section of another department.",
            default => "\"{$text}\" is not a {$label} in the system yet.",
        };
    }

    /**
     * Remembers a value that could not be matched, once per distinct text: how many employees have it,
     * which, and the closest records, so the review screen can ask about it once.
     *
     * @param  array<string, mixed>  $column
     * @param  array<string, mixed>  $match
     */
    private function noteUnresolved(array $column, string $text, int $scope, array $match, string $code): void
    {
        $key = $match['key'];
        $this->unresolved[$key] ??= [
            'key' => $key,
            'field' => $column['key'],
            'heading' => $column['heading'],
            'label' => $this->matcher->label($column['key']),
            'scope' => $scope,
            'scope_label' => $scope > 0 ? $this->matcher->labelOf('department', $scope) : null,
            'text' => $text,
            'edited' => $match['edited'] ?? null,
            'reason' => $match['reason'] ?? 'unknown',
            'suggestions' => $match['suggestions'] ?? [],
            'required' => (bool) $column['required'],
            'count' => 0,
            'employees' => [],
        ];

        $this->unresolved[$key]['count']++;
        if ($code !== '' && count($this->unresolved[$key]['employees']) < 5) {
            $this->unresolved[$key]['employees'][] = $code;
        }
    }

    /**
     * The people a "Reporting To" can mean, for the matcher: the file's own employees and the saved ones.
     *
     * @param  list<array{row: int, cells: array<string, string>}>  $employeeRows
     * @return list<array<string, mixed>>
     */
    private function employeeRecords(array $employeeRows): array
    {
        $record = fn (string $code, string $name) => [
            'id' => $code, 'code' => $code, 'label' => $name !== '' ? "{$name} ({$code})" : $code,
            'norms' => $name !== '' ? [MasterMatcher::normalise($name)] : [], 'trashed' => false,
        ];

        $records = [];
        $named = [];
        foreach ($employeeRows as $row) {
            $code = $row['cells']['employee_code'] ?? '';
            $name = $row['cells']['full_name'] ?? '';
            if ($code === '' || self::isSample($code)) {
                continue;
            }
            $records[] = $record($code, $name);
            if ($name !== '') {
                $named[mb_strtolower($code)] = true; // a row without a name leaves the saved name in play
            }
        }

        foreach (DB::table('employees')->whereNull('deleted_at')->get(['employee_code', 'full_name']) as $employee) {
            if (! isset($named[mb_strtolower($employee->employee_code)])) {
                $records[] = $record($employee->employee_code, (string) $employee->full_name);
            }
        }

        return $records;
    }

    /**
     * @param  array<string, string>  $cells
     * @return array{0: array<string, mixed>, 1: array<string, string>} values to save, problems by column heading
     */
    private function parseChildRow(string $sheet, array $cells): array
    {
        $values = [];
        $errors = [];

        foreach (EmployeeSheets::sheet($sheet)['columns'] as $column) {
            $key = $column['key'];
            if ($key === 'employee_code') {
                continue;
            }
            $text = $cells[$key] ?? '';

            if ($text === '') {
                if ($column['required']) {
                    $errors[$column['heading']] = 'is required.';
                }
                $values[$key] = $column['type'] === 'yesno' ? false : null;

                continue;
            }

            [$value, $error] = $this->convert($column, $text);
            if ($error !== null) {
                $errors[$column['heading']] = $error;

                continue;
            }
            $values[$key] = $value;
        }

        if ($sheet === EmployeeSheets::FAMILY && ($values['nominee_share'] ?? null) !== null && empty($values['is_nominee'])) {
            $values['is_nominee'] = true; // a share only makes sense for a nominee
        }
        if ($sheet === EmployeeSheets::EXPERIENCE && ($values['from_date'] ?? null) && ($values['to_date'] ?? null) && $values['to_date'] < $values['from_date']) {
            $errors['To'] = 'is before the From date.';
        }

        return [$values, $errors];
    }

    /**
     * The plan of an employee that is saved already and has no row in the Employees sheet, only family,
     * education or experience rows.
     *
     * @param  array{id: int, trashed: bool, department_id: ?int}  $saved
     * @return array<string, mixed>
     */
    private function childOnlyPlan(string $code, array $saved): array
    {
        return [
            'code' => $code,
            'employee_row' => null,
            'exists_id' => $saved['id'],
            'is_new' => false,
            'data' => [],
            'identification' => [],
            'addresses' => [],
            'reporting_code' => null,
            'family' => [],
            'education' => [],
            'experience' => [],
            'errors' => [],
            'soft' => [],
            'rows' => [],
        ];
    }

    // ----- cells ------------------------------------------------------------------------------

    /**
     * One cell, as the column's type wants it.
     *
     * @param  array<string, mixed>  $column
     * @return array{0: mixed, 1: ?string} [value, problem]
     */
    private function convert(array $column, string $text): array
    {
        $key = $column['key'];

        switch ($column['type']) {
            case 'date':
                $date = self::parseDate($text);

                return $date === null
                    ? [null, 'is not a date. Write it as day-month-year, e.g. 25-01-2025.']
                    : [$date->toDateString(), null];

            case 'enum':
                $value = $this->enumValue($key, $column['values'], $text);

                return $value === null
                    ? [null, 'must be one of: '.implode(', ', $column['values']).'.']
                    : [$value, null];

            case 'employee':
                if (! preg_match(self::CODE_PATTERN, $text)) {
                    return [null, 'is not a valid employee code.'];
                }
                // Whether the manager exists is settled at the end (the manager may be later in this very file).
                return [$text, null];

            case 'yesno':
                $t = mb_strtolower($text);

                return match (true) {
                    in_array($t, ['yes', 'y', 'true', '1'], true) => [true, null],
                    in_array($t, ['no', 'n', 'false', '0'], true) => [false, null],
                    default => [null, 'must be Yes or No.'],
                };

            case 'int':
                if (! preg_match('/^\d{1,4}$/', $text) || (int) $text < 1900 || (int) $text > 2100) {
                    return [null, 'must be a year, e.g. 2018.'];
                }

                return [(int) $text, null];

            case 'decimal':
                if (! is_numeric($text) || (float) $text < 0 || (float) $text > 100) {
                    return [null, 'must be a number from 0 to 100.'];
                }

                return [round((float) $text, 2), null];

            default:
                $max = self::MAX_LENGTH[$key] ?? 255;

                return mb_strlen($text) > $max ? [null, "is longer than {$max} characters."] : [$text, null];
        }
    }

    private function enumValue(string $key, array $values, string $text): ?string
    {
        if ($key === 'blood_group') {
            $t = strtoupper(preg_replace('/\s+/', '', $text));
            $t = str_replace(['POSITIVE', '+VE', 'POS'], '+', $t);
            $t = str_replace(['NEGATIVE', '-VE', 'NEG'], '-', $t);

            return in_array($t, $values, true) ? $t : null;
        }

        $t = mb_strtolower(trim($text));
        $t = self::ENUM_ALIASES[$key][$t] ?? $t;

        return in_array($t, $values, true) ? $t : null;
    }

    /** Day-first dates as typed in the old system, and Excel's own date numbers. */
    public static function parseDate(string $text): ?Carbon
    {
        $text = trim($text);

        // An Excel date number (the reader hands dates over as numbers), with or without a time part.
        if (preg_match('/^\d{1,5}(\.\d+)?$/', $text) && (float) $text >= 1 && (float) $text < 80000) {
            $date = Carbon::create(1899, 12, 30)->addDays((int) floor((float) $text));

            return self::sensible($date);
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T]/', $text, $m)) {
            $text = $m[1];
        }
        if (preg_match('/^\d{8}$/', $text)) {
            $text = in_array(substr($text, 0, 2), ['19', '20'], true)
                ? substr($text, 0, 4).'-'.substr($text, 4, 2).'-'.substr($text, 6, 2)
                : substr($text, 0, 2).'-'.substr($text, 2, 2).'-'.substr($text, 4, 4);
        }

        foreach (['d-m-Y', 'd/m/Y', 'd.m.Y', 'Y-m-d', 'Y/m/d', 'd-M-Y', 'd M Y', 'd-F-Y', 'd F Y'] as $format) {
            $date = \DateTime::createFromFormat('!'.$format, $text);
            $errors = \DateTime::getLastErrors();

            if ($date !== false && (! $errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return self::sensible(Carbon::instance($date));
            }
        }

        return null;
    }

    private static function sensible(Carbon $date): ?Carbon
    {
        return $date->year >= 1900 && $date->year <= 2100 ? $date : null;
    }

    private static function isSample(string $code): bool
    {
        return str_starts_with(mb_strtoupper($code), EmployeeSheets::SAMPLE_PREFIX);
    }

    /** A cell as plain text: numbers without exponents or ".0", blanks and stray spaces trimmed. */
    private function clean(mixed $value): string
    {
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return '1';
        }
        if (is_float($value) || is_int($value)) {
            $value = floor($value) == $value && abs($value) < 1e15 ? sprintf('%.0f', $value) : rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        }

        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string) $value) ?? '';
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim(preg_replace('/[ \t]+/', ' ', $text) ?? $text);
    }

    // ----- what is saved already ------------------------------------------------------------------

    /** @return array{id: int, trashed: bool, department_id: ?int}|null */
    private function savedEmployee(string $lowerCode): ?array
    {
        $this->saved ??= DB::table('employees')->select('id', 'employee_code', 'department_id', 'deleted_at')->get()
            ->mapWithKeys(fn ($row) => [mb_strtolower($row->employee_code) => [
                'id' => (int) $row->id,
                'trashed' => $row->deleted_at !== null,
                'department_id' => $row->department_id !== null ? (int) $row->department_id : null,
            ]])
            ->all();

        return $this->saved[$lowerCode] ?? null;
    }

    /**
     * The same NID on two employees is almost always a mistake, but real data has it, so it is a
     * warning on the row, not a reason to refuse the employee.
     *
     * @param  array<string, array<string, mixed>>  $plan
     * @param  array<string, mixed>  $result
     */
    private function checkIdentifications(array $plan, array &$result): void
    {
        $byNid = [];
        foreach ($plan as $employee) {
            $nid = $employee['identification']['nid_no'] ?? null;
            if ($nid !== null) {
                $byNid[$nid][] = $employee;
            }
        }
        if ($byNid === []) {
            return;
        }

        $others = [];
        foreach (array_chunk(array_keys($byNid), 1000) as $chunk) {
            foreach (DB::table('employee_identifications as i')->join('employees as e', 'e.id', '=', 'i.employee_id')
                ->whereIn('i.nid_no', $chunk)->select('i.nid_no', 'e.employee_code')->get() as $row) {
                $others[$row->nid_no][] = $row->employee_code;
            }
        }

        foreach ($byNid as $nid => $employees) {
            foreach ($employees as $employee) {
                $same = array_merge(
                    array_map(fn ($e) => $e['code'], array_filter($employees, fn ($e) => $e['code'] !== $employee['code'])),
                    array_filter($others[$nid] ?? [], fn ($code) => strcasecmp($code, $employee['code']) !== 0),
                );
                if ($same !== []) {
                    $result['problems'][] = [
                        'sheet' => EmployeeSheets::EMPLOYEES, 'row' => $employee['employee_row'] ?? 0, 'code' => $employee['code'], 'level' => 'warning',
                        'messages' => ['NID Number '.$nid.' is also used by '.implode(', ', array_slice(array_unique($same), 0, 3)).'.'],
                    ];
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $errors  problems by column heading
     * @return list<string>
     */
    private static function messages(array $errors): array
    {
        return array_map(fn (string $heading, string $message) => "{$heading} {$message}", array_keys($errors), $errors);
    }
}
