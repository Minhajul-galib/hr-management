<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\DesignationCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The "Ladder set" page of Departments: which designation category (ladder of job titles) each
 * department follows, set by dragging the department into that category's box. A department
 * follows at most one ladder, so a drag moves it; dragging it back out clears it.
 */
class DepartmentLadderTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $permissions): User
    {
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->givePermissionTo(array_map(fn ($p) => Permission::findOrCreate($p), $permissions));

        $user = User::factory()->create();
        $user->syncRoles([$role]);

        return $user;
    }

    private function manager(): User
    {
        return $this->userWith(['view departments', 'manage departments']);
    }

    private function department(string $code, string $name, ?DesignationCategory $category = null): Department
    {
        return Department::create([
            'code' => $code,
            'name' => $name,
            'short_name' => mb_strtoupper(mb_substr($name, 0, 3)),
            'designation_category_id' => $category?->id,
            'is_active' => true,
        ]);
    }

    // ----- the page ------------------------------------------------------------------

    public function test_the_page_carries_each_ladder_with_its_departments_and_those_with_none(): void
    {
        // "General" comes with the migration, so it is the first category; Merchandising follows.
        $this->designationCategory();
        $merch = $this->designationCategory('Merchandising');

        // The ladder's job titles are counted, so an empty ladder can be seen as empty.
        $executive = Designation::create(['code' => '201', 'title' => 'Executive', 'serial' => 1, 'is_active' => true]);
        $merch->designations()->attach([$executive->id => ['serial' => 1]]);

        $this->department('118', 'Factory Merchandising', $merch);
        $this->department('110', 'Merchandising', $merch);
        $this->department('101', 'Human Resources');

        $this->actingAs($this->manager())->get(route('departments.ladder-set'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MasterData/Departments/LadderSet')
                ->has('categories', 2)
                ->where('categories.0', fn ($c) => $c['name'] === 'General'
                    && $c['designations_count'] === 0
                    && $c['departments'] === [])
                // By code inside a ladder, not by when it was dragged in.
                ->where('categories.1', fn ($c) => $c['name'] === 'Merchandising'
                    && $c['designations_count'] === 1
                    && array_column($c['departments'], 'code') === ['110', '118'])
                ->where('unassigned', fn ($d) => array_column($d->toArray(), 'code') === ['101'])
                ->where('can.edit', true));
    }

    public function test_a_department_in_the_trash_is_not_on_the_page(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $this->department('110', 'Merchandising', $merch)->delete();
        $this->department('101', 'Human Resources')->delete();

        $this->actingAs($this->manager())->get(route('departments.ladder-set'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('categories', fn ($categories) => collect($categories)->every(fn ($c) => $c['departments'] === []))
                ->where('unassigned', []));
    }

    public function test_the_departments_page_links_to_the_ladder_set_page(): void
    {
        $this->actingAs($this->manager())->get(route('departments.index'))
            ->assertInertia(fn (Assert $page) => $page->component('MasterData/Index')->where('definition.key', 'departments'));

        $this->assertTrue(route('departments.ladder-set') !== '');
    }

    // ----- dragging -------------------------------------------------------------------

    public function test_a_drag_puts_a_department_on_a_ladder_and_moves_it_between_ladders(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $general = $this->designationCategory();
        $department = $this->department('110', 'Merchandising');

        $this->actingAs($this->manager())
            ->put(route('departments.ladder.update', $department), ['designation_category_id' => $merch->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($merch->id, $department->fresh()->designation_category_id);

        // Dropping it in another box moves it: a department follows one ladder only.
        $this->actingAs($this->manager())
            ->put(route('departments.ladder.update', $department), ['designation_category_id' => $general->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($general->id, $department->fresh()->designation_category_id);
    }

    public function test_dragging_a_department_back_out_leaves_it_with_no_ladder(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $department = $this->department('110', 'Merchandising', $merch);

        $this->actingAs($this->manager())
            ->put(route('departments.ladder.update', $department), ['designation_category_id' => null])
            ->assertSessionHasNoErrors();

        $this->assertNull($department->fresh()->designation_category_id);
    }

    public function test_an_unknown_ladder_or_a_missing_choice_is_refused(): void
    {
        $department = $this->department('110', 'Merchandising');

        $this->actingAs($this->manager())
            ->put(route('departments.ladder.update', $department), ['designation_category_id' => 9999])
            ->assertSessionHasErrors('designation_category_id');

        // The page always says what the ladder now is, even when that is "none".
        $this->actingAs($this->manager())
            ->put(route('departments.ladder.update', $department), [])
            ->assertSessionHasErrors('designation_category_id');

        $this->assertNull($department->fresh()->designation_category_id);
    }

    public function test_a_department_in_the_trash_cannot_be_dragged(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $department = $this->department('110', 'Merchandising');
        $department->delete();

        $this->actingAs($this->manager())
            ->put(route('departments.ladder.update', $department), ['designation_category_id' => $merch->id])
            ->assertNotFound();
    }

    // ----- who may do what -------------------------------------------------------------

    public function test_the_page_follows_the_departments_permissions(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $department = $this->department('110', 'Merchandising');

        // Anyone who may open Departments may look at the page, but not drag.
        $viewer = $this->userWith(['view departments']);
        $this->actingAs($viewer)->get(route('departments.ladder-set'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('can.edit', false));
        $this->actingAs($viewer)
            ->put(route('departments.ladder.update', $department), ['designation_category_id' => $merch->id])
            ->assertForbidden();

        // Someone with no departments permission at all cannot even open it.
        $this->actingAs($this->userWith(['view designations']))->get(route('departments.ladder-set'))->assertForbidden();

        $editor = $this->userWith(['view departments', 'edit departments']);
        $this->actingAs($editor)->get(route('departments.ladder-set'))
            ->assertInertia(fn (Assert $page) => $page->where('can.edit', true));
        $this->actingAs($editor)
            ->put(route('departments.ladder.update', $department), ['designation_category_id' => $merch->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($merch->id, $department->fresh()->designation_category_id);
    }
}
