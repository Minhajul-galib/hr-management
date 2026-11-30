<?php

namespace Tests\Feature;

use App\Models\CostCenter;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeCategory;
use App\Models\EmploymentType;
use App\Models\Grade;
use App\Models\PayScale;
use App\Models\Section;
use App\Models\Unit;
use App\Models\User;
use App\Support\Employees\EmployeeImporter;
use App\Support\Employees\EmployeeSheets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The employee import: one workbook with the Employees, Family, Education and Experience sheets, every
 * link to a master written as its code, an employee imported only as a whole.
 */
class EmployeeImportTest extends TestCase
{
    use RefreshDatabase;

    private Department $hr;

    private Department $merch;

    private Designation $designation;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hr = Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR']);
        $this->merch = Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER']);
        $this->designation = Designation::create(['designation_category_id' => $this->designationCategory()->id, 'code' => '202', 'title' => 'Senior Executive', 'serial' => 12]);
        $this->unit = Unit::create(['unit_code' => 'F01-HO', 'name' => 'Head Office']);
    }

    // ----- helpers --------------------------------------------------------------------------

    /** A sheet as read(): the heading row, then one row per [column key => cell] array. */
    private function sheet(string $name, array $rows): array
    {
        $columns = EmployeeSheets::sheet($name)['columns'];
        $out = [array_column($columns, 'heading')];
        foreach ($rows as $row) {
            $out[] = array_map(fn ($column) => $row[$column['key']] ?? null, $columns);
        }

        return $out;
    }

    /** A valid new employee row, with whatever is given on top. */
    private function emp(string $code, array $with = []): array
    {
        return $with + [
            'employee_code' => $code, 'full_name' => "Employee {$code}", 'department' => 'Human Resources', 'designation' => 'Senior Executive', 'joining_date' => '25-01-2025',
        ];
    }

    private function analyse(array $sheets): array
    {
        return (new EmployeeImporter)->analyse($sheets);
    }

    private function importNow(array $sheets, ?int $userId = null): array
    {
        $importer = new EmployeeImporter;
        $analysis = $importer->analyse($sheets);
        $this->assertNull($analysis['fatal']);

        return $importer->commit($analysis, $userId);
    }

    private function problemsFor(array $analysis, string $code): array
    {
        return array_values(array_filter($analysis['problems'], fn ($p) => $p['code'] === $code && $p['level'] === 'error'));
    }

    // ----- a good row -----------------------------------------------------------------------

    public function test_a_row_with_the_required_columns_adds_an_employee(): void
    {
        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E125')])]);

        $this->assertSame(['new' => 1, 'update' => 0, 'blocked' => 0, 'waiting' => 0], $analysis['employees']);
        $this->assertSame([], $analysis['problems']);

        $user = User::factory()->create();
        $done = $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E125')])], $user->id);

        $this->assertSame(1, $done['created']);
        $employee = Employee::firstWhere('employee_code', 'E125');
        $this->assertSame($this->hr->id, $employee->department_id);
        $this->assertSame($this->designation->id, $employee->designation_id);
        $this->assertSame('2025-01-25', $employee->joining_date->toDateString());
        $this->assertSame('active', $employee->status, 'a new employee is active unless the sheet says otherwise');
        $this->assertSame(sprintf('EMP-2025-%05d', $employee->id), $employee->employee_id);
        $this->assertSame($user->id, $employee->created_by);
    }

    public function test_everything_else_is_optional(): void
    {
        // Only code, name, department, designation and joining date: no unit, grade, dates of birth, IDs, addresses.
        $done = $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1')])]);

        $this->assertSame(1, $done['created']);
        $employee = Employee::firstWhere('employee_code', 'E1');
        $this->assertNull($employee->unit_id);
        $this->assertNull($employee->date_of_birth);
        $this->assertNull($employee->identification);
        $this->assertCount(0, $employee->addresses);
    }

    public function test_every_field_of_the_employees_sheet_is_saved_in_its_own_place(): void
    {
        $section = Section::create(['code' => '701', 'name' => 'HR Operations', 'department_id' => $this->hr->id]);
        $costCenter = CostCenter::create(['code' => '801', 'name' => 'HO Admin']);
        $category = EmployeeCategory::create(['code' => '901', 'name' => 'Officer']);
        $type = EmploymentType::create(['code' => '1001', 'name' => 'Full Time']);
        $grade = Grade::create(['code' => '301', 'type' => Grade::GROUP_MALE, 'pay_scale_id' => PayScale::firstWhere('name', 'Group')->id]);

        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E125', [
            'name_bn' => 'মোঃ রাশেদুল ইসলাম', 'father_name' => 'Md. Abdul Karim', 'mother_name' => 'Mrs. Rashida Begum',
            'date_of_birth' => '15-06-1992', 'gender' => 'Male', 'blood_group' => 'B+', 'marital_status' => 'Married', 'religion' => 'Islam', 'nationality' => 'Bangladeshi',
            'section' => '701', 'unit' => 'F01-HO', 'cost_center' => '801', 'grade' => '301', 'employee_category' => '901', 'employment_type' => '1001',
            'employment_nature' => 'Permanent', 'confirmation_date' => '25-07-2025', 'status' => 'Active',
            'nid_no' => '1992345678901', 'tin_no' => '987654321234',
            'present_village_road' => 'House # 12, Road # 3', 'present_district' => 'Dhaka', 'present_country' => 'Bangladesh',
            'permanent_village_road' => 'Village X', 'permanent_district' => 'Cumilla',
        ])])]);

        $e = Employee::firstWhere('employee_code', 'E125')->load('identification', 'addresses');
        $this->assertSame('মোঃ রাশেদুল ইসলাম', $e->name_bn);
        $this->assertSame('1992-06-15', $e->date_of_birth->toDateString());
        $this->assertSame(['male', 'B+', 'married'], [$e->gender, $e->blood_group, $e->marital_status]);
        $this->assertSame([$section->id, $this->unit->id, $costCenter->id, $grade->id, $category->id, $type->id], [$e->section_id, $e->unit_id, $e->cost_center_id, $e->grade_id, $e->employee_category_id, $e->employment_type_id]);
        $this->assertSame(['permanent', '2025-07-25'], [$e->employment_nature, $e->confirmation_date->toDateString()]);
        $this->assertSame(['1992345678901', '987654321234'], [$e->identification->nid_no, $e->identification->tin_no]);
        $this->assertSame('House # 12, Road # 3', $e->addresses->firstWhere('type', 'present')->village_road);
        $this->assertSame('Cumilla', $e->addresses->firstWhere('type', 'permanent')->district);
    }

    // ----- required columns and codes ----------------------------------------------------------

    public function test_a_new_employee_must_have_the_required_columns_and_each_missing_one_is_named(): void
    {
        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [
            ['employee_code' => 'E1', 'full_name' => 'No Department'],
        ])]);

        $messages = $analysis['problems'][0]['messages'];
        $this->assertContains('Department is required to add an employee.', $messages);
        $this->assertContains('Designation is required to add an employee.', $messages);
        $this->assertContains('Joining Date is required to add an employee.', $messages);
        $this->assertSame(['new' => 0, 'update' => 0, 'blocked' => 1, 'waiting' => 0], $analysis['employees']);
    }

    public function test_a_name_the_system_does_not_know_waits_in_the_red_list_with_recommendations(): void
    {
        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['department' => 'Humen Resorces', 'unit' => 'Head Ofice'])])]);

        // The employee waits; the problem list does not repeat what the red list already says.
        $this->assertSame(['new' => 0, 'update' => 0, 'blocked' => 1, 'waiting' => 1], $analysis['employees']);
        $this->assertSame([], array_filter($analysis['problems'], fn ($p) => $p['level'] === 'error'));

        $byField = collect($analysis['unresolved'])->keyBy('field');
        $this->assertSame(['department', 'unit'], $byField->keys()->sort()->values()->all());

        $department = $byField['department'];
        $this->assertSame(['Humen Resorces', 'Department', 'unknown', true, 1, ['E1']], [$department['text'], $department['heading'], $department['reason'], $department['required'], $department['count'], $department['employees']]);
        $this->assertSame($this->hr->id, $department['suggestions'][0]['id'], 'the closest department is recommended first');
        $this->assertSame('Human Resources (101)', $department['suggestions'][0]['label']);
        $this->assertGreaterThan(50, $department['suggestions'][0]['score']);

        $this->assertFalse($byField['unit']['required']);
        $this->assertSame($this->unit->id, $byField['unit']['suggestions'][0]['id']);

        // The screen is given every record it can offer in a drop-down.
        $this->assertEqualsCanonicalizing(['department', 'unit'], array_keys($analysis['options']));
        $this->assertContains('Merchandising (102)', array_column($analysis['options']['department'], 'label'));
    }

    public function test_the_same_unknown_text_is_asked_about_once_however_many_employees_have_it(): void
    {
        $rows = [];
        foreach (range(1, 7) as $i) {
            $rows[] = $this->emp("E{$i}", ['department' => $i % 2 ? 'HR Dept' : ' hr   dept. ']);
        }

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', $rows)]);

        $this->assertCount(1, $analysis['unresolved']);
        $this->assertSame(7, $analysis['unresolved'][0]['count']);
        $this->assertSame(['E1', 'E2', 'E3', 'E4', 'E5'], $analysis['unresolved'][0]['employees'], 'a few example employees, not all');
        $this->assertSame(7, $analysis['employees']['waiting']);
    }

    public function test_names_match_without_caring_about_case_spacing_punctuation_or_the_usual_abbreviations(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [
            $this->emp('E1', ['department' => '  human   RESOURCES ', 'designation' => 'Sr. Executive']),
            $this->emp('E2', ['department' => 'HR', 'designation' => 'senior-executive']),
            $this->emp('E3', ['department' => 'Merchandising', 'designation' => 'Senior Executive', 'unit' => 'HEAD OFFICE']),
        ])]);

        $this->assertSame([$this->hr->id, $this->designation->id], [Employee::firstWhere('employee_code', 'E1')->department_id, Employee::firstWhere('employee_code', 'E1')->designation_id]);
        $this->assertSame($this->hr->id, Employee::firstWhere('employee_code', 'E2')->department_id, 'the short name matches too');
        $this->assertSame($this->unit->id, Employee::firstWhere('employee_code', 'E3')->unit_id);
    }

    public function test_a_code_still_works_where_a_name_is_expected(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['department' => '101', 'designation' => '202', 'unit' => 'f01-ho'])])]);

        $e = Employee::first();
        $this->assertSame([$this->hr->id, $this->designation->id, $this->unit->id], [$e->department_id, $e->designation_id, $e->unit_id]);
    }

    public function test_two_records_with_the_same_name_are_never_guessed_between(): void
    {
        $other = Designation::create(['designation_category_id' => $this->designationCategory('Merchandising')->id, 'code' => '203', 'title' => 'Senior Executive', 'serial' => 2]);

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1')])]);

        $item = $analysis['unresolved'][0];
        $this->assertSame(['designation', 'ambiguous'], [$item['field'], $item['reason']]);
        $this->assertEqualsCanonicalizing([$this->designation->id, $other->id], array_column($item['suggestions'], 'id'));
        $this->assertStringContainsString('· Merchandising', collect($item['suggestions'])->firstWhere('id', $other->id)['label'], 'the category tells them apart');
    }

    public function test_a_record_in_the_trash_does_not_match_and_says_so(): void
    {
        $this->merch->delete();

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['department' => 'Merchandising'])])]);

        $this->assertSame('trashed', $analysis['unresolved'][0]['reason']);
        $this->assertNotContains('Merchandising (102)', array_column($analysis['options']['department'], 'label'), 'a trashed record is never offered');
    }

    public function test_a_section_is_looked_for_in_the_employees_own_department(): void
    {
        $hrSection = Section::create(['code' => '701', 'name' => 'Stores', 'department_id' => $this->hr->id]);
        $merchSection = Section::create(['code' => '711', 'name' => 'Stores', 'department_id' => $this->merch->id]);

        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [
            $this->emp('E1', ['section' => 'Stores']),
            $this->emp('E2', ['department' => 'Merchandising', 'section' => 'stores']),
        ])]);

        $this->assertSame($hrSection->id, Employee::firstWhere('employee_code', 'E1')->section_id);
        $this->assertSame($merchSection->id, Employee::firstWhere('employee_code', 'E2')->section_id, 'same name, the other department\'s section');
    }

    public function test_a_section_of_another_department_is_not_taken(): void
    {
        Section::create(['code' => '711', 'name' => 'Sampling', 'department_id' => $this->merch->id]);

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['section' => 'Sampling'])])]);

        $item = $analysis['unresolved'][0];
        $this->assertSame(['section', 'other_department', $this->hr->id], [$item['field'], $item['reason'], $item['scope']]);
        $this->assertStringContainsString('Human Resources', $item['scope_label']);
    }

    // ----- fixing what did not match ----------------------------------------------------------------

    private function wrong(): array
    {
        return [EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['department' => 'Humen Resorces']), $this->emp('E2')])];
    }

    private function fix(array $item, array $with): array
    {
        return [$item['key'] => $with];
    }

    public function test_picking_a_recommended_record_fixes_the_value_and_the_employee_is_imported(): void
    {
        $sheets = $this->wrong();
        $item = $this->analyse($sheets)['unresolved'][0];

        $analysis = (new EmployeeImporter)->analyse($sheets, $this->fix($item, ['target_id' => $this->hr->id]));

        $this->assertSame([], $analysis['unresolved']);
        $this->assertSame(['new' => 2, 'update' => 0, 'blocked' => 0, 'waiting' => 0], $analysis['employees']);
        $this->assertSame(['you'], array_column($analysis['resolved'], 'via'));
        $this->assertSame('Human Resources (101)', $analysis['resolved'][0]['label']);
    }

    public function test_retyping_the_text_is_matched_again_and_a_wrong_retype_stays_red(): void
    {
        $sheets = $this->wrong();
        $item = $this->analyse($sheets)['unresolved'][0];

        $fixed = (new EmployeeImporter)->analyse($sheets, $this->fix($item, ['text' => 'Human Resources']));
        $this->assertSame([], $fixed['unresolved']);

        $still = (new EmployeeImporter)->analyse($sheets, $this->fix($item, ['text' => 'Human Resorces Dept']));
        $this->assertCount(1, $still['unresolved']);
        $this->assertSame('Human Resorces Dept', $still['unresolved'][0]['edited'], 'what the person typed is shown back, still red');
        $this->assertSame('Humen Resorces', $still['unresolved'][0]['text'], 'and the original is not lost');
    }

    public function test_an_optional_value_can_be_left_empty_but_a_required_one_cannot(): void
    {
        $sheets = [EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['department' => 'Nowhere Dept', 'unit' => 'Lost Unit'])])];
        $items = collect($this->analyse($sheets)['unresolved'])->keyBy('field');
        $this->assertTrue($items['department']['required']);
        $this->assertFalse($items['unit']['required']);

        // Both left empty: the unit is let go, the department is still needed.
        $analysis = (new EmployeeImporter)->analyse($sheets, $this->fix($items['unit'], ['empty' => true]) + $this->fix($items['department'], ['empty' => true]));
        $this->assertSame([], $analysis['unresolved']);
        $this->assertSame(['new' => 0, 'update' => 0, 'blocked' => 1, 'waiting' => 0], $analysis['employees']);
        $this->assertStringContainsString('Department is required to add an employee, so it cannot be left empty', collect($analysis['problems'])->firstWhere('level', 'error')['messages'][0]);

        // Only the unit left empty (the department is right): the employee is imported without a unit.
        $unitOnly = [EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E2', ['unit' => 'Lost Unit'])])];
        $item = $this->analyse($unitOnly)['unresolved'][0];
        $done = $this->importFixed($unitOnly, $this->fix($item, ['empty' => true]));

        $this->assertSame(1, $done['created']);
        $this->assertNull(Employee::firstWhere('employee_code', 'E2')->unit_id);
    }

    private function importFixed(array $sheets, array $corrections, ?int $userId = null): array
    {
        $importer = new EmployeeImporter;

        return $importer->commit($importer->analyse($sheets, $corrections), $userId);
    }

    public function test_the_fix_is_applied_to_every_employee_with_that_text_but_not_to_other_departments_sections(): void
    {
        Section::create(['code' => '701', 'name' => 'Stores', 'department_id' => $this->hr->id]);
        $rows = [$this->emp('E1', ['section' => 'Store Room']), $this->emp('E2', ['department' => 'Merchandising', 'section' => 'Store Room'])];
        $sheets = [EmployeeSheets::EMPLOYEES => $this->sheet('Employees', $rows)];

        $items = $this->analyse($sheets)['unresolved'];
        $this->assertCount(2, $items, 'the same text in two departments is two questions');
        $hrItem = collect($items)->firstWhere('scope', $this->hr->id);

        $analysis = (new EmployeeImporter)->analyse($sheets, $this->fix($hrItem, ['text' => 'Stores']));

        $this->assertCount(1, $analysis['unresolved']);
        $this->assertSame($this->merch->id, $analysis['unresolved'][0]['scope']);
    }

    public function test_a_remembered_fix_is_saved_with_the_import_and_used_next_time(): void
    {
        $sheets = $this->wrong();
        $item = $this->analyse($sheets)['unresolved'][0];
        $user = User::factory()->create();

        $importer = new EmployeeImporter;
        $analysis = $importer->analyse($sheets, $this->fix($item, ['target_id' => $this->hr->id, 'remember' => true]));
        $importer->commit($analysis, $user->id);

        $this->assertDatabaseHas('employee_import_aliases', ['field' => 'department', 'alias' => 'humen resorces', 'target_id' => $this->hr->id, 'created_by' => $user->id]);

        // A later file with the same spelling needs no decision.
        $next = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E9', ['department' => 'HUMEN  resorces'])])]);
        $this->assertSame([], $next['unresolved']);
        $this->assertSame(1, $next['employees']['new']);
        $this->assertSame(['remembered'], array_column($next['resolved'], 'via'));
    }

    public function test_a_fix_that_is_not_remembered_is_not_saved(): void
    {
        $sheets = $this->wrong();
        $item = $this->analyse($sheets)['unresolved'][0];

        $importer = new EmployeeImporter;
        $importer->commit($importer->analyse($sheets, $this->fix($item, ['target_id' => $this->hr->id, 'remember' => false])));

        $this->assertDatabaseCount('employee_import_aliases', 0);
        $this->assertCount(1, $this->analyse($sheets)['unresolved'], 'asked again next time');
    }

    public function test_a_remembered_fix_to_a_record_that_has_since_been_trashed_is_ignored(): void
    {
        \App\Models\EmployeeImportAlias::create(['field' => 'department', 'scope_id' => 0, 'alias' => 'humen resorces', 'target_id' => $this->hr->id]);
        $this->hr->delete();

        $analysis = $this->analyse($this->wrong());

        $this->assertSame(['department', 'unknown'], [$analysis['unresolved'][0]['field'], $analysis['unresolved'][0]['reason']]);
        $this->assertSame([], $analysis['resolved']);
    }

    public function test_the_manager_can_be_written_as_a_name_and_an_unknown_manager_waits_too(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['full_name' => 'Md. Rashedul Islam'])])]);

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [
            $this->emp('E2', ['reporting_to' => 'md rashedul islam']),
            $this->emp('E3', ['reporting_to' => 'E1']),
            $this->emp('E4', ['reporting_to' => 'Md. Rashedul Islamm']),
        ])]);

        $this->assertSame(2, $analysis['employees']['new']);
        $this->assertSame(1, $analysis['employees']['waiting']);
        $item = $analysis['unresolved'][0];
        $this->assertSame(['reporting_to', 'E1'], [$item['field'], $item['suggestions'][0]['id']], 'the saved employee is recommended');
        $this->assertSame('Md. Rashedul Islam (E1)', $item['suggestions'][0]['label']);

        $done = $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E2', ['reporting_to' => 'md rashedul islam'])])]);
        $this->assertSame(Employee::firstWhere('employee_code', 'E1')->id, Employee::firstWhere('employee_code', 'E2')->reporting_to_id);
    }

    public function test_the_same_employee_code_twice_in_the_sheet_imports_neither(): void
    {
        $sheets = [EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1'), $this->emp('e1')])];
        $analysis = $this->analyse($sheets);

        $this->assertSame(['new' => 0, 'update' => 0, 'blocked' => 1, 'waiting' => 0], $analysis['employees']);
        $this->assertStringContainsString('appears more than once in this sheet (first on row 2)', implode(' ', $analysis['problems'][1]['messages'] ?? $analysis['problems'][0]['messages']));

        $this->importNow($sheets);
        $this->assertSame(0, Employee::count());
    }

    public function test_an_employee_code_with_spaces_or_symbols_is_refused(): void
    {
        foreach (['E 125', 'E#125', 'E125!'] as $code) {
            $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp($code)])]);

            $this->assertSame(1, $analysis['employees']['blocked'], $code);
        }
        foreach (['E125', 'e-125', 'EMP/2025/001', '125'] as $code) {
            $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp($code)])]);

            $this->assertSame(1, $analysis['employees']['new'], $code);
        }
    }

    // ----- cells ----------------------------------------------------------------------------------

    public function test_dates_are_read_day_first_in_every_usual_shape_and_as_excel_numbers(): void
    {
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('25-01-2025')?->toDateString());
        $this->assertSame('2025-06-05', EmployeeImporter::parseDate('05/06/2025')?->toDateString(), 'day first: the 5th of June');
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('25.01.2025')?->toDateString());
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('2025-01-25')?->toDateString());
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('2025-01-25 00:00:00')?->toDateString());
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('25-Jan-2025')?->toDateString());
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('25 January 2025')?->toDateString());
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('25012025')?->toDateString());
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('45682')?->toDateString(), 'an Excel date number');
        $this->assertSame('2025-01-25', EmployeeImporter::parseDate('45682.5')?->toDateString(), 'an Excel date number with a time');

        $this->assertNull(EmployeeImporter::parseDate('31-02-2025'), 'there is no 31st of February');
        $this->assertNull(EmployeeImporter::parseDate('13/13/2025'));
        $this->assertNull(EmployeeImporter::parseDate('soon'));
        $this->assertNull(EmployeeImporter::parseDate('25-01-1850'));
    }

    public function test_a_bad_date_names_the_column(): void
    {
        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['date_of_birth' => 'tomorrow-ish'])])]);

        $this->assertStringContainsString('Date of Birth is not a date. Write it as day-month-year', $analysis['problems'][0]['messages'][0]);
    }

    public function test_fixed_choices_accept_the_usual_spellings(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [
            $this->emp('E1', ['gender' => 'F', 'blood_group' => 'o positive', 'marital_status' => 'Unmarried', 'employment_nature' => 'Regular', 'status' => 'Resign']),
            $this->emp('E2', ['gender' => ' MALE ', 'blood_group' => 'ab-ve']),
        ])]);

        $one = Employee::firstWhere('employee_code', 'E1');
        $this->assertSame(['female', 'O+', 'single', 'permanent', 'resigned'], [$one->gender, $one->blood_group, $one->marital_status, $one->employment_nature, $one->status]);
        $two = Employee::firstWhere('employee_code', 'E2');
        $this->assertSame(['male', 'AB-'], [$two->gender, $two->blood_group]);
    }

    public function test_a_choice_that_is_not_one_of_the_values_says_which_are(): void
    {
        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['gender' => 'unknown'])])]);

        $this->assertStringContainsString('Gender must be one of: male, female, other.', $analysis['problems'][0]['messages'][0]);
    }

    public function test_numbers_in_cells_become_plain_text_without_exponents(): void
    {
        // Excel hands a 13-digit NID typed as a number over as a float.
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['nid_no' => 1992345678901.0, 'tin_no' => 987654321234])])]);

        $identification = Employee::first()->identification;
        $this->assertSame('1992345678901', $identification->nid_no);
        $this->assertSame('987654321234', $identification->tin_no);
    }

    // ----- headings -------------------------------------------------------------------------------

    public function test_headings_may_be_in_any_order_use_the_old_systems_names_and_sit_below_a_title_row(): void
    {
        $rows = [
            ['Employee master export 2026'],
            ['DOJ', 'Dept', 'Designation', 'Emp Code', 'Name', 'DOB', 'Sex'],
            ['25-01-2025', '101', '202', 'E9', 'Fatema Akter', '01-02-1990', 'female'],
        ];

        $done = $this->importNow([EmployeeSheets::EMPLOYEES => $rows]);

        $this->assertSame(1, $done['created']);
        $e = Employee::firstWhere('employee_code', 'E9');
        $this->assertSame(['Fatema Akter', 'female', '1990-02-01'], [$e->full_name, $e->gender, $e->date_of_birth->toDateString()]);
    }

    public function test_a_sheet_without_a_required_column_is_refused_and_the_column_is_named(): void
    {
        $rows = [['Employee Code', 'Full Name', 'Department'], ['E1', 'Someone', 'Human Resources']];

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $rows]);

        $this->assertSame('The Employees sheet is missing the columns: Designation, Joining Date.', $analysis['fatal']);
    }

    public function test_a_workbook_with_none_of_the_sheets_is_refused(): void
    {
        $this->assertStringContainsString('None of the sheets', $this->analyse([])['fatal']);
    }

    // ----- samples --------------------------------------------------------------------------------

    public function test_the_template_sample_rows_are_skipped_in_every_sheet(): void
    {
        $analysis = $this->analyse([
            EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [['employee_code' => 'SAMPLE-1', 'full_name' => 'Sample'], ['employee_code' => 'sample-2']]),
            EmployeeSheets::FAMILY => $this->sheet('Family', [['employee_code' => 'SAMPLE-1', 'relation' => 'Spouse', 'name' => 'X']]),
        ]);

        $this->assertSame(2, $analysis['sheets']['Employees']['sample']);
        $this->assertSame(1, $analysis['sheets']['Family']['sample']);
        $this->assertSame(['new' => 0, 'update' => 0, 'blocked' => 0, 'waiting' => 0], $analysis['employees']);
        $this->assertSame([], $analysis['problems']);
    }

    // ----- family, education, experience ------------------------------------------------------------

    public function test_family_education_and_experience_come_in_the_same_workbook(): void
    {
        $done = $this->importNow([
            EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1')]),
            EmployeeSheets::FAMILY => $this->sheet('Family', [
                ['employee_code' => 'E1', 'relation' => 'Wife', 'name' => 'Sultana', 'occupation' => 'Teacher', 'mobile' => '01712345678', 'is_nominee' => 'Yes', 'nominee_share' => '100'],
                ['employee_code' => 'E1', 'relation' => 'Child', 'name' => 'Ayan', 'date_of_birth' => '12-03-2019'],
            ]),
            EmployeeSheets::EDUCATION => $this->sheet('Education', [
                ['employee_code' => 'E1', 'degree' => 'MBA', 'institution' => 'University of Dhaka', 'board_university' => 'DU', 'passing_year' => '2018', 'result' => '3.60', 'result_scale' => '4'],
                ['employee_code' => 'E1', 'degree' => 'BBA', 'passing_year' => 2014.0],
            ]),
            EmployeeSheets::EXPERIENCE => $this->sheet('Experience', [
                ['employee_code' => 'E1', 'organization' => 'ABC Ltd.', 'designation' => 'Executive', 'from_date' => '01-01-2022', 'to_date' => '24-01-2025'],
            ]),
        ]);

        $this->assertSame(['family' => 2, 'education' => 2, 'experience' => 1], ['family' => $done['family'], 'education' => $done['education'], 'experience' => $done['experience']]);

        $e = Employee::first();
        $wife = $e->familyMembers->first();
        $this->assertSame(['spouse', 'Sultana', true, '100.00'], [$wife->relation, $wife->name, $wife->is_nominee, $wife->nominee_share]);
        $this->assertFalse($e->familyMembers->last()->is_nominee);
        $this->assertSame('2019-03-12', $e->familyMembers->last()->date_of_birth->toDateString());
        $this->assertSame(['MBA', 2018, '4.00'], [$e->educations->first()->degree, $e->educations->first()->passing_year, $e->educations->first()->result_scale]);
        $this->assertSame(2014, $e->educations->last()->passing_year);
        $this->assertSame('2022-01-01', $e->experiences->first()->from_date->toDateString());
    }

    public function test_a_child_row_for_an_employee_nobody_has_is_refused_and_says_so(): void
    {
        $analysis = $this->analyse([
            EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1')]),
            EmployeeSheets::EDUCATION => $this->sheet('Education', [['employee_code' => 'E404', 'degree' => 'MBA']]),
        ]);

        $this->assertSame(1, $analysis['sheets']['Education']['error']);
        $this->assertStringContainsString('"E404" is not in the Employees sheet of this file, and no saved employee has it', $analysis['problems'][0]['messages'][0]);
        $this->assertSame(1, $analysis['employees']['new'], 'the other employee is still imported');
    }

    public function test_one_bad_child_row_keeps_the_whole_employee_out(): void
    {
        $sheets = [
            EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1'), $this->emp('E2')]),
            EmployeeSheets::FAMILY => $this->sheet('Family', [
                ['employee_code' => 'E1', 'relation' => 'Spouse', 'name' => 'Fine'],
                ['employee_code' => 'E1', 'relation' => 'Cousin-ish', 'name' => 'Bad relation'],
                ['employee_code' => 'E2', 'relation' => 'Spouse', 'name' => 'Also fine'],
            ]),
        ];

        $analysis = $this->analyse($sheets);
        $this->assertSame(['new' => 1, 'update' => 0, 'blocked' => 1, 'waiting' => 0], $analysis['employees']);

        $levels = collect($analysis['problems'])->groupBy('level')->map->count();
        $this->assertSame(1, $levels['error']);
        $this->assertSame(2, $levels['blocked'], "E1's employee row and its good family row are listed as blocked");

        $done = $this->importNow($sheets);
        $this->assertSame([1, 1], [$done['created'], $done['skipped']]);
        $this->assertNull(Employee::firstWhere('employee_code', 'E1'));
        $this->assertNotNull(Employee::firstWhere('employee_code', 'E2'));
    }

    public function test_child_rows_replace_what_is_saved_and_an_employee_without_rows_keeps_its_own(): void
    {
        $first = [
            EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1'), $this->emp('E2')]),
            EmployeeSheets::EDUCATION => $this->sheet('Education', [
                ['employee_code' => 'E1', 'degree' => 'SSC'], ['employee_code' => 'E1', 'degree' => 'HSC'], ['employee_code' => 'E2', 'degree' => 'BBA'],
            ]),
        ];
        $this->importNow($first);
        $this->importNow($first); // twice is safe
        $this->assertSame(2, Employee::firstWhere('employee_code', 'E1')->educations()->count());

        // A later upload with only one row for E1 and none for E2.
        $this->importNow([EmployeeSheets::EDUCATION => $this->sheet('Education', [['employee_code' => 'E1', 'degree' => 'MBA']])]);

        $this->assertSame(['MBA'], Employee::firstWhere('employee_code', 'E1')->educations->pluck('degree')->all());
        $this->assertSame(['BBA'], Employee::firstWhere('employee_code', 'E2')->educations->pluck('degree')->all());
    }

    public function test_experience_that_ends_before_it_starts_is_refused(): void
    {
        $analysis = $this->analyse([
            EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1')]),
            EmployeeSheets::EXPERIENCE => $this->sheet('Experience', [['employee_code' => 'E1', 'organization' => 'ABC', 'from_date' => '01-01-2024', 'to_date' => '01-01-2023']]),
        ]);

        $this->assertStringContainsString('To is before the From date.', implode(' ', $this->problemsFor($analysis, 'E1')[0]['messages']));
    }

    // ----- updating ---------------------------------------------------------------------------------

    public function test_an_existing_code_updates_and_a_blank_cell_keeps_what_is_saved(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['gender' => 'Male', 'religion' => 'Islam', 'nid_no' => '1111111111'])])]);

        // Only the name changes; everything else is blank, including the required columns.
        $sheets = [EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [['employee_code' => 'e1', 'full_name' => 'Renamed']])];
        $analysis = $this->analyse($sheets);
        $this->assertSame(['new' => 0, 'update' => 1, 'blocked' => 0, 'waiting' => 0], $analysis['employees']);

        $editor = User::factory()->create();
        $done = $this->importNow($sheets, $editor->id);
        $this->assertSame([0, 1], [$done['created'], $done['updated']]);

        $e = Employee::firstWhere('employee_code', 'E1')->load('identification');
        $this->assertSame(['Renamed', 'male', 'Islam', $this->hr->id, '1111111111', $editor->id], [$e->full_name, $e->gender, $e->religion, $e->department_id, $e->identification->nid_no, $e->updated_by]);
        $this->assertSame(1, Employee::count());
    }

    public function test_an_employee_in_the_trash_is_not_updated_or_duplicated(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1')])]);
        Employee::first()->delete();

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1')])]);

        $this->assertStringContainsString('belongs to an employee in the Trash', implode(' ', $analysis['problems'][0]['messages']));
        $this->assertSame(1, $analysis['employees']['blocked']);
    }

    // ----- reporting to ---------------------------------------------------------------------------------

    public function test_the_manager_may_come_later_in_the_same_file(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [
            $this->emp('E2', ['reporting_to' => 'E1']),
            $this->emp('E1'),
        ])]);

        $this->assertSame(Employee::firstWhere('employee_code', 'E1')->id, Employee::firstWhere('employee_code', 'E2')->reporting_to_id);
        $this->assertNull(Employee::firstWhere('employee_code', 'E1')->reporting_to_id);
    }

    public function test_a_manager_nobody_has_waits_and_can_be_left_empty(): void
    {
        $sheets = [EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E2', ['reporting_to' => 'E404'])])];

        $analysis = $this->analyse($sheets);
        $this->assertSame(1, $analysis['employees']['waiting']);
        $this->assertSame(['reporting_to', 'Reporting To'], [$analysis['unresolved'][0]['field'], $analysis['unresolved'][0]['heading']]);

        $done = $this->importFixed($sheets, $this->fix($analysis['unresolved'][0], ['empty' => true]));
        $this->assertSame(1, $done['created']);
        $this->assertNull(Employee::first()->reporting_to_id);
    }

    public function test_an_employee_cannot_report_to_themself(): void
    {
        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['reporting_to' => 'e1'])])]);

        $this->assertStringContainsString('cannot be the employee themself', implode(' ', $analysis['problems'][0]['messages']));
    }

    // ----- warnings that do not block --------------------------------------------------------------------

    public function test_the_same_nid_on_two_employees_is_a_warning_not_a_refusal(): void
    {
        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [
            $this->emp('E1', ['nid_no' => '1992345678901']),
            $this->emp('E2', ['nid_no' => '1992345678901']),
        ])]);

        $warnings = collect($analysis['problems'])->where('level', 'warning');
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('NID Number 1992345678901 is also used by E2', $warnings->first()['messages'][0]);
        $this->assertSame(2, $analysis['employees']['new']);
    }

    public function test_a_saved_employees_nid_is_checked_too(): void
    {
        $this->importNow([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E1', ['nid_no' => '5555555555'])])]);

        $analysis = $this->analyse([EmployeeSheets::EMPLOYEES => $this->sheet('Employees', [$this->emp('E2', ['nid_no' => '5555555555'])])]);

        $this->assertStringContainsString('is also used by E1', collect($analysis['problems'])->firstWhere('level', 'warning')['messages'][0]);
    }

    // ----- the file ----------------------------------------------------------------------------------------

    private function xlsx(array $sheets): UploadedFile
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        foreach ($sheets as $name => $rows) {
            $sheet = new Worksheet($book, $name);
            $book->addSheet($sheet);
            $sheet->fromArray($rows, null, 'A1', true);
        }
        $path = tempnam(sys_get_temp_dir(), 'emp').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        return new UploadedFile($path, 'employees.xlsx', null, null, true);
    }

    public function test_read_finds_the_employee_sheets_by_name_whatever_their_case_and_ignores_the_rest(): void
    {
        $file = $this->xlsx([
            'Instructions' => [['Read me']],
            'employees' => $this->sheet('Employees', [$this->emp('E1')]),
            ' FAMILY ' => $this->sheet('Family', [['employee_code' => 'E1', 'relation' => 'Spouse', 'name' => 'X']]),
        ]);

        $sheets = EmployeeImporter::read($file->getRealPath(), 'xlsx');

        $this->assertSame(['Employees', 'Family'], array_keys($sheets));
        $this->assertSame('E1', $sheets['Employees'][1][0]);
    }

    public function test_a_real_workbook_goes_through_read_analyse_and_commit(): void
    {
        $file = $this->xlsx([
            'Employees' => $this->sheet('Employees', [$this->emp('E1', ['nid_no' => '1992345678901', 'date_of_birth' => '15-06-1992'])]),
            'Education' => $this->sheet('Education', [['employee_code' => 'E1', 'degree' => 'MBA', 'passing_year' => '2018']]),
        ]);

        $importer = new EmployeeImporter;
        $analysis = $importer->analyse(EmployeeImporter::read($file->getRealPath(), 'xlsx'));
        $done = $importer->commit($analysis, null);

        $this->assertSame([1, 1], [$done['created'], $done['education']]);
        $this->assertSame('1992345678901', Employee::first()->identification->nid_no);
    }

    public function test_plain_text_saved_under_an_excel_name_is_not_taken_for_a_workbook(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'emp');
        file_put_contents($path, "Employee Code,Full Name\nE1,Someone\n");

        $this->expectExceptionMessage('is plain text, not an Excel workbook');
        EmployeeImporter::read($path, 'xlsx');
    }

    public function test_a_csv_is_read_as_the_employees_sheet(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'emp');
        file_put_contents($path, "Employee Code,Full Name,Department Code,Designation Code,Joining Date\nE1,Csv Person,101,202,25-01-2025\n");

        $sheets = EmployeeImporter::read($path, 'csv');
        $done = $this->importNow($sheets);

        $this->assertSame(1, $done['created']);
        $this->assertSame('Csv Person', Employee::first()->full_name);
    }
}
