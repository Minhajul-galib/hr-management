<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeIdentification;
use App\Models\User;
use App\Support\Employees\EmployeeImporter;
use App\Support\Employees\EmployeePermissions;
use App\Support\Employees\EmployeeSheets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who may open the employee list and file, who may import, who may see NID and salary, and the
 * upload -> review -> confirm flow of the Excel import over HTTP.
 */
class EmployeeAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR']);
        Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER']);
        Designation::create(['designation_category_id' => $this->designationCategory()->id, 'code' => '202', 'title' => 'Senior Executive', 'serial' => 12]);
    }

    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->givePermissionTo(array_map(fn ($p) => Permission::findOrCreate($p), $permissions));
        $user = User::factory()->create();
        $user->syncRoles([$role]);

        return $user;
    }

    private function employee(string $code, array $with = []): Employee
    {
        return Employee::create($with + [
            'employee_code' => $code, 'full_name' => "Employee {$code}", 'department_id' => Department::firstWhere('code', '101')->id,
            'designation_id' => Designation::first()->id, 'joining_date' => '2025-01-25', 'status' => 'active',
        ]);
    }

    private function workbook(array $sheets, string $name = 'employees.xlsx'): UploadedFile
    {
        $book = new Spreadsheet;
        $book->removeSheetByIndex(0);
        foreach ($sheets as $title => $rows) {
            $sheet = new Worksheet($book, $title);
            $book->addSheet($sheet);
            $sheet->fromArray($rows, null, 'A1', true);
        }
        $path = tempnam(sys_get_temp_dir(), 'emp').'.xlsx';
        IOFactory::createWriter($book, 'Xlsx')->save($path);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function sheet(string $name, array $rows): array
    {
        $columns = EmployeeSheets::sheet($name)['columns'];
        $out = [array_column($columns, 'heading')];
        foreach ($rows as $row) {
            $out[] = array_map(fn ($column) => $row[$column['key']] ?? null, $columns);
        }

        return $out;
    }

    private function goodWorkbook(): UploadedFile
    {
        return $this->workbook([
            'Employees' => $this->sheet('Employees', [
                ['employee_code' => 'E1', 'full_name' => 'Md. Rashedul Islam', 'department' => 'Human Resources', 'designation' => 'Senior Executive', 'joining_date' => '25-01-2025', 'nid_no' => '1992345678901'],
                ['employee_code' => 'E2', 'full_name' => 'Fatema Akter', 'department' => 'merchandising', 'designation' => 'Sr. Executive', 'joining_date' => '01-03-2024'],
                ['employee_code' => 'E3', 'full_name' => 'No Department'],
            ]),
            'Family' => $this->sheet('Family', [['employee_code' => 'E1', 'relation' => 'Spouse', 'name' => 'Sultana', 'is_nominee' => 'Yes']]),
        ]);
    }

    // ----- access ---------------------------------------------------------------------------

    public function test_guests_are_sent_to_login(): void
    {
        $this->get(route('employees.index'))->assertRedirect(route('login'));
        $this->get(route('employees.import.template'))->assertRedirect(route('login'));
    }

    public function test_the_list_and_the_file_need_view_employees(): void
    {
        $employee = $this->employee('E1');
        $nobody = $this->userWith('view dashboard');

        $this->actingAs($nobody)->get(route('employees.index'))->assertForbidden();
        $this->actingAs($nobody)->get(route('employees.show', $employee))->assertForbidden();

        foreach (['view employees', 'manage employees'] as $permission) {
            $user = $this->userWith($permission);
            $this->actingAs($user)->get(route('employees.index'))->assertOk();
            $this->actingAs($user)->get(route('employees.show', $employee))->assertOk();
        }
    }

    public function test_importing_needs_its_own_permission(): void
    {
        $viewer = $this->userWith('view employees');

        $this->actingAs($viewer)->get(route('employees.import.template'))->assertForbidden();
        $this->actingAs($viewer)->postJson(route('employees.import.preview'), ['file' => $this->goodWorkbook()])->assertForbidden();
        $this->actingAs($viewer)->post(route('employees.import.confirm'), ['token' => (string) \Illuminate\Support\Str::uuid()])->assertForbidden();

        foreach (['import employees', 'manage employees'] as $permission) {
            $this->actingAs($this->userWith($permission))->get(route('employees.import.template'))->assertOk();
        }
    }

    public function test_the_list_tells_the_page_whether_the_user_may_import(): void
    {
        $this->actingAs($this->userWith('view employees'))->get(route('employees.index'))
            ->assertInertia(fn (Assert $page) => $page->where('can.import', false));
        $this->actingAs($this->userWith('view employees', 'import employees'))->get(route('employees.index'))
            ->assertInertia(fn (Assert $page) => $page->where('can.import', true)->has('importSheets', 4));
    }

    // ----- NID and salary are separate ---------------------------------------------------------

    public function test_identification_is_hidden_unless_the_role_is_given_it(): void
    {
        $employee = $this->employee('E1');
        EmployeeIdentification::create(['employee_id' => $employee->id, 'nid_no' => '1992345678901', 'passport_no' => 'A01234567']);
        EmployeeFamilyMember::create(['employee_id' => $employee->id, 'relation' => 'spouse', 'name' => 'Sultana', 'nid_no' => '1999999999']);

        $manager = $this->userWith('manage employees');
        $response = $this->actingAs($manager)->get(route('employees.show', $employee))->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->where('can.identification', false)
            ->where('identification', null)
            ->where('employee.family.0.nid_no', null)
            ->where('employee.family.0.name', 'Sultana'));
        $this->assertStringNotContainsString('1992345678901', $response->getContent());
        $this->assertStringNotContainsString('1999999999', $response->getContent());

        $allowed = $this->userWith('view employees', EmployeePermissions::IDENTIFICATION);
        $this->actingAs($allowed)->get(route('employees.show', $employee))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.identification', true)
                ->where('identification.nid_no', '1992345678901')
                ->where('identification.passport_no', 'A01234567')
                ->where('employee.family.0.nid_no', '1999999999'));
    }

    public function test_full_access_does_not_cover_identification_or_salary(): void
    {
        $manager = $this->userWith('manage employees');

        $this->assertTrue(EmployeePermissions::allows($manager, 'view'));
        $this->assertTrue(EmployeePermissions::allows($manager, 'import'));
        $this->assertFalse(EmployeePermissions::mayViewIdentification($manager));
        $this->assertFalse(EmployeePermissions::mayViewSalary($manager));
    }

    public function test_the_super_admin_sees_identification(): void
    {
        $employee = $this->employee('E1');
        EmployeeIdentification::create(['employee_id' => $employee->id, 'nid_no' => '1992345678901']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'Super System Admin']));

        $this->actingAs($admin)->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('identification.nid_no', '1992345678901'));
    }

    public function test_the_personal_file_carries_what_the_page_shows(): void
    {
        $manager = $this->employee('E100', ['full_name' => 'The Manager']);
        $employee = $this->employee('E1', [
            'date_of_birth' => '1992-06-15', 'gender' => 'male', 'joining_date' => '2025-01-25', 'reporting_to_id' => $manager->id,
        ]);
        $employee->experiences()->create(['organization' => 'ABC Ltd.', 'from_date' => '2022-01-01', 'to_date' => '2024-12-31']);
        $employee->educations()->create(['degree' => 'MBA', 'passing_year' => 2018, 'result' => '3.60', 'result_scale' => 4]);
        $employee->addresses()->create(['type' => 'present', 'district' => 'Dhaka']);

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employees/Show')
                ->where('employee.employee_code', 'E1')
                ->where('employee.department', 'Human Resources')
                ->where('employee.designation', 'Senior Executive')
                ->where('employee.reporting_to.code', 'E100')
                ->where('employee.date_of_birth', '15-06-1992')
                ->where('employee.present_address.district', 'Dhaka')
                ->where('employee.permanent_address', null)
                ->where('employee.experiences.0.duration', '3 Years')
                ->where('employee.total_experience', '3 Years')
                ->where('employee.educations.0.result_scale', '4.00'));
    }

    // ----- the list ------------------------------------------------------------------------------

    public function test_the_list_is_searched_filtered_and_paged_on_the_server(): void
    {
        $merch = Department::firstWhere('code', '102');
        $this->employee('E1', ['full_name' => 'Md. Rashedul Islam']);
        $this->employee('E2', ['full_name' => 'Fatema Akter', 'department_id' => $merch->id]);
        $this->employee('E3', ['full_name' => 'Old Hand', 'status' => 'resigned']);
        $user = $this->userWith('view employees');

        $names = fn (array $query) => $this->actingAs($user)->get(route('employees.index', $query))->viewData('page')['props']['employees'];
        $codes = fn (array $query) => array_column($names($query), 'employee_code');

        $this->assertSame(['E1', 'E2', 'E3'], $codes([]));
        $this->assertSame(['E1'], $codes(['search' => 'rashedul']));
        $this->assertSame(['E2'], $codes(['search' => 'e2']));
        $this->assertSame(['E2'], $codes(['department_id' => $merch->id]));
        $this->assertSame(['E3'], $codes(['status' => 'resigned']));
        $this->assertSame(['E1', 'E3'], $codes(['department_id' => Department::firstWhere('code', '101')->id]));
        $this->assertSame([], $codes(['search' => 'nobody']));

        $this->actingAs($user)->get(route('employees.index'))
            ->assertInertia(fn (Assert $page) => $page->where('stats.total', 3)->where('stats.active', 2)->where('pagination.total', 3));
    }

    public function test_employees_in_the_trash_are_not_listed_or_opened(): void
    {
        $employee = $this->employee('E1');
        $employee->delete();
        $user = $this->userWith('view employees');

        $this->actingAs($user)->get(route('employees.index'))->assertInertia(fn (Assert $page) => $page->has('employees', 0));
        $this->actingAs($user)->get(route('employees.show', $employee->id))->assertNotFound();
    }

    // ----- the template -----------------------------------------------------------------------------

    public function test_the_template_has_every_sheet_with_two_samples_and_imports_nothing_untouched(): void
    {
        $user = $this->userWith('import employees');
        $response = $this->actingAs($user)->get(route('employees.import.template'))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();

        $book = IOFactory::load($path);
        $this->assertSame(['Employees', 'Family', 'Education', 'Experience', 'Instructions'], $book->getSheetNames());
        foreach (EmployeeSheets::names() as $name) {
            $rows = $book->getSheetByName($name)->toArray(null, true, false, false);
            $this->assertSame(array_column(EmployeeSheets::sheet($name)['columns'], 'heading'), array_slice($rows[0], 0, count(EmployeeSheets::sheet($name)['columns'])), "{$name} headings");
            $this->assertStringStartsWith('SAMPLE', (string) $rows[1][0], "{$name} sample 1");
            $this->assertStringStartsWith('SAMPLE', (string) $rows[2][0], "{$name} sample 2");
            $this->assertNull($rows[3][0] ?? null, "{$name} has only two samples");
        }

        // The instructions name every required column of the Employees sheet.
        $guide = implode("\n", array_map(fn ($row) => implode(' ', array_filter($row)), $book->getSheetByName('Instructions')->toArray(null, true, false, false)));
        foreach (['Employee Code', 'Full Name', 'Department', 'Designation', 'Joining Date'] as $heading) {
            $this->assertStringContainsString($heading, $guide);
        }

        // Uploading the untouched template adds nothing.
        $file = new UploadedFile($path, 'template.xlsx', null, null, true);
        $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $file])
            ->assertOk()
            ->assertJsonPath('can_import', false)
            ->assertJsonPath('sheets.Employees.sample', 2)
            ->assertJsonPath('employees.new', 0);
    }

    public function test_the_templates_required_columns_are_the_ones_the_importer_requires(): void
    {
        $required = collect(EmployeeSheets::sheet('Employees')['columns'])->where('required', true)->pluck('key')->all();

        $this->assertSame(['employee_code', 'full_name', 'department', 'designation', 'joining_date'], $required);
    }

    // ----- upload -> review -> confirm ----------------------------------------------------------------

    public function test_the_preview_shows_what_would_happen_and_saves_nothing(): void
    {
        $user = $this->userWith('import employees');

        $response = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->goodWorkbook()])->assertOk();

        $response->assertJsonPath('employees', ['new' => 2, 'update' => 0, 'blocked' => 1, 'waiting' => 0])
            ->assertJsonPath('can_import', true)
            ->assertJsonPath('sheets.Employees.rows', 3)
            ->assertJsonPath('sheets.Family.ok', 1)
            ->assertJsonPath('sheets.Education.present', false)
            ->assertJsonPath('problem_counts.error', 1)
            ->assertJsonPath('file', 'employees.xlsx');
        $this->assertStringContainsString('Department is required', implode(' ', $response->json('problems.0.messages')));
        $this->assertNotEmpty($response->json('token'));
        $this->assertArrayNotHasKey('plan', $response->json(), 'the internal plan is not sent to the browser');

        $this->assertSame(0, Employee::count(), 'nothing is saved by the preview');
    }

    public function test_confirming_saves_what_the_preview_showed_and_reports_it(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->goodWorkbook()])->json('token');
        $stored = "employee-imports/{$token}.xlsx";
        Storage::disk('local')->assertExists($stored);

        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => $token])
            ->assertRedirect(route('employees.index'))
            ->assertSessionHas('success')
            ->assertSessionHas('import_result', fn ($r) => $r['created'] === 2 && $r['updated'] === 0 && $r['skipped'] === 1 && $r['family'] === 1 && $r['file'] === 'employees.xlsx');

        $this->assertSame(['E1', 'E2'], Employee::orderBy('employee_code')->pluck('employee_code')->all());
        $this->assertSame('1992345678901', Employee::firstWhere('employee_code', 'E1')->identification->nid_no);
        $this->assertTrue(Employee::firstWhere('employee_code', 'E1')->familyMembers->first()->is_nominee);
        $this->assertSame($user->id, Employee::firstWhere('employee_code', 'E1')->created_by);
        Storage::disk('local')->assertMissing($stored);

        // The same token cannot be used twice.
        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => $token])->assertForbidden();
    }

    public function test_the_import_result_reaches_the_list_page_once(): void
    {
        $user = $this->userWith('import employees', 'view employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->goodWorkbook()])->json('token');

        $this->actingAs($user)->followingRedirects()->post(route('employees.import.confirm'), ['token' => $token])
            ->assertInertia(fn (Assert $page) => $page->where('importResult.created', 2)->where('stats.total', 2));
        $this->actingAs($user)->get(route('employees.index'))->assertInertia(fn (Assert $page) => $page->where('importResult', null));
    }

    public function test_someone_elses_upload_cannot_be_confirmed(): void
    {
        $owner = $this->userWith('import employees');
        $other = $this->userWith('import employees');
        $token = $this->actingAs($owner)->postJson(route('employees.import.preview'), ['file' => $this->goodWorkbook()])->json('token');

        $this->actingAs($other)->post(route('employees.import.confirm'), ['token' => $token])->assertForbidden();
        $this->assertSame(0, Employee::count());
    }

    public function test_a_made_up_or_malformed_token_is_refused(): void
    {
        $user = $this->userWith('import employees');

        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => (string) \Illuminate\Support\Str::uuid()])->assertForbidden();
        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => '../../etc/passwd'])->assertSessionHasErrors('token');
        $this->actingAs($user)->post(route('employees.import.confirm'), [])->assertSessionHasErrors('token');
    }

    public function test_an_expired_upload_asks_for_the_file_again(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->goodWorkbook()])->json('token');
        Storage::disk('local')->delete("employee-imports/{$token}.xlsx");

        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => $token])
            ->assertSessionHas('error', 'That upload has expired. Upload the file again.');
        $this->assertSame(0, Employee::count());
    }

    public function test_a_file_that_is_not_a_workbook_is_explained(): void
    {
        $user = $this->userWith('import employees');

        $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => UploadedFile::fake()->create('notes.pdf', 10)])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->actingAs($user)->postJson(route('employees.import.preview'), [])->assertStatus(422)->assertJsonValidationErrors('file');

        $text = UploadedFile::fake()->createWithContent('employees.xlsx', "just some words\n");
        $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $text])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'could not be read'));
    }

    public function test_a_workbook_with_none_of_the_sheets_is_explained(): void
    {
        $file = $this->workbook(['Notes' => [['hello']]]);

        $this->actingAs($this->userWith('import employees'))->postJson(route('employees.import.preview'), ['file' => $file])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'None of the sheets'));
    }

    public function test_too_many_rows_are_refused_with_the_limit(): void
    {
        $rows = [array_column(EmployeeSheets::sheet('Employees')['columns'], 'heading')];
        for ($i = 0; $i < EmployeeImporter::MAX_EMPLOYEES + 20; $i++) {
            $rows[] = ["E{$i}", "Name {$i}"];
        }

        $this->actingAs($this->userWith('import employees'))->postJson(route('employees.import.preview'), ['file' => $this->workbook(['Employees' => $rows])])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'The Employees sheet has more than 3,000 rows'));
    }

    public function test_uploading_the_same_file_again_updates_instead_of_duplicating(): void
    {
        $user = $this->userWith('import employees');

        foreach ([1, 2] as $round) {
            $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->goodWorkbook()])->json('token');
            $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => $token])->assertRedirect();
        }

        $this->assertSame(2, Employee::count());
        $this->assertSame(1, Employee::firstWhere('employee_code', 'E1')->familyMembers()->count());
    }

    // ----- names that did not match: the red list ---------------------------------------------------------

    private function wrongNames(): UploadedFile
    {
        return $this->workbook(['Employees' => $this->sheet('Employees', [
            ['employee_code' => 'E1', 'full_name' => 'Rashed', 'department' => 'Humen Resorces', 'designation' => 'Senior Executive', 'joining_date' => '25-01-2025'],
            ['employee_code' => 'E2', 'full_name' => 'Fatema', 'department' => 'Humen Resorces', 'designation' => 'Senior Executive', 'joining_date' => '01-03-2024'],
            ['employee_code' => 'E3', 'full_name' => 'Karim', 'department' => 'Human Resources', 'designation' => 'Senior Executive', 'joining_date' => '01-03-2024', 'unit' => 'Lost Unit'],
        ])]);
    }

    public function test_the_preview_lists_names_that_matched_nothing_once_each_with_recommendations_and_options(): void
    {
        $user = $this->userWith('import employees');

        $response = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->assertOk();

        $response->assertJsonPath('employees', ['new' => 0, 'update' => 0, 'blocked' => 3, 'waiting' => 3])
            ->assertJsonPath('can_import', false)
            ->assertJsonPath('unresolved_total', 2)
            ->assertJsonPath('problem_counts.error', 0);

        $items = collect($response->json('unresolved'))->keyBy('field');
        $this->assertSame(['Humen Resorces', 2, true, 'Human Resources (101)'], [$items['department']['text'], $items['department']['count'], $items['department']['required'], $items['department']['suggestions'][0]['label']]);
        $this->assertFalse($items['unit']['required']);
        $this->assertSame('department|0|humen resorces', $items['department']['key']);
        $this->assertContains('Merchandising (102)', array_column($response->json('options.department'), 'label'));
        $this->assertArrayNotHasKey('plan', $response->json());
        $this->assertArrayNotHasKey('remember', $response->json());
    }

    public function test_rechecking_applies_the_fixes_without_uploading_again_and_saves_nothing(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->json('token');
        $hr = Department::firstWhere('code', '101');

        $fixed = $this->actingAs($user)->postJson(route('employees.import.recheck'), ['token' => $token, 'corrections' => [
            ['key' => 'department|0|humen resorces', 'target_id' => $hr->id],
            ['key' => 'unit|0|lost unit', 'empty' => true],
        ]])->assertOk();

        $fixed->assertJsonPath('unresolved_total', 0)
            ->assertJsonPath('employees', ['new' => 3, 'update' => 0, 'blocked' => 0, 'waiting' => 0])
            ->assertJsonPath('can_import', true)
            ->assertJsonPath('token', $token)
            ->assertJsonPath('resolved.0.label', 'Human Resources (101)')
            ->assertJsonPath('resolved.0.via', 'you');
        $this->assertSame(0, Employee::count());

        // A fix that is still wrong stays red, with what was typed.
        $still = $this->actingAs($user)->postJson(route('employees.import.recheck'), ['token' => $token, 'corrections' => [
            ['key' => 'department|0|humen resorces', 'text' => 'Humn Resourcez'],
        ]])->assertOk();
        $still->assertJsonPath('unresolved.0.edited', 'Humn Resourcez')->assertJsonPath('unresolved.0.text', 'Humen Resorces');
    }

    public function test_confirming_with_fixes_imports_those_employees_and_can_remember_the_choice(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->json('token');
        $hr = Department::firstWhere('code', '101');

        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => $token, 'corrections' => [
            ['key' => 'department|0|humen resorces', 'target_id' => $hr->id, 'remember' => true],
            ['key' => 'unit|0|lost unit', 'empty' => true],
        ]])->assertRedirect(route('employees.index'))
            ->assertSessionHas('import_result', fn ($r) => $r['created'] === 3 && $r['waiting'] === 0 && $r['unmatched'] === 0);

        $this->assertSame([$hr->id, $hr->id, $hr->id], Employee::orderBy('employee_code')->pluck('department_id')->all());
        $this->assertDatabaseHas('employee_import_aliases', ['field' => 'department', 'alias' => 'humen resorces', 'target_id' => $hr->id]);
    }

    public function test_confirming_without_fixing_imports_the_rest_and_reports_who_is_still_waiting(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->json('token');

        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => $token, 'corrections' => [
            ['key' => 'unit|0|lost unit', 'empty' => true],
        ]])->assertSessionHas('import_result', fn ($r) => $r['created'] === 1 && $r['skipped'] === 2 && $r['waiting'] === 2 && $r['unmatched'] === 1);

        $this->assertSame(['E3'], Employee::pluck('employee_code')->all());
    }

    public function test_corrections_are_checked_and_only_the_owner_may_recheck(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->json('token');

        foreach ([
            [['key' => 'bogus|0|x']],
            [['key' => 'department|abc|x']],
            [['key' => 'department|0|x', 'target_id' => '1; drop table x']],
            [['key' => 'department|0|x', 'text' => str_repeat('a', 300)]],
            [['text' => 'no key']],
        ] as $corrections) {
            $this->actingAs($user)->postJson(route('employees.import.recheck'), ['token' => $token, 'corrections' => $corrections])->assertStatus(422);
        }

        $other = $this->userWith('import employees');
        $this->actingAs($other)->postJson(route('employees.import.recheck'), ['token' => $token])->assertForbidden();
        $this->actingAs($this->userWith('view employees'))->postJson(route('employees.import.recheck'), ['token' => $token])->assertForbidden();
    }

    public function test_rechecking_an_expired_upload_says_so(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->json('token');
        Storage::disk('local')->delete("employee-imports/{$token}.xlsx");

        $this->actingAs($user)->postJson(route('employees.import.recheck'), ['token' => $token])->assertStatus(410);
    }

    public function test_a_remembered_choice_means_the_next_upload_needs_no_fixing(): void
    {
        $user = $this->userWith('import employees');
        $token = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->json('token');
        $this->actingAs($user)->post(route('employees.import.confirm'), ['token' => $token, 'corrections' => [
            ['key' => 'department|0|humen resorces', 'target_id' => Department::firstWhere('code', '101')->id, 'remember' => true],
            ['key' => 'unit|0|lost unit', 'empty' => true],
        ]]);

        $again = $this->actingAs($user)->postJson(route('employees.import.preview'), ['file' => $this->wrongNames()])->assertOk();

        $again->assertJsonPath('unresolved_total', 1)->assertJsonPath('unresolved.0.field', 'unit')
            ->assertJsonPath('resolved.0.via', 'remembered');
    }

    // ----- Role Management ------------------------------------------------------------------------------

    public function test_the_role_matrix_offers_employee_information_with_its_own_sensitive_rows(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'Super System Admin']));
        foreach (EmployeePermissions::names() as $name) {
            Permission::findOrCreate($name);
        }

        $this->actingAs($admin)->get(route('roles.index'))->assertOk()
            ->assertInertia(function (Assert $page) {
                $group = $page->toArray()['props']['employeeInformation'][0];

                $this->assertSame('Employees', $group['label']);
                $this->assertSame(EmployeePermissions::ACTIONS, array_column($group['actions'], 'action'));
                $this->assertSame('manage employees', $group['manage']);
                $this->assertSame([EmployeePermissions::IDENTIFICATION, EmployeePermissions::SALARY], array_column($group['extras'], 'permission'));
                foreach ([...array_column($group['actions'], 'permission'), $group['manage'], ...array_column($group['extras'], 'permission')] as $name) {
                    $this->assertTrue(Permission::where('name', $name)->exists(), "the matrix lists '{$name}' but it does not exist");
                }
            });
    }

    public function test_the_migration_gave_the_editor_the_actions_but_not_identification_or_salary(): void
    {
        $editor = Role::findByName('Editor');

        foreach (EmployeePermissions::actionNames() as $name) {
            $this->assertTrue($editor->hasPermissionTo($name), "Editor lacks {$name}");
        }
        $this->assertFalse($editor->hasPermissionTo(EmployeePermissions::IDENTIFICATION));
        $this->assertFalse($editor->hasPermissionTo(EmployeePermissions::SALARY));
    }
}
