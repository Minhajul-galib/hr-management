<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\EmployeeLifeCycle;
use App\Models\Section;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Support\Employees\EmployeePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The life cycle (named "Clifton Life Cycle" until the company renames it): what happened to an employee AFTER
 * joining. The stage they are in now is made from their own post, so every employee has one; the stages that
 * ended are rows, added on the Edit form. Experience is the other history, before joining.
 */
class EmployeeLifeCycleTest extends TestCase
{
    use RefreshDatabase;

    private Department $hr;

    private Department $merch;

    private Designation $executive;

    private Designation $senior;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hr = Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR']);
        $this->merch = Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER']);
        $this->executive = Designation::create(['code' => '201', 'title' => 'Executive', 'serial' => 20]);
        $this->senior = Designation::create(['code' => '202', 'title' => 'Senior Executive', 'serial' => 12]);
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

    /** Joined 1 March 2020 as a Senior Executive in HR: the post they hold now. */
    private function employee(string $code = 'E1', array $with = []): Employee
    {
        return Employee::create($with + [
            'employee_code' => $code, 'full_name' => "Employee {$code}", 'department_id' => $this->hr->id,
            'designation_id' => $this->senior->id, 'joining_date' => '2020-03-01', 'status' => 'active',
        ]);
    }

    private function stage(Employee $employee, array $with = []): EmployeeLifeCycle
    {
        return $employee->lifeCycles()->create($with + [
            'from_date' => '2020-03-01', 'to_date' => '2022-02-28', 'designation_id' => $this->executive->id,
            'department_id' => $this->merch->id, 'ended_by' => 'promotion',
        ]);
    }

    /** What the Edit form posts for the employee made by employee(), plus anything extra. */
    private function payload(array $with = []): array
    {
        return $with + [
            'employee_code' => 'E1', 'full_name' => 'Employee E1', 'department_id' => $this->hr->id,
            'designation_id' => $this->senior->id, 'joining_date' => '2020-03-01', 'status' => 'active',
        ];
    }

    private function save(Employee $employee, array $with = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->hrUser())->put(route('employees.update', $employee), $this->payload($with));
    }

    // ----- the current stage is always there -------------------------------------------------------

    public function test_every_employee_has_a_current_stage_without_anyone_entering_it(): void
    {
        $employee = $this->employee();

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->has('lifeCycle', 1)
                ->where('lifeCycle.0.current', true)
                // It starts at the joining date and runs to now, and is the employee's own post.
                ->where('lifeCycle.0.from_date', '01-03-2020')
                ->where('lifeCycle.0.to_date', null)
                ->where('lifeCycle.0.designation', 'Senior Executive')
                ->where('lifeCycle.0.department', 'Human Resources')
                ->where('lifeCycle.0.ended_by', null));
    }

    public function test_the_current_stage_starts_the_day_after_the_last_one_ended(): void
    {
        $employee = $this->employee();
        // Saved out of order on purpose: the file goes by date, not by when a stage was entered.
        $this->stage($employee, ['from_date' => '2022-03-01', 'to_date' => '2024-06-30', 'designation_id' => $this->senior->id, 'ended_by' => 'transfer']);
        $this->stage($employee);

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->has('lifeCycle', 3)
                // Newest first: now, then the later stage that ended, then the earlier one.
                ->where('lifeCycle.0.current', true)
                ->where('lifeCycle.0.from_date', '01-07-2024')
                ->where('lifeCycle.1', fn ($s) => $s['current'] === false && $s['from_date'] === '01-03-2022' && $s['to_date'] === '30-06-2024'
                    && $s['ended_by'] === 'transfer' && $s['duration'] === '2 Years 4 Months' && $s['designation'] === 'Senior Executive')
                ->where('lifeCycle.2', fn ($s) => $s['from_date'] === '01-03-2020' && $s['to_date'] === '28-02-2022'
                    && $s['ended_by'] === 'promotion' && $s['duration'] === '2 Years' && $s['designation'] === 'Executive' && $s['department'] === 'Merchandising'));
    }

    public function test_a_stage_still_names_a_post_that_was_trashed_afterwards(): void
    {
        $employee = $this->employee();
        $this->stage($employee);
        $this->executive->delete();

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('lifeCycle.1.designation', 'Executive'));
    }

    public function test_an_employee_without_a_joining_date_has_a_current_stage_with_no_start(): void
    {
        $employee = $this->employee('E1', ['joining_date' => null]);

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('lifeCycle.0.from_date', null)->where('lifeCycle.0.duration', null));
    }

    public function test_the_life_cycle_is_a_tab_of_the_file(): void
    {
        $employee = $this->employee();

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', ['employee' => $employee->id, 'tab' => 'lifecycle']))
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'lifecycle'));
    }

    // ----- its name is the company's own -------------------------------------------------------------

    public function test_it_is_called_clifton_life_cycle_until_the_company_renames_it(): void
    {
        $employee = $this->employee();
        $viewer = $this->userWith('view employees', 'edit employees');

        $this->actingAs($viewer)->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('lifeCycleLabel', 'Clifton Life Cycle'));
        $this->actingAs($viewer)->get(route('employees.edit', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('lifeCycleLabel', 'Clifton Life Cycle'));

        Setting::set(EmployeeLifeCycle::LABEL_SETTING, 'Career Journey');

        $this->actingAs($viewer)->get(route('employees.show', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('lifeCycleLabel', 'Career Journey'));
        $this->actingAs($viewer)->get(route('employees.edit', $employee))
            ->assertInertia(fn (Assert $page) => $page->where('lifeCycleLabel', 'Career Journey'));
    }

    public function test_the_label_is_edited_in_system_settings_and_an_empty_one_means_the_default(): void
    {
        $admin = $this->userWith('manage settings');

        $this->actingAs($admin)->post(route('settings.update'), ['employee_life_cycle_label' => '  Employee   Journey '])
            ->assertSessionHasNoErrors();
        $this->assertSame('Employee Journey', EmployeeLifeCycle::label());

        $this->actingAs($admin)->get(route('settings.index'))
            ->assertInertia(fn (Assert $page) => $page->where('currentSettings.employee_life_cycle_label', 'Employee Journey'));

        // Emptied, it is the default again.
        $this->actingAs($admin)->post(route('settings.update'), ['employee_life_cycle_label' => ''])->assertSessionHasNoErrors();
        $this->assertSame('Clifton Life Cycle', EmployeeLifeCycle::label());
        $this->actingAs($admin)->get(route('settings.index'))
            ->assertInertia(fn (Assert $page) => $page->where('currentSettings.employee_life_cycle_label', 'Clifton Life Cycle'));
    }

    public function test_the_label_has_a_length_limit_and_needs_the_settings_permission(): void
    {
        $this->actingAs($this->userWith('manage settings'))
            ->post(route('settings.update'), ['employee_life_cycle_label' => str_repeat('x', 61)])
            ->assertSessionHasErrors('employee_life_cycle_label');

        $this->actingAs($this->userWith('view employees', 'edit employees'))
            ->post(route('settings.update'), ['employee_life_cycle_label' => 'Hacked'])
            ->assertForbidden();

        $this->assertSame('Clifton Life Cycle', EmployeeLifeCycle::label());
    }

    // ----- the Edit form -----------------------------------------------------------------------------

    public function test_the_edit_form_starts_from_the_saved_stages_and_keeps_a_trashed_post_in_its_lists(): void
    {
        $employee = $this->employee();
        $stage = $this->stage($employee, ['remarks' => 'Performance based']);
        $this->executive->delete();

        $this->actingAs($this->hrUser())->get(route('employees.edit', $employee))
            ->assertInertia(fn (Assert $page) => $page
                ->has('initial.life_cycle', 1)
                ->where('initial.life_cycle.0', fn ($row) => $row['id'] === $stage->id && $row['from_date'] === '2020-03-01' && $row['to_date'] === '2022-02-28'
                    && $row['designation_id'] === $this->executive->id && $row['section_id'] === '' && $row['ended_by'] === 'promotion' && $row['remarks'] === 'Performance based')
                ->where('enums.endedBy', ['promotion', 'transfer', 'demotion', 'other'])
                // The trashed designation is still a choice, marked, so the box does not show up empty.
                ->where('options.designations', fn ($list) => collect($list)->contains(fn ($d) => $d['id'] === $this->executive->id && str_ends_with($d['label'], '(deleted)'))));

        $this->actingAs($this->hrUser())->get(route('employees.create'))
            ->assertInertia(fn (Assert $page) => $page->where('initial.life_cycle', []));
    }

    public function test_stages_are_added_changed_and_removed_with_the_form(): void
    {
        $employee = $this->employee();
        $unit = Unit::create(['unit_code' => 'F01-HO', 'name' => 'Head Office']);

        $this->save($employee, ['life_cycle' => [
            ['from_date' => '2020-03-01', 'to_date' => '2022-02-28', 'designation_id' => $this->executive->id, 'department_id' => $this->merch->id, 'unit_id' => $unit->id, 'ended_by' => 'promotion', 'remarks' => 'Performance based'],
            ['from_date' => '2022-03-01', 'to_date' => '2023-12-31', 'designation_id' => $this->senior->id, 'department_id' => $this->hr->id, 'ended_by' => 'transfer'],
        ]])->assertSessionHasNoErrors();

        $rows = $employee->fresh()->lifeCycles;
        $this->assertCount(2, $rows);
        $this->assertSame([$this->executive->id, $this->senior->id], $rows->pluck('designation_id')->all());
        $this->assertSame($unit->id, $rows[0]->unit_id);
        $this->assertSame('Performance based', $rows[0]->remarks);

        // Change one (it has its id; the unit is emptied, as the form does with an empty box), drop the other
        // (it is not sent), add a new one.
        $first = $rows[0];
        $this->save($employee, ['life_cycle' => [
            ['id' => $first->id, 'from_date' => '2020-03-01', 'to_date' => '2022-02-28', 'designation_id' => $this->executive->id, 'department_id' => $this->merch->id, 'unit_id' => '', 'ended_by' => 'other', 'remarks' => 'Changed'],
            ['from_date' => '2023-01-01', 'to_date' => '2023-12-31', 'designation_id' => $this->senior->id],
        ]])->assertSessionHasNoErrors();

        $rows = $employee->fresh()->lifeCycles;
        $this->assertCount(2, $rows);
        $this->assertSame($first->id, $rows[0]->id);
        $this->assertSame(['other', 'Changed', null], [$rows[0]->ended_by, $rows[0]->remarks, $rows[0]->unit_id]);
        $this->assertSame('2023-01-01', $rows[1]->from_date->toDateString());

        // A column the request does not carry at all stays as saved (as for the other lists).
        $this->save($employee, ['life_cycle' => [
            ['id' => $first->id, 'from_date' => '2020-03-01', 'to_date' => '2022-02-28', 'remarks' => 'Only these two'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame([$this->executive->id, 'Only these two'], [$first->fresh()->designation_id, $first->fresh()->remarks]);
    }

    public function test_a_form_without_the_list_leaves_the_stages_alone_and_a_blank_row_is_dropped(): void
    {
        $employee = $this->employee();
        $this->stage($employee);

        $this->save($employee)->assertSessionHasNoErrors();
        $this->assertCount(1, $employee->fresh()->lifeCycles, 'no list sent, nothing touched');

        $this->save($employee, ['life_cycle' => [
            ['from_date' => '', 'to_date' => '', 'designation_id' => '', 'remarks' => ''],
        ]])->assertSessionHasNoErrors();
        $this->assertCount(0, $employee->fresh()->lifeCycles, 'a list that is sent is what the employee has: a blank row is no stage');
    }

    public function test_a_new_employee_can_be_added_with_stages(): void
    {
        $this->actingAs($this->hrUser())->post(route('employees.store'), $this->payload([
            'employee_code' => 'E9', 'full_name' => 'New Person',
            'life_cycle' => [['from_date' => '2020-03-01', 'to_date' => '2021-03-01', 'designation_id' => $this->executive->id, 'ended_by' => 'promotion']],
        ]))->assertSessionHasNoErrors();

        $this->assertCount(1, Employee::firstWhere('employee_code', 'E9')->lifeCycles);
    }

    // ----- what the form refuses -------------------------------------------------------------------

    public function test_a_stage_needs_both_dates_and_they_must_be_in_order(): void
    {
        $employee = $this->employee();

        $this->save($employee, ['life_cycle' => [['designation_id' => $this->executive->id]]])
            ->assertSessionHasErrors(['life_cycle.0.from_date', 'life_cycle.0.to_date']);
        $this->save($employee, ['life_cycle' => [['from_date' => '2022-05-01', 'to_date' => '2022-01-01']]])
            ->assertSessionHasErrors('life_cycle.0.to_date');
        $this->save($employee, ['life_cycle' => [['from_date' => '2022-05-01', 'to_date' => 'not a date']]])
            ->assertSessionHasErrors('life_cycle.0.to_date');

        $this->assertCount(0, $employee->fresh()->lifeCycles);
    }

    public function test_a_stage_that_ended_cannot_be_in_the_future_or_start_before_joining(): void
    {
        $employee = $this->employee();

        // The stage the employee is in now is made from their post; a finished one has ended.
        $this->save($employee, ['life_cycle' => [['from_date' => '2022-01-01', 'to_date' => now()->addDay()->toDateString()]]])
            ->assertSessionHasErrors('life_cycle.0.to_date');
        // Joined 1 March 2020.
        $this->save($employee, ['life_cycle' => [['from_date' => '2020-02-29', 'to_date' => '2021-01-01']]])
            ->assertSessionHasErrors('life_cycle.0.from_date');
        $this->save($employee, ['life_cycle' => [['from_date' => '2020-03-01', 'to_date' => '2021-01-01']]])
            ->assertSessionHasNoErrors();
    }

    public function test_stages_cannot_overlap(): void
    {
        $employee = $this->employee();

        $overlapping = [
            ['from_date' => '2020-03-01', 'to_date' => '2022-02-28'],
            ['from_date' => '2021-06-01', 'to_date' => '2023-01-01'],
        ];
        $this->save($employee, ['life_cycle' => $overlapping])->assertSessionHasErrors('life_cycle.1.from_date');

        // Entered newest first it is the same problem, found on the later one.
        $this->save($employee, ['life_cycle' => array_reverse($overlapping)])->assertSessionHasErrors('life_cycle.0.from_date');

        // Starting on the day the one before ended is still the same day: one post at a time.
        $this->save($employee, ['life_cycle' => [
            ['from_date' => '2020-03-01', 'to_date' => '2022-02-28'],
            ['from_date' => '2022-02-28', 'to_date' => '2023-01-01'],
        ]])->assertSessionHasErrors('life_cycle.1.from_date');

        // The next day is fine.
        $this->save($employee, ['life_cycle' => [
            ['from_date' => '2020-03-01', 'to_date' => '2022-02-28'],
            ['from_date' => '2022-03-01', 'to_date' => '2023-01-01'],
        ]])->assertSessionHasNoErrors();
        $this->assertCount(2, $employee->fresh()->lifeCycles);
    }

    public function test_a_section_must_be_one_of_the_stages_own_department(): void
    {
        $employee = $this->employee();
        $merchSection = Section::create(['code' => '701', 'name' => 'Sampling', 'department_id' => $this->merch->id]);
        $row = ['from_date' => '2020-03-01', 'to_date' => '2021-01-01', 'section_id' => $merchSection->id];

        $this->save($employee, ['life_cycle' => [$row + ['department_id' => $this->hr->id]]])->assertSessionHasErrors('life_cycle.0.section_id');
        $this->save($employee, ['life_cycle' => [$row + ['department_id' => $this->merch->id]]])->assertSessionHasNoErrors();
    }

    public function test_the_posts_must_be_listed_records_and_how_it_ended_one_of_the_choices(): void
    {
        $employee = $this->employee();
        $row = ['from_date' => '2020-03-01', 'to_date' => '2021-01-01'];

        $this->save($employee, ['life_cycle' => [$row + ['designation_id' => 99999]]])->assertSessionHasErrors('life_cycle.0.designation_id');
        $this->save($employee, ['life_cycle' => [$row + ['department_id' => 99999]]])->assertSessionHasErrors('life_cycle.0.department_id');
        $this->save($employee, ['life_cycle' => [$row + ['grade_id' => 99999]]])->assertSessionHasErrors('life_cycle.0.grade_id');
        $this->save($employee, ['life_cycle' => [$row + ['ended_by' => 'fired']]])->assertSessionHasErrors('life_cycle.0.ended_by');
        $this->save($employee, ['life_cycle' => [$row + ['remarks' => str_repeat('x', 256)]]])->assertSessionHasErrors('life_cycle.0.remarks');
    }

    public function test_a_trashed_post_is_refused_for_a_new_stage_but_a_stage_keeps_the_one_it_has(): void
    {
        $employee = $this->employee();
        $stage = $this->stage($employee);
        $this->executive->delete();

        $kept = ['id' => $stage->id, 'from_date' => '2020-03-01', 'to_date' => '2022-02-28', 'designation_id' => $this->executive->id, 'remarks' => 'Edited'];

        // The stage that already has the trashed designation can be saved with it.
        $this->save($employee, ['life_cycle' => [$kept]])->assertSessionHasNoErrors();
        $this->assertSame('Edited', $stage->fresh()->remarks);

        // But no new stage can be given a trashed one.
        $this->save($employee, ['life_cycle' => [$kept, ['from_date' => '2022-03-01', 'to_date' => '2023-01-01', 'designation_id' => $this->executive->id]]])
            ->assertSessionHasErrors('life_cycle.1.designation_id');
    }

    public function test_a_stage_of_another_employee_cannot_be_taken(): void
    {
        $employee = $this->employee();
        $other = $this->employee('E2');
        $theirs = $this->stage($other, ['remarks' => 'Theirs']);

        $this->save($employee, ['life_cycle' => [['id' => $theirs->id, 'from_date' => '2020-03-01', 'to_date' => '2021-01-01', 'remarks' => 'Mine now']]])
            ->assertSessionHasErrors('life_cycle.0.id');

        $this->assertSame('Theirs', $theirs->fresh()->remarks);
        $this->assertSame($other->id, $theirs->fresh()->employee_id);
    }

    public function test_the_form_that_may_not_edit_cannot_save_stages(): void
    {
        $employee = $this->employee();

        $this->save($employee, ['life_cycle' => [['from_date' => '2020-03-01', 'to_date' => '2021-01-01']]], $this->userWith('view employees'))
            ->assertForbidden();

        $this->assertCount(0, $employee->fresh()->lifeCycles);
    }

    public function test_stages_go_with_the_employee_when_the_employee_is_deleted_for_good(): void
    {
        $employee = $this->employee();
        $this->stage($employee);

        $employee->forceDelete();

        $this->assertSame(0, EmployeeLifeCycle::count());
    }
}
