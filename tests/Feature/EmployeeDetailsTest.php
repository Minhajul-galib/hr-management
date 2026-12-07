<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Support\Employees\EmployeePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The "view all" pages behind the Employee Information links: Employment Info, Family Information,
 * Education and Experience, each one table across every employee.
 */
class EmployeeDetailsTest extends TestCase
{
    use RefreshDatabase;

    private Department $hr;

    private Department $merch;

    private Employee $rashed;

    private Employee $fatema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hr = Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR', 'designation_category_id' => $this->designationCategory()->id]);
        $this->merch = Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER']);
        $designation = Designation::create(['code' => '202', 'title' => 'Senior Executive', 'serial' => 12]);

        $this->rashed = Employee::create(['employee_code' => 'E1', 'full_name' => 'Md. Rashedul Islam', 'department_id' => $this->hr->id, 'designation_id' => $designation->id, 'joining_date' => '2025-01-25', 'status' => 'active', 'employment_nature' => 'permanent']);
        $this->fatema = Employee::create(['employee_code' => 'E2', 'full_name' => 'Fatema Akter', 'department_id' => $this->merch->id, 'joining_date' => '2024-03-01', 'status' => 'resigned']);

        $this->rashed->familyMembers()->create(['relation' => 'spouse', 'name' => 'Sultana Islam', 'occupation' => 'Teacher', 'nid_no' => '1999999999', 'is_nominee' => true, 'nominee_share' => 100]);
        $this->rashed->familyMembers()->create(['relation' => 'child', 'name' => 'Ayan Islam']);
        $this->fatema->familyMembers()->create(['relation' => 'father', 'name' => 'Abdul Akter']);

        $this->rashed->educations()->create(['degree' => 'MBA', 'institution' => 'University of Dhaka', 'passing_year' => 2018, 'result' => '3.60', 'result_scale' => 4]);
        $this->fatema->educations()->create(['degree' => 'BBA', 'institution' => 'National University']);

        $this->rashed->experiences()->create(['organization' => 'ABC Ltd.', 'designation' => 'Executive', 'from_date' => '2022-01-01', 'to_date' => '2024-12-31']);
        $this->fatema->experiences()->create(['organization' => 'XYZ Group']);
    }

    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->givePermissionTo(array_map(fn ($p) => Permission::findOrCreate($p), $permissions));
        $user = User::factory()->create();
        $user->syncRoles([$role]);

        return $user;
    }

    private function rows(User $user, string $section, array $query = []): array
    {
        return $this->actingAs($user)->get(route("employee-details.{$section}", $query))->viewData('page')['props']['rows'];
    }

    // ----- access -----------------------------------------------------------------------------

    public function test_guests_are_sent_to_login_and_the_pages_need_view_employees(): void
    {
        $nobody = $this->userWith('view dashboard');

        foreach (['employment', 'family', 'education', 'experience'] as $section) {
            $this->get(route("employee-details.{$section}"))->assertRedirect(route('login'));
        }
        foreach (['employment', 'family', 'education', 'experience'] as $section) {
            $this->actingAs($nobody)->get(route("employee-details.{$section}"))->assertForbidden();

            foreach (['view employees', 'manage employees'] as $permission) {
                $this->actingAs($this->userWith($permission))->get(route("employee-details.{$section}"))
                    ->assertOk()
                    ->assertInertia(fn (Assert $page) => $page->component('Employees/Details')->where('section', $section));
            }
        }
    }

    public function test_only_view_employees_is_needed_not_import(): void
    {
        $importOnly = $this->userWith('import employees');

        $this->actingAs($importOnly)->get(route('employee-details.family'))->assertForbidden();
    }

    public function test_an_unknown_section_is_not_found(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('employee-details.salary'));
        $this->actingAs($this->userWith('view employees'))->get('/employee-details/salary')->assertNotFound();
    }

    // ----- what each page lists ---------------------------------------------------------------------

    public function test_employment_info_lists_every_employee_with_where_they_work(): void
    {
        $rows = $this->rows($this->userWith('view employees'), 'employment');

        $this->assertSame(['E1', 'E2'], array_column(array_column($rows, 'employee'), 'code'));
        $this->assertSame('Human Resources', $rows[0]['employee']['department']);
        $this->assertSame(['Senior Executive', 'General', 'permanent', '25-01-2025', 'active'], [$rows[0]['designation'], $rows[0]['designation_category'], $rows[0]['employment_nature'], $rows[0]['joining_date'], $rows[0]['status']]);
        $this->assertNull($rows[1]['designation']);
    }

    public function test_employment_info_filters_by_department_and_status(): void
    {
        $user = $this->userWith('view employees');
        $codes = fn (array $q) => array_column(array_column($this->rows($user, 'employment', $q), 'employee'), 'code');

        $this->assertSame(['E2'], $codes(['department_id' => $this->merch->id]));
        $this->assertSame(['E2'], $codes(['status' => 'resigned']));
        $this->assertSame([], $codes(['department_id' => $this->merch->id, 'status' => 'active']));
        $this->assertSame(['E1', 'E2'], $codes(['status' => 'not-a-status']), 'an unknown filter value is ignored');
        $this->assertSame(['E1'], $codes(['search' => 'rashedul']));
    }

    public function test_family_information_lists_every_family_member_with_their_employee(): void
    {
        $rows = $this->rows($this->userWith('view employees'), 'family');

        $this->assertSame(['Sultana Islam', 'Ayan Islam', 'Abdul Akter'], array_column($rows, 'name'));
        $this->assertSame('E1', $rows[0]['employee']['code']);
        $this->assertSame('Nominee 100%', $rows[0]['nominee']);
        $this->assertNull($rows[1]['nominee']);
        $this->assertSame($this->rashed->id, $rows[0]['employee_id']);
    }

    public function test_family_information_filters_by_relation_and_nominee_and_searches_the_employee_too(): void
    {
        $user = $this->userWith('view employees');
        $names = fn (array $q) => array_column($this->rows($user, 'family', $q), 'name');

        $this->assertSame(['Abdul Akter'], $names(['relation' => 'father']));
        $this->assertSame(['Sultana Islam'], $names(['nominee' => 'yes']));
        $this->assertSame(['Sultana Islam'], $names(['search' => 'teacher']), 'occupation is searched');
        $this->assertSame(['Sultana Islam', 'Ayan Islam'], $names(['search' => 'rashedul']), "the employee's own name finds their family");
        $this->assertSame(['Abdul Akter'], $names(['search' => 'e2']), "the employee's code finds their family");
        $this->assertSame(['Ayan Islam'], $names(['search' => 'e1 ayan']), 'every word must match');
    }

    public function test_family_nid_is_hidden_unless_the_role_may_see_identification(): void
    {
        $plain = $this->actingAs($this->userWith('manage employees'))->get(route('employee-details.family'));
        $plain->assertInertia(fn (Assert $page) => $page->where('identificationHidden', true)->where('rows.0.nid_no', null));
        $this->assertStringNotContainsString('1999999999', $plain->getContent());

        $this->actingAs($this->userWith('view employees', EmployeePermissions::IDENTIFICATION))->get(route('employee-details.family'))
            ->assertInertia(fn (Assert $page) => $page->where('identificationHidden', false)->where('rows.0.nid_no', '1999999999'));
    }

    public function test_education_lists_and_searches_degrees_across_employees(): void
    {
        $user = $this->userWith('view employees');

        $rows = $this->rows($user, 'education');
        $this->assertSame(['MBA', 'BBA'], array_column($rows, 'degree'));
        $this->assertSame('3.60 / 4.00', $rows[0]['result']);
        $this->assertNull($rows[1]['result']);

        $this->assertSame(['BBA'], array_column($this->rows($user, 'education', ['search' => 'national']), 'degree'));
        $this->assertSame(['MBA'], array_column($this->rows($user, 'education', ['search' => 'rashedul']), 'degree'));
    }

    public function test_experience_lists_previous_employers_with_how_long(): void
    {
        $user = $this->userWith('view employees');

        $rows = $this->rows($user, 'experience');
        $this->assertSame(['ABC Ltd.', 'XYZ Group'], array_column($rows, 'organization'));
        $this->assertSame(['01-01-2022', '31-12-2024', '3 Years'], [$rows[0]['from_date'], $rows[0]['to_date'], $rows[0]['duration']]);
        $this->assertNull($rows[1]['duration'], 'no dates, no duration');

        $this->assertSame(['XYZ Group'], array_column($this->rows($user, 'experience', ['search' => 'xyz']), 'organization'));
    }

    public function test_rows_of_an_employee_in_the_trash_are_not_listed(): void
    {
        $this->fatema->delete();
        $user = $this->userWith('view employees');

        foreach (['employment', 'family', 'education', 'experience'] as $section) {
            $this->assertCount($section === 'family' ? 2 : 1, $this->rows($user, $section), $section);
        }
    }

    public function test_the_pages_are_paged_on_the_server(): void
    {
        foreach (range(1, 30) as $i) {
            $this->rashed->educations()->create(['degree' => "Course {$i}"]);
        }
        $user = $this->userWith('view employees');

        $this->actingAs($user)->get(route('employee-details.education'))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 25)->where('pagination.total', 32)->where('pagination.last_page', 2));
        $this->actingAs($user)->get(route('employee-details.education', ['page' => 2]))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 7));
        $this->actingAs($user)->get(route('employee-details.education', ['per_page' => 50]))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 32));
    }

    // ----- one employee's own rows (the "View all ..." links on their file) -----------------------------------

    public function test_with_an_employee_each_page_shows_only_that_employees_rows(): void
    {
        $user = $this->userWith('view employees');
        $of = fn (string $section, Employee $e) => $this->rows($user, $section, ['employee' => $e->id]);

        // Rashed has two family members, Fatema one: each sees only their own.
        $this->assertSame(['Sultana Islam', 'Ayan Islam'], array_column($of('family', $this->rashed), 'name'));
        $this->assertSame(['Abdul Akter'], array_column($of('family', $this->fatema), 'name'));
        $this->assertSame(['MBA'], array_column($of('education', $this->rashed), 'degree'));
        $this->assertSame(['XYZ Group'], array_column($of('experience', $this->fatema), 'organization'));

        // Employment is one row: the employee's own.
        $this->assertSame(['E1'], array_column(array_column($of('employment', $this->rashed), 'employee'), 'code'));
    }

    public function test_the_page_says_whose_rows_they_are_and_leaves_out_search_and_filters(): void
    {
        $this->actingAs($this->userWith('view employees'))
            ->get(route('employee-details.family', ['employee' => $this->rashed->id, 'search' => 'nothing-matches', 'relation' => 'father']))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employees/Details')
                ->where('employee', ['id' => $this->rashed->id, 'code' => 'E1', 'name' => 'Md. Rashedul Islam', 'department' => 'Human Resources'])
                ->where('filters', [])
                ->where('query.search', '')
                ->where('query.relation', '')
                // The search and the filter that would have emptied the list are not applied.
                ->has('rows', 2));
    }

    public function test_the_all_employees_page_names_nobody(): void
    {
        $this->actingAs($this->userWith('view employees'))->get(route('employee-details.family'))
            ->assertInertia(fn (Assert $page) => $page->where('employee', null)->has('rows', 3)->has('filters', 2));
    }

    public function test_an_employee_page_keeps_its_rows_together_unless_asked_for_less(): void
    {
        foreach (range(1, 30) as $i) {
            $this->rashed->educations()->create(['degree' => "Course {$i}"]);
        }
        $user = $this->userWith('view employees');

        // 31 degrees, all on one page (the everyone page would stop at 25).
        $this->actingAs($user)->get(route('employee-details.education', ['employee' => $this->rashed->id]))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 31)->where('pagination.total', 31)->where('pagination.last_page', 1));
        $this->actingAs($user)->get(route('employee-details.education', ['employee' => $this->rashed->id, 'per_page' => 25]))
            ->assertInertia(fn (Assert $page) => $page->has('rows', 25)->where('pagination.last_page', 2));
    }

    public function test_an_employee_that_is_not_there_or_in_the_trash_is_not_found(): void
    {
        $user = $this->userWith('view employees');

        $this->actingAs($user)->get(route('employee-details.experience', ['employee' => 99999]))->assertNotFound();

        $this->fatema->delete();
        $this->actingAs($user)->get(route('employee-details.experience', ['employee' => $this->fatema->id]))->assertNotFound();

        // Something that is not an id is no employee at all: the page is the everyone page.
        $this->actingAs($user)->get(route('employee-details.experience', ['employee' => 'abc']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('employee', null));
    }

    public function test_an_employee_page_still_needs_view_employees_and_still_hides_family_nid(): void
    {
        $query = ['employee' => $this->rashed->id];

        $this->get(route('employee-details.family', $query))->assertRedirect(route('login'));
        $this->actingAs($this->userWith('view dashboard'))->get(route('employee-details.family', $query))->assertForbidden();

        // Without `view employee identification` the family's NID is never in the page, scoped or not.
        $without = $this->rows($this->userWith('view employees'), 'family', $query);
        $this->assertSame([null, null], array_column($without, 'nid_no'));
        $with = $this->rows($this->userWith('view employees', EmployeePermissions::IDENTIFICATION), 'family', $query);
        $this->assertSame(['1999999999', null], array_column($with, 'nid_no'));
    }

    // ----- the employee's file opens on the matching tab ---------------------------------------------------

    public function test_a_file_opens_on_the_tab_a_view_all_page_links_to(): void
    {
        $user = $this->userWith('view employees');

        $this->actingAs($user)->get(route('employees.show', $this->rashed))->assertInertia(fn (Assert $page) => $page->where('tab', 'personal'));
        $this->actingAs($user)->get(route('employees.show', ['employee' => $this->rashed->id, 'tab' => 'education']))
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'education'));
        $this->actingAs($user)->get(route('employees.show', ['employee' => $this->rashed->id, 'tab' => 'bogus']))
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'personal')->where('focus', null));
    }

    public function test_family_is_a_part_of_the_personal_tab_and_a_link_to_it_scrolls_there(): void
    {
        $user = $this->userWith('view employees');

        // There is no Family & Nominee tab any more: the section is on the Personal Information tab.
        $this->actingAs($user)->get(route('employees.show', ['employee' => $this->rashed->id, 'tab' => 'family']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'personal')
                ->where('focus', 'family')
                // The family is still sent: the Personal tab shows it.
                ->has('employee.family', 2));

        $this->actingAs($user)->get(route('employees.show', $this->rashed))
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'personal')->where('focus', null));
    }
}
