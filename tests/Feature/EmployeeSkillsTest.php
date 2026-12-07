<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeSkill;
use App\Models\User;
use App\Support\Employees\EmployeePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Skills sit with Experience on the "Experience & Skills" tab: the skill, the year it was achieved and the level
 * reached. They are typed on the Add / Edit form, shown on the employee's file, and listed across everyone (or for
 * one employee) on the Skills "view all" page.
 */
class EmployeeSkillsTest extends TestCase
{
    use RefreshDatabase;

    private Department $hr;

    private Designation $executive;

    private Employee $rashed;

    private Employee $fatema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hr = Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR']);
        $this->executive = Designation::create(['code' => '201', 'title' => 'Executive', 'serial' => 20]);

        $this->rashed = $this->employee('E1', 'Rashed Khan');
        $this->fatema = $this->employee('E2', 'Fatema Akter');
    }

    private function employee(string $code, string $name): Employee
    {
        return Employee::create([
            'employee_code' => $code, 'full_name' => $name, 'department_id' => $this->hr->id,
            'designation_id' => $this->executive->id, 'joining_date' => '2020-03-01', 'status' => 'active',
        ]);
    }

    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->givePermissionTo(array_map(fn ($p) => Permission::findOrCreate($p), $permissions));
        $user = User::factory()->create();
        $user->syncRoles([$role]);

        return $user;
    }

    private function hrUser(): User
    {
        return $this->userWith('view employees', 'create employees', 'edit employees', EmployeePermissions::IDENTIFICATION);
    }

    private function skill(Employee $employee, string $name, ?int $year = null, ?string $level = null, int $sort = 0): EmployeeSkill
    {
        return $employee->skills()->create(['name' => $name, 'achieved_year' => $year, 'level' => $level, 'sort' => $sort]);
    }

    /** What the Edit form posts for Rashed, plus anything extra. */
    private function payload(array $with = []): array
    {
        return $with + [
            'employee_code' => 'E1', 'full_name' => 'Rashed Khan', 'department_id' => $this->hr->id,
            'designation_id' => $this->executive->id, 'joining_date' => '2020-03-01', 'status' => 'active',
        ];
    }

    private function save(array $with = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->hrUser())->put(route('employees.update', $this->rashed), $this->payload($with));
    }

    private function rows(User $user, array $query = []): array
    {
        return $this->actingAs($user)->get(route('employee-details.skills', $query))->viewData('page')['props']['rows'];
    }

    // ----- on the employee's file ------------------------------------------------------------------

    public function test_the_file_shows_the_skills_in_the_order_they_were_entered(): void
    {
        $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced', 0);
        $this->skill($this->rashed, 'Negotiation', null, null, 1);
        $this->skill($this->fatema, 'Welding', 2015, 'expert');

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', ['employee' => $this->rashed->id, 'tab' => 'experience']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'experience')
                ->has('employee.skills', 2)
                ->where('employee.skills.0.name', 'Microsoft Excel')
                ->where('employee.skills.0.achieved_year', 2019)
                ->where('employee.skills.0.level', 'advanced')
                // What is not known stays empty (the page shows a dash).
                ->where('employee.skills.1.name', 'Negotiation')
                ->where('employee.skills.1.achieved_year', null)
                ->where('employee.skills.1.level', null));
    }

    public function test_an_employee_with_no_skill_has_an_empty_list(): void
    {
        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $this->rashed))
            ->assertInertia(fn (Assert $page) => $page->has('employee.skills', 0));
    }

    // ----- the Edit form carries them ---------------------------------------------------------------

    public function test_the_edit_form_starts_with_the_saved_skills_and_offers_the_levels(): void
    {
        $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced');
        $this->skill($this->rashed, 'Negotiation');

        $this->actingAs($this->hrUser())->get(route('employees.edit', $this->rashed))
            ->assertInertia(fn (Assert $page) => $page
                ->where('enums.skillLevels', ['beginner', 'intermediate', 'advanced', 'expert'])
                ->has('initial.skills', 2)
                ->where('initial.skills.0.name', 'Microsoft Excel')
                ->where('initial.skills.0.achieved_year', 2019)
                ->where('initial.skills.0.level', 'advanced')
                // A box left empty goes to the form as an empty string, as the other lists do.
                ->where('initial.skills.1.achieved_year', '')
                ->where('initial.skills.1.level', ''));

        $this->actingAs($this->hrUser())->get(route('employees.create'))
            ->assertInertia(fn (Assert $page) => $page->where('initial.skills', []));
    }

    // ----- saving -----------------------------------------------------------------------------------

    public function test_skills_are_added_with_the_employee_form(): void
    {
        $this->save(['skills' => [
            ['name' => 'Microsoft Excel', 'achieved_year' => '2019', 'level' => 'advanced'],
            ['name' => 'Negotiation', 'achieved_year' => '', 'level' => ''],
        ]])->assertSessionHasNoErrors();

        $skills = $this->rashed->skills()->get();
        $this->assertSame(['Microsoft Excel', 'Negotiation'], $skills->pluck('name')->all());
        $this->assertSame([2019, null], $skills->pluck('achieved_year')->all());
        $this->assertSame(['advanced', null], $skills->pluck('level')->all());
        $this->assertSame([0, 1], $skills->pluck('sort')->all());
    }

    public function test_a_skill_can_be_changed_and_one_left_out_is_removed(): void
    {
        $excel = $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced');
        $gone = $this->skill($this->rashed, 'Typing', 2010, 'beginner', 1);

        $this->save(['skills' => [['id' => $excel->id, 'name' => 'Excel & Power BI', 'achieved_year' => '2023', 'level' => 'expert']]])
            ->assertSessionHasNoErrors();

        $this->assertSame(['Excel & Power BI', 2023, 'expert'], [$excel->fresh()->name, $excel->fresh()->achieved_year, $excel->fresh()->level]);
        $this->assertNull(EmployeeSkill::find($gone->id));
    }

    public function test_a_form_that_does_not_send_skills_leaves_them_alone(): void
    {
        $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced');

        $this->save()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->rashed->skills()->count());

        // An empty list, on the other hand, is "no skills".
        $this->save(['skills' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->rashed->skills()->count());
    }

    public function test_a_blank_row_is_not_a_skill(): void
    {
        $this->save(['skills' => [
            ['name' => '', 'achieved_year' => '', 'level' => ''],
            ['name' => 'Negotiation', 'achieved_year' => '', 'level' => ''],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['Negotiation'], $this->rashed->skills()->pluck('name')->all());
    }

    // ----- the rules --------------------------------------------------------------------------------

    public function test_a_skill_needs_a_name_but_nothing_else(): void
    {
        $this->save(['skills' => [['name' => '', 'achieved_year' => '2020', 'level' => 'expert']]])
            ->assertSessionHasErrors('skills.0.name');

        $this->assertSame(0, $this->rashed->skills()->count());
    }

    public function test_the_year_is_a_year_that_has_come(): void
    {
        $thisYear = now()->year;
        $row = fn ($year) => ['skills' => [['name' => 'Excel', 'achieved_year' => $year, 'level' => '']]];

        $this->save($row(1899))->assertSessionHasErrors('skills.0.achieved_year');
        $this->save($row($thisYear + 1))->assertSessionHasErrors('skills.0.achieved_year');
        $this->save($row('last year'))->assertSessionHasErrors('skills.0.achieved_year');
        $this->save($row('2019.5'))->assertSessionHasErrors('skills.0.achieved_year');

        $this->save($row(1900))->assertSessionHasNoErrors();
        $this->save($row($thisYear))->assertSessionHasNoErrors();
        $this->assertSame($thisYear, $this->rashed->skills()->first()->achieved_year);
    }

    public function test_the_level_must_be_one_of_the_four(): void
    {
        $this->save(['skills' => [['name' => 'Excel', 'achieved_year' => '', 'level' => 'guru']]])->assertSessionHasErrors('skills.0.level');

        foreach (EmployeeSkill::LEVELS as $level) {
            $this->save(['skills' => [['name' => 'Excel', 'achieved_year' => '', 'level' => $level]]])->assertSessionHasNoErrors();
            $this->assertSame($level, $this->rashed->skills()->first()->level);
        }
    }

    public function test_the_same_skill_cannot_be_listed_twice(): void
    {
        $this->save(['skills' => [
            ['name' => 'Microsoft Excel', 'achieved_year' => '2019', 'level' => 'advanced'],
            ['name' => 'Negotiation', 'achieved_year' => '', 'level' => ''],
            ['name' => '  microsoft EXCEL ', 'achieved_year' => '2021', 'level' => 'expert'],
        ]])->assertSessionHasErrors('skills.2.name')->assertSessionDoesntHaveErrors('skills.0.name');

        $this->assertSame(0, $this->rashed->skills()->count());
    }

    public function test_the_list_is_limited_and_a_skill_of_another_employee_cannot_be_edited_through_this_one(): void
    {
        $foreign = $this->skill($this->fatema, 'Welding', 2015, 'expert');

        $this->save(['skills' => [['id' => $foreign->id, 'name' => 'Stolen', 'achieved_year' => '', 'level' => '']]])
            ->assertSessionHasErrors('skills.0.id');
        $this->assertSame('Welding', $foreign->fresh()->name);

        $many = array_map(fn ($i) => ['name' => "Skill {$i}", 'achieved_year' => '', 'level' => ''], range(1, 51));
        $this->save(['skills' => $many])->assertSessionHasErrors('skills');
        $this->assertSame(0, $this->rashed->skills()->count());
    }

    public function test_only_a_role_that_may_edit_employees_can_save_skills(): void
    {
        $this->save(['skills' => [['name' => 'Excel', 'achieved_year' => '', 'level' => '']]], $this->userWith('view employees'))->assertForbidden();

        $this->assertSame(0, $this->rashed->skills()->count());
    }

    // ----- the "view all" page ----------------------------------------------------------------------

    public function test_the_skills_page_lists_every_employees_skills(): void
    {
        $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced');
        $this->skill($this->fatema, 'Welding', 2015, 'expert');

        $this->actingAs($this->userWith('view employees'))->get(route('employee-details.skills'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Employees/Details')
                ->where('section', 'skills')
                ->where('title', 'Skills')
                ->where('columns', fn ($columns) => collect($columns)->pluck('label')->all() === ['Employee', 'Skill', 'Year Achieved', 'Level'])
                ->has('rows', 2)
                ->where('rows.0.name', 'Microsoft Excel')
                ->where('rows.0.achieved_year', 2019)
                ->where('rows.0.level', 'advanced')
                ->where('rows.0.employee.code', 'E1')
                ->where('rows.1.name', 'Welding'));
    }

    public function test_the_skills_page_searches_by_skill_or_employee_and_filters_by_level(): void
    {
        $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced');
        $this->skill($this->fatema, 'Welding', 2015, 'expert');
        $this->skill($this->fatema, 'Typing', 2010, 'beginner', 1);
        $user = $this->userWith('view employees');

        $this->assertSame(['Welding'], array_column($this->rows($user, ['search' => 'weld']), 'name'));
        $this->assertSame(['Welding', 'Typing'], array_column($this->rows($user, ['search' => 'fatema']), 'name'), 'by the employee');
        $this->assertSame(['Welding'], array_column($this->rows($user, ['level' => 'expert']), 'name'));
        $this->assertSame([], $this->rows($user, ['level' => 'expert', 'search' => 'excel']));
        // A level that is not one of the four is ignored, not an error.
        $this->assertCount(3, $this->rows($user, ['level' => 'guru']));
    }

    public function test_the_skills_page_can_show_one_employees_own_skills(): void
    {
        $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced');
        $this->skill($this->fatema, 'Welding', 2015, 'expert');
        $user = $this->userWith('view employees');

        $this->actingAs($user)->get(route('employee-details.skills', ['employee' => $this->rashed->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('employee.code', 'E1')
                ->has('rows', 1)
                ->where('rows.0.name', 'Microsoft Excel'));

        $this->actingAs($user)->get(route('employee-details.skills', ['employee' => 99999]))->assertNotFound();
    }

    public function test_the_skills_page_needs_view_employees_and_leaves_out_employees_in_the_trash(): void
    {
        $this->skill($this->rashed, 'Microsoft Excel', 2019, 'advanced');
        $this->skill($this->fatema, 'Welding', 2015, 'expert');

        $this->get(route('employee-details.skills'))->assertRedirect(route('login'));
        $this->actingAs($this->userWith('view dashboard'))->get(route('employee-details.skills'))->assertForbidden();

        $this->fatema->delete();
        $this->assertSame(['Microsoft Excel'], array_column($this->rows($this->userWith('view employees')), 'name'));
    }
}
