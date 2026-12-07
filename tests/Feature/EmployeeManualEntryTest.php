<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeEducation;
use App\Models\EmployeeExperience;
use App\Models\EmployeeFamilyMember;
use App\Models\EmployeeIdentification;
use App\Models\Section;
use App\Models\User;
use App\Support\Employees\EmployeePermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Adding and editing an employee by hand: who may open the form, what it checks, what it saves, and that a
 * role that cannot see the ID numbers can neither read nor wipe them.
 */
class EmployeeManualEntryTest extends TestCase
{
    use RefreshDatabase;

    private Department $hr;

    private Department $merch;

    private Designation $designation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hr = Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR']);
        $this->merch = Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER']);
        $this->designation = Designation::create(['code' => '202', 'title' => 'Senior Executive', 'serial' => 12]);
    }

    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->givePermissionTo(array_map(fn ($p) => Permission::findOrCreate($p), $permissions));
        $user = User::factory()->create();
        $user->syncRoles([$role]);

        return $user;
    }

    /** A person who may add and edit, view the file, and see ID numbers. */
    private function hrUser(): User
    {
        return $this->userWith('view employees', 'create employees', 'edit employees', EmployeePermissions::IDENTIFICATION);
    }

    private function employee(string $code = 'E1', array $with = []): Employee
    {
        return Employee::create($with + [
            'employee_code' => $code, 'full_name' => "Employee {$code}", 'department_id' => $this->hr->id,
            'designation_id' => $this->designation->id, 'joining_date' => '2025-01-25', 'status' => 'active',
        ]);
    }

    /** What the form posts for the least an employee needs. */
    private function minimal(array $with = []): array
    {
        return $with + [
            'employee_code' => 'E100', 'full_name' => 'Md. Rashedul Islam', 'department_id' => $this->hr->id,
            'designation_id' => $this->designation->id, 'joining_date' => '2025-01-25', 'status' => 'active',
        ];
    }

    // ----- who may open the form ------------------------------------------------------------

    public function test_the_add_form_needs_create_permission(): void
    {
        $this->actingAs($this->userWith('view employees'))->get(route('employees.create'))->assertForbidden();
        $this->actingAs($this->userWith('edit employees'))->get(route('employees.create'))->assertForbidden();
        $this->actingAs($this->userWith('create employees'))->get(route('employees.create'))->assertOk();
        $this->actingAs($this->userWith('manage employees'))->get(route('employees.create'))->assertOk();
    }

    public function test_the_edit_form_needs_edit_permission(): void
    {
        $employee = $this->employee();

        $this->actingAs($this->userWith('view employees', 'create employees'))->get(route('employees.edit', $employee))->assertForbidden();
        $this->actingAs($this->userWith('edit employees'))->get(route('employees.edit', $employee))->assertOk();
        $this->actingAs($this->userWith('manage employees'))->get(route('employees.edit', $employee))->assertOk();
    }

    public function test_saving_is_refused_without_the_permission(): void
    {
        $employee = $this->employee();
        $viewer = $this->userWith('view employees');

        $this->actingAs($viewer)->post(route('employees.store'), $this->minimal())->assertForbidden();
        $this->actingAs($viewer)->put(route('employees.update', $employee), $this->minimal(['employee_code' => 'E1', 'full_name' => 'Changed']))->assertForbidden();

        $this->assertSame(1, Employee::count());
        $this->assertSame('Employee E1', $employee->fresh()->full_name);
    }

    public function test_the_list_and_the_file_show_the_buttons_only_to_those_who_may_use_them(): void
    {
        $employee = $this->employee();

        $this->actingAs($this->userWith('view employees'))->get(route('employees.index'))
            ->assertInertia(fn (Assert $page) => $page->where('can.create', false));
        $this->actingAs($this->userWith('view employees', 'create employees'))->get(route('employees.index'))
            ->assertInertia(fn (Assert $page) => $page->where('can.create', true));

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('can.edit', false));
        $this->actingAs($this->userWith('view employees', 'edit employees'))->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('can.edit', true));
    }

    public function test_the_role_matrix_lists_add_and_edit(): void
    {
        $admin = User::factory()->create();
        $admin->syncRoles([Role::findOrCreate('Super System Admin')]);

        $this->actingAs($admin)->get(route('roles.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SuperAdmin/Roles/Index')
                ->where('employeeInformation.0.actions', fn ($actions) => collect($actions)->pluck('permission')->all() === [
                    'view employees', 'import employees', 'create employees', 'edit employees',
                ])
                ->where('employeeInformation.0.manage', 'manage employees'));

        // Every checkbox maps to a permission that exists, or ticking it would fail.
        foreach (['create employees', 'edit employees'] as $permission) {
            $this->assertTrue(Permission::where('name', $permission)->exists(), "missing {$permission}");
        }
    }

    public function test_the_editor_may_add_and_edit_but_the_id_numbers_stay_ticked_on_purpose(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $editor = Role::findByName('Editor');

        $this->assertTrue($editor->hasPermissionTo('create employees'));
        $this->assertTrue($editor->hasPermissionTo('edit employees'));
        $this->assertFalse($editor->hasPermissionTo(EmployeePermissions::IDENTIFICATION));
        $this->assertFalse($editor->hasPermissionTo(EmployeePermissions::SALARY));
    }

    // ----- adding ----------------------------------------------------------------------------

    public function test_the_least_an_employee_needs_is_enough(): void
    {
        $user = $this->hrUser();

        $response = $this->actingAs($user)->post(route('employees.store'), $this->minimal());

        $employee = Employee::firstWhere('employee_code', 'E100');
        $response->assertRedirect(route('employees.show', $employee))->assertSessionHas('success');
        $this->assertSame('Md. Rashedul Islam', $employee->full_name);
        $this->assertSame('active', $employee->status);
        $this->assertSame($user->id, $employee->created_by);
        $this->assertSame($user->id, $employee->updated_by);
        $this->assertSame('EMP-2025-'.str_pad((string) $employee->id, 5, '0', STR_PAD_LEFT), $employee->employee_id);
        $this->assertNull($employee->identification);
        $this->assertCount(0, $employee->addresses);
    }

    public function test_everything_in_the_form_is_saved(): void
    {
        $manager = $this->employee('M1');
        $section = Section::create(['code' => '701', 'name' => 'HR Operations', 'department_id' => $this->hr->id, 'is_active' => true]);

        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal([
            'name_bn' => 'মোঃ রাশেদুল ইসলাম', 'father_name' => 'Md. Abdul Karim', 'mother_name' => 'Rashida Begum',
            'date_of_birth' => '1992-06-15', 'gender' => 'male', 'blood_group' => 'B+', 'marital_status' => 'married',
            'religion' => 'Islam', 'nationality' => 'Bangladeshi',
            'section_id' => $section->id, 'reporting_to_id' => $manager->id, 'employment_nature' => 'permanent', 'confirmation_date' => '2025-07-25',
            'identification' => ['nid_no' => '1992345678901', 'passport_no' => 'A01234567', 'tin_no' => '', 'birth_certificate_no' => '', 'driving_license_no' => ''],
            'present_address' => ['village_road' => 'House 12, Road 3', 'post_office' => 'Mirpur', 'police_station' => 'Mirpur', 'district' => 'Dhaka', 'country' => 'Bangladesh'],
            'permanent_address' => ['village_road' => '', 'post_office' => '', 'police_station' => '', 'district' => '', 'country' => ''],
            'family' => [
                ['id' => null, 'relation' => 'spouse', 'name' => 'Sultana Islam', 'occupation' => 'Teacher', 'mobile' => '01712345678', 'nid_no' => '1234567890', 'date_of_birth' => '', 'is_nominee' => true, 'nominee_share' => '60'],
                ['id' => null, 'relation' => 'child', 'name' => 'Ayan Islam', 'date_of_birth' => '2019-03-12', 'is_nominee' => true, 'nominee_share' => '40'],
            ],
            'education' => [['id' => null, 'degree' => 'MBA', 'institution' => 'University of Dhaka', 'board_university' => 'DU', 'passing_year' => 2018, 'result' => '3.60', 'result_scale' => 4]],
            'experience' => [['id' => null, 'organization' => 'ABC Ltd.', 'designation' => 'Executive', 'from_date' => '2022-01-01', 'to_date' => '2025-01-24', 'leaving_reason' => '']],
        ]))->assertSessionHasNoErrors();

        $employee = Employee::firstWhere('employee_code', 'E100');
        $this->assertSame('1992-06-15', $employee->date_of_birth->toDateString());
        $this->assertSame($manager->id, $employee->reporting_to_id);
        $this->assertSame($section->id, $employee->section_id);
        $this->assertSame('1992345678901', $employee->identification->nid_no);
        $this->assertNull($employee->identification->tin_no);

        // An address with nothing in it is not stored.
        $this->assertSame(['present'], $employee->addresses->pluck('type')->all());
        $this->assertSame('Mirpur', $employee->addresses->first()->police_station);

        $this->assertSame(['Sultana Islam', 'Ayan Islam'], $employee->familyMembers->pluck('name')->all());
        $this->assertSame('1234567890', $employee->familyMembers->first()->nid_no);
        $this->assertEquals([60, 40], $employee->familyMembers->pluck('nominee_share')->map(fn ($s) => (float) $s)->all());
        $this->assertSame('MBA', $employee->educations->first()->degree);
        $this->assertSame(2018, $employee->educations->first()->passing_year);
        $this->assertSame('ABC Ltd.', $employee->experiences->first()->organization);
    }

    public function test_required_fields_are_checked(): void
    {
        $this->actingAs($this->hrUser())->post(route('employees.store'), ['status' => 'active'])
            ->assertSessionHasErrors(['employee_code', 'full_name', 'department_id', 'designation_id', 'joining_date']);

        $this->assertSame(0, Employee::count());
    }

    public function test_the_code_is_checked_like_the_import_checks_it(): void
    {
        $user = $this->hrUser();

        $this->actingAs($user)->post(route('employees.store'), $this->minimal(['employee_code' => 'E 100']))->assertSessionHasErrors('employee_code');
        $this->actingAs($user)->post(route('employees.store'), $this->minimal(['employee_code' => str_repeat('A', 51)]))->assertSessionHasErrors('employee_code');

        $this->employee('E100');
        // The same code in other letters is the same code.
        $this->actingAs($user)->post(route('employees.store'), $this->minimal(['employee_code' => 'e100']))->assertSessionHasErrors('employee_code');

        $this->employee('E200')->delete();
        $this->actingAs($user)->post(route('employees.store'), $this->minimal(['employee_code' => 'E200']))
            ->assertSessionHasErrors(['employee_code' => 'This code belongs to an employee in the Trash. Restore that employee instead.']);

        $this->assertSame(2, Employee::withTrashed()->count());
    }

    public function test_a_link_to_a_master_must_be_a_live_record(): void
    {
        $gone = Department::create(['code' => '999', 'name' => 'Closed', 'short_name' => 'CL']);
        $gone->delete();

        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['department_id' => $gone->id]))->assertSessionHasErrors('department_id');
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['designation_id' => 99999]))->assertSessionHasErrors('designation_id');
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['unit_id' => 99999]))->assertSessionHasErrors('unit_id');

        $this->assertSame(0, Employee::count());
    }

    public function test_a_section_must_belong_to_the_chosen_department(): void
    {
        $merchSection = Section::create(['code' => '702', 'name' => 'Sampling', 'department_id' => $this->merch->id, 'is_active' => true]);

        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['section_id' => $merchSection->id]))
            ->assertSessionHasErrors('section_id');

        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['department_id' => $this->merch->id, 'section_id' => $merchSection->id]))
            ->assertSessionHasNoErrors();
    }

    public function test_values_and_dates_are_checked(): void
    {
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal([
            'gender' => 'robot', 'blood_group' => 'Z+', 'status' => 'gone', 'employment_nature' => 'forever',
            'date_of_birth' => '2999-01-01', 'joining_date' => '25/01/2025', 'confirmation_date' => '2024-01-01',
        ]))->assertSessionHasErrors(['gender', 'blood_group', 'status', 'employment_nature', 'date_of_birth', 'joining_date']);

        // A confirmation before the joining date is an error here (the import only warns).
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['confirmation_date' => '2024-01-01']))
            ->assertSessionHasErrors('confirmation_date');
    }

    public function test_the_manager_must_exist_and_cannot_make_a_loop(): void
    {
        $user = $this->hrUser();
        $boss = $this->employee('BOSS');
        $worker = $this->employee('WORKER', ['reporting_to_id' => $boss->id]);

        $this->actingAs($user)->post(route('employees.store'), $this->minimal(['reporting_to_id' => 99999]))->assertSessionHasErrors('reporting_to_id');

        $this->actingAs($user)->put(route('employees.update', $worker), $this->minimal(['employee_code' => 'WORKER', 'reporting_to_id' => $worker->id]))
            ->assertSessionHasErrors(['reporting_to_id' => 'An employee cannot report to themself.']);

        // The boss reporting to their own worker would be a loop.
        $this->actingAs($user)->put(route('employees.update', $boss), $this->minimal(['employee_code' => 'BOSS', 'reporting_to_id' => $worker->id]))
            ->assertSessionHasErrors('reporting_to_id');
        $this->assertNull($boss->fresh()->reporting_to_id);
    }

    public function test_family_education_and_experience_rows_are_checked(): void
    {
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal([
            'family' => [['relation' => 'cousin', 'name' => '', 'mobile' => 'x', 'is_nominee' => true, 'nominee_share' => '150']],
            'education' => [['degree' => '', 'institution' => 'DU', 'passing_year' => 1800]],
            'experience' => [['organization' => '', 'designation' => 'Clerk', 'from_date' => '2024-05-01', 'to_date' => '2024-01-01']],
        ]))->assertSessionHasErrors([
            'family.0.relation', 'family.0.name', 'family.0.nominee_share',
            'education.0.degree', 'education.0.passing_year',
            'experience.0.organization', 'experience.0.to_date',
        ]);
    }

    public function test_nominee_shares_cannot_add_up_to_more_than_a_hundred(): void
    {
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal([
            'family' => [
                ['relation' => 'spouse', 'name' => 'A', 'is_nominee' => true, 'nominee_share' => '70'],
                ['relation' => 'child', 'name' => 'B', 'is_nominee' => true, 'nominee_share' => '40'],
            ],
        ]))->assertSessionHasErrors('family');

        // A share on someone who is not a nominee is not counted, and is not kept.
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal([
            'family' => [
                ['relation' => 'spouse', 'name' => 'A', 'is_nominee' => true, 'nominee_share' => '100'],
                ['relation' => 'child', 'name' => 'B', 'is_nominee' => false, 'nominee_share' => '50'],
            ],
        ]))->assertSessionHasNoErrors();

        $this->assertNull(EmployeeFamilyMember::firstWhere('name', 'B')->nominee_share);
    }

    public function test_a_row_left_empty_is_not_a_row(): void
    {
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal([
            'family' => [['id' => null, 'relation' => 'child', 'name' => '', 'occupation' => '', 'mobile' => '', 'is_nominee' => false, 'nominee_share' => '']],
            'education' => [['id' => null, 'degree' => '', 'institution' => '', 'passing_year' => '']],
            'experience' => [['organization' => '']],
        ]))->assertSessionHasNoErrors();

        $employee = Employee::firstWhere('employee_code', 'E100');
        $this->assertCount(0, $employee->familyMembers);
        $this->assertCount(0, $employee->educations);
        $this->assertCount(0, $employee->experiences);
    }

    public function test_the_same_nid_is_a_warning_not_an_error(): void
    {
        $other = $this->employee('E1');
        EmployeeIdentification::create(['employee_id' => $other->id, 'nid_no' => '1992345678901']);

        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['identification' => ['nid_no' => '1992345678901']]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning');

        $this->assertNotNull(Employee::firstWhere('employee_code', 'E100'));
    }

    public function test_the_person_goes_back_to_the_form_when_their_role_cannot_open_the_file(): void
    {
        $this->actingAs($this->userWith('create employees'))->post(route('employees.store'), $this->minimal())
            ->assertRedirect(route('employees.create'));

        $employee = Employee::firstWhere('employee_code', 'E100');
        $this->actingAs($this->userWith('edit employees'))->put(route('employees.update', $employee), $this->minimal(['full_name' => 'New Name']))
            ->assertRedirect(route('employees.edit', $employee));
    }

    // ----- the form page ---------------------------------------------------------------------

    public function test_the_add_form_starts_empty(): void
    {
        $this->actingAs($this->hrUser())->get(route('employees.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employees/Form')
                ->where('employee', null)
                ->where('initial.employee_code', '')
                ->where('initial.status', 'active')
                ->where('initial.family', [])
                ->has('initial.identification')
                ->has('options.departments', 2)
                ->where('options.designations.0.label', 'Senior Executive')
                ->where('can.identification', true));
    }

    public function test_the_form_carries_each_departments_ladder_and_each_designations_place_on_it(): void
    {
        // Merchandising follows its own ladder; HR follows none, so it offers the whole master list.
        $ladder = $this->designationCategory('Merchandising');
        $this->merch->update(['designation_category_id' => $ladder->id]);

        $merchandiser = Designation::create(['code' => '301', 'title' => 'Merchandiser', 'serial' => 20]);
        $ladder->designations()->attach([$merchandiser->id => ['serial' => 2], $this->designation->id => ['serial' => 1]]);

        $this->actingAs($this->hrUser())->get(route('employees.create'))
            ->assertInertia(fn (Assert $page) => $page
                // The department says which ladder it follows; null means no ladder.
                ->where('options.departments', fn ($departments) => collect($departments)->firstWhere('id', $this->merch->id)['designation_category_id'] === $ladder->id
                    && collect($departments)->firstWhere('id', $this->hr->id)['designation_category_id'] === null)
                // Each designation carries its place in every ladder it is on, so the form can order them.
                ->where('options.designations', fn ($designations) => collect($designations)->firstWhere('id', $this->designation->id)['ladders'] === [(string) $ladder->id => 1]
                    && collect($designations)->firstWhere('id', $merchandiser->id)['ladders'] === [(string) $ladder->id => 2]));
    }

    public function test_the_edit_form_starts_with_what_is_saved(): void
    {
        $manager = $this->employee('M1');
        $employee = $this->employee('E1', ['full_name' => 'Fatema Akter', 'reporting_to_id' => $manager->id, 'date_of_birth' => '1995-02-03']);
        EmployeeIdentification::create(['employee_id' => $employee->id, 'nid_no' => '555']);
        $employee->familyMembers()->create(['relation' => 'spouse', 'name' => 'Karim', 'nid_no' => '777', 'is_nominee' => true, 'nominee_share' => 100]);

        $this->actingAs($this->hrUser())->get(route('employees.edit', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employees/Form')
                ->where('employee.id', $employee->id)
                ->where('initial.full_name', 'Fatema Akter')
                ->where('initial.date_of_birth', '1995-02-03')
                ->where('initial.identification.nid_no', '555')
                ->where('initial.family.0.name', 'Karim')
                ->where('initial.family.0.nid_no', '777')
                ->where('initial.family.0.nominee_share', 100)
                ->where('reportingTo.label', 'Employee M1 (M1)'));
    }

    public function test_a_master_trashed_after_the_employee_got_it_is_still_listed_for_that_employee(): void
    {
        $closed = Department::create(['code' => '999', 'name' => 'Closed', 'short_name' => 'CL']);
        $employee = $this->employee('E1', ['department_id' => $closed->id]);
        $closed->delete();

        $this->actingAs($this->hrUser())->get(route('employees.edit', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->has('options.departments', 3)
                ->where('options.departments', fn ($departments) => collect($departments)->contains(fn ($d) => $d['id'] === $closed->id && str_ends_with($d['label'], '(deleted)'))));

        // ... and saving without changing it is accepted.
        $this->actingAs($this->hrUser())->put(route('employees.update', $employee), $this->minimal(['employee_code' => 'E1', 'department_id' => $closed->id, 'full_name' => 'Renamed']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $employee->fresh()->full_name);

        // ... but it cannot be chosen for someone else.
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->minimal(['department_id' => $closed->id]))->assertSessionHasErrors('department_id');
    }

    public function test_without_the_identification_permission_the_numbers_are_not_in_the_form(): void
    {
        $employee = $this->employee('E1');
        EmployeeIdentification::create(['employee_id' => $employee->id, 'nid_no' => '555']);
        $employee->familyMembers()->create(['relation' => 'spouse', 'name' => 'Karim', 'nid_no' => '777']);

        $response = $this->actingAs($this->userWith('view employees', 'edit employees', 'create employees'))->get(route('employees.edit', $employee));

        $response->assertInertia(fn (Assert $page) => $page
            ->where('can.identification', false)
            ->missing('initial.identification')
            ->missing('initial.family.0.nid_no')
            ->where('initial.family.0.name', 'Karim'));
        $this->assertStringNotContainsString('555', $response->getContent());
        $this->assertStringNotContainsString('777', $response->getContent());
    }

    // ----- editing ---------------------------------------------------------------------------

    public function test_editing_changes_the_employee_and_keeps_the_system_id(): void
    {
        $employee = $this->employee('E1');
        $employee->forceFill(['employee_id' => $employee->makeEmployeeId()])->save();
        $before = $employee->fresh()->employee_id;
        $user = $this->hrUser();

        $this->actingAs($user)->put(route('employees.update', $employee), $this->minimal([
            'employee_code' => 'E1', 'full_name' => 'Renamed', 'department_id' => $this->merch->id, 'joining_date' => '2024-03-01', 'status' => 'resigned',
        ]))->assertRedirect(route('employees.show', $employee))->assertSessionHas('success');

        $employee->refresh();
        $this->assertSame('Renamed', $employee->full_name);
        $this->assertSame($this->merch->id, $employee->department_id);
        $this->assertSame('resigned', $employee->status);
        $this->assertSame($user->id, $employee->updated_by);
        $this->assertSame($before, $employee->employee_id); // the id made from the year the employee was added never changes
    }

    public function test_an_employee_may_keep_their_own_code_and_may_not_take_another(): void
    {
        $this->employee('E1');
        $other = $this->employee('E2');

        $this->actingAs($this->hrUser())->put(route('employees.update', $other), $this->minimal(['employee_code' => 'e2']))->assertSessionHasNoErrors();
        $this->actingAs($this->hrUser())->put(route('employees.update', $other), $this->minimal(['employee_code' => 'E1']))->assertSessionHasErrors('employee_code');
        $this->assertSame('e2', $other->fresh()->employee_code);
    }

    public function test_a_list_is_what_the_employee_has_afterwards(): void
    {
        $employee = $this->employee('E1');
        $keep = $employee->familyMembers()->create(['relation' => 'spouse', 'name' => 'Karim', 'sort' => 0]);
        $drop = $employee->familyMembers()->create(['relation' => 'child', 'name' => 'Gone', 'sort' => 1]);
        $employee->educations()->create(['degree' => 'BBA']);
        $employee->experiences()->create(['organization' => 'Old Co']);

        $this->actingAs($this->hrUser())->put(route('employees.update', $employee), $this->minimal([
            'employee_code' => 'E1',
            'family' => [
                ['id' => $keep->id, 'relation' => 'spouse', 'name' => 'Karim Uddin'],
                ['id' => null, 'relation' => 'child', 'name' => 'New Child'],
            ],
            'education' => [],
        ]))->assertSessionHasNoErrors();

        $employee->refresh();
        $this->assertSame(['Karim Uddin', 'New Child'], $employee->familyMembers->pluck('name')->all());
        $this->assertSame($keep->id, $employee->familyMembers->first()->id); // updated in place
        $this->assertNull(EmployeeFamilyMember::find($drop->id));
        $this->assertCount(0, $employee->educations);
        // A list the form did not send is left alone.
        $this->assertCount(1, $employee->experiences);
    }

    public function test_a_row_of_another_employee_cannot_be_changed_through_this_one(): void
    {
        $mine = $this->employee('E1');
        $theirs = $this->employee('E2');
        $row = $theirs->educations()->create(['degree' => 'MBA']);

        $this->actingAs($this->hrUser())->put(route('employees.update', $mine), $this->minimal([
            'employee_code' => 'E1',
            'education' => [['id' => $row->id, 'degree' => 'Hijacked']],
        ]))->assertSessionHasErrors('education.0.id');

        $this->assertSame('MBA', EmployeeEducation::find($row->id)->degree);
    }

    public function test_editing_without_the_identification_permission_never_touches_the_numbers(): void
    {
        $employee = $this->employee('E1');
        EmployeeIdentification::create(['employee_id' => $employee->id, 'nid_no' => '555', 'tin_no' => '999']);
        $member = $employee->familyMembers()->create(['relation' => 'spouse', 'name' => 'Karim', 'nid_no' => '777']);

        $this->actingAs($this->userWith('view employees', 'edit employees'))->put(route('employees.update', $employee), $this->minimal([
            'employee_code' => 'E1', 'full_name' => 'Renamed',
            // A hand-made request cannot sneak the numbers in either.
            'identification' => ['nid_no' => 'HACKED'],
            'family' => [['id' => $member->id, 'relation' => 'spouse', 'name' => 'Karim Uddin', 'nid_no' => 'HACKED']],
        ]))->assertSessionHasNoErrors();

        $employee->refresh();
        $this->assertSame('Renamed', $employee->full_name);
        $this->assertSame('555', $employee->identification->nid_no);
        $this->assertSame('999', $employee->identification->tin_no);
        $this->assertSame('Karim Uddin', $member->fresh()->name);
        $this->assertSame('777', $member->fresh()->nid_no);
    }

    public function test_adding_without_the_identification_permission_saves_no_numbers(): void
    {
        $this->actingAs($this->userWith('create employees'))->post(route('employees.store'), $this->minimal([
            'identification' => ['nid_no' => 'HACKED'],
            'family' => [['relation' => 'spouse', 'name' => 'Karim', 'nid_no' => 'HACKED']],
        ]))->assertSessionHasNoErrors();

        $employee = Employee::firstWhere('employee_code', 'E100');
        $this->assertNull($employee->identification);
        $this->assertNull($employee->familyMembers->first()->nid_no);
    }

    public function test_the_ids_of_the_numbers_can_be_cleared_by_someone_who_may_see_them(): void
    {
        $employee = $this->employee('E1');
        EmployeeIdentification::create(['employee_id' => $employee->id, 'nid_no' => '555']);

        $this->actingAs($this->hrUser())->put(route('employees.update', $employee), $this->minimal([
            'employee_code' => 'E1', 'identification' => ['nid_no' => '', 'passport_no' => ''],
        ]))->assertSessionHasNoErrors();

        $this->assertNull($employee->identification()->first()->nid_no);
    }

    public function test_the_permanent_address_can_be_cleared(): void
    {
        $employee = $this->employee('E1');
        $employee->addresses()->create(['type' => 'permanent', 'district' => 'Cumilla']);

        $this->actingAs($this->hrUser())->put(route('employees.update', $employee), $this->minimal([
            'employee_code' => 'E1', 'permanent_address' => ['village_road' => '', 'district' => ''],
        ]))->assertSessionHasNoErrors();

        $this->assertCount(0, $employee->fresh()->addresses);
    }

    public function test_a_deleted_employee_cannot_be_edited(): void
    {
        $employee = $this->employee('E1');
        $employee->delete();

        $this->actingAs($this->hrUser())->get(route('employees.edit', $employee->id))->assertNotFound();
        $this->actingAs($this->hrUser())->put(route('employees.update', $employee->id), $this->minimal(['employee_code' => 'E1']))->assertNotFound();
    }

    // ----- the manager box --------------------------------------------------------------------

    public function test_the_manager_search_finds_by_name_or_code_and_leaves_out_the_employee_themself(): void
    {
        $me = $this->employee('E1', ['full_name' => 'Rashed Karim']);
        $this->employee('E2', ['full_name' => 'Fatema Akter']);
        $this->employee('E3', ['full_name' => 'Karim Uddin']);
        $this->employee('E4', ['full_name' => 'Gone Karim'])->delete();

        $user = $this->hrUser();

        $labels = fn ($response) => collect($response->json())->pluck('label')->all();

        $this->assertSame(['Karim Uddin (E3)', 'Rashed Karim (E1)'], $labels($this->actingAs($user)->getJson(route('employees.lookup', ['q' => 'karim']))));
        $this->assertSame(['Karim Uddin (E3)'], $labels($this->actingAs($user)->getJson(route('employees.lookup', ['q' => 'karim', 'except' => $me->id]))));
        $this->assertSame(['Fatema Akter (E2)'], $labels($this->actingAs($user)->getJson(route('employees.lookup', ['q' => 'e2']))));
        $this->assertSame([], $labels($this->actingAs($user)->getJson(route('employees.lookup', ['q' => 'nobody']))));
    }

    public function test_the_manager_search_is_for_the_form_only(): void
    {
        $this->actingAs($this->userWith('view employees'))->getJson(route('employees.lookup', ['q' => 'a']))->assertForbidden();
        $this->actingAs($this->userWith('create employees'))->getJson(route('employees.lookup', ['q' => 'a']))->assertOk();
        $this->actingAs($this->userWith('edit employees'))->getJson(route('employees.lookup', ['q' => 'a']))->assertOk();
    }
}
