<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Designation;
use App\Models\DesignationCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Designations are one master list. The Categories set page arranges them into categories
 * (Merchandising, Machine Operators, General, ...) by drag and drop: a category holds the
 * designations dragged into it, in that order, and the same designation may be in several
 * categories. A department follows one category, which is how an employee's category is known.
 */
class DesignationCategoryTest extends TestCase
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
        return $this->userWith(['view designations', 'manage designations']);
    }

    private function designation(string $code, string $title, int $serial = 0, bool $active = true): Designation
    {
        return Designation::create(['code' => $code, 'title' => $title, 'serial' => $serial, 'is_active' => $active]);
    }

    /** What a category holds now, in order. @return list<string> */
    private function holds(DesignationCategory $category): array
    {
        return $category->fresh()->designations()->pluck('code')->all();
    }

    // ----- the pages ---------------------------------------------------------------

    public function test_the_page_carries_the_categories_with_what_they_hold_and_the_master_list(): void
    {
        $general = $this->designationCategory();
        $merch = $this->designationCategory('Merchandising');
        $this->designationCategory('Machine Operators');

        $executive = $this->designation('201', 'Executive', 1);
        $senior = $this->designation('302', 'Senior Merchandiser', 2);

        // Executive is in both ladders; Senior Merchandiser is first in Merchandising.
        $general->designations()->attach([$executive->id => ['serial' => 1]]);
        $merch->designations()->attach([$senior->id => ['serial' => 1], $executive->id => ['serial' => 2]]);

        $this->actingAs($this->manager())->get(route('designations.category-set'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MasterData/Designations/CategorySet')
                ->has('categories', 3)
                ->where('categories.0', fn ($c) => $c['name'] === 'General' && array_column($c['designations'], 'code') === ['201'])
                // In the order they were dragged into it, not the master list's order.
                ->where('categories.1', fn ($c) => $c['name'] === 'Merchandising' && array_column($c['designations'], 'code') === ['302', '201'])
                ->where('categories.2', fn ($c) => $c['name'] === 'Machine Operators' && $c['designations'] === [])
                // The whole master list is there to drag from, in its own serial order.
                ->where('designations', fn ($d) => array_column($d->toArray(), 'code') === ['201', '302'])
                ->where('can.edit', true));
    }

    public function test_the_designations_page_has_no_category_of_its_own(): void
    {
        $this->designation('201', 'Executive', 1);

        $this->actingAs($this->manager())->get(route('designations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MasterData/Index')
                ->missing('designationCategories')
                // No Category column, and no category to pick in the form.
                ->where('definition.columns', fn ($columns) => array_column($columns->toArray(), 'key') === ['serial', 'code', 'title', 'is_active'])
                ->where('definition.fields', fn ($fields) => array_column($fields->toArray(), 'key') === ['code', 'title', 'serial', 'is_active'])
                ->where('definition.filters', []));
    }

    public function test_a_designation_is_saved_without_a_category(): void
    {
        $this->actingAs($this->manager())
            ->post(route('designations.store'), ['code' => '201', 'title' => 'Executive', 'serial' => 1, 'is_active' => true])
            ->assertRedirect(route('designations.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Designation::firstWhere('code', '201')->categories()->count());
    }

    // ----- arranging by drag and drop ------------------------------------------------

    public function test_a_drag_sets_what_a_category_holds_and_in_what_order(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $one = $this->designation('301', 'Merchandiser', 1);
        $two = $this->designation('302', 'Senior Merchandiser', 2);
        $three = $this->designation('303', 'Asst. Merchandiser', 3);

        $user = $this->manager();

        // Dropped in: senior first, then the other two.
        $this->actingAs($user)->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $merch), ['designation_ids' => [$two->id, $one->id, $three->id]])
            ->assertRedirect(route('designations.category-set'))
            ->assertSessionHasNoErrors();
        $this->assertSame(['302', '301', '303'], $this->holds($merch));

        // Dragged up and down, and one taken out: the serials follow the new order.
        $this->actingAs($user)->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $merch), ['designation_ids' => [$one->id, $two->id]]);
        $this->assertSame(['301', '302'], $this->holds($merch));
        $this->assertSame(
            [1, 2],
            $merch->fresh()->designations->map(fn (Designation $d) => $d->pivot->serial)->all(),
        );

        // Emptied.
        $this->actingAs($user)->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $merch), ['designation_ids' => []]);
        $this->assertSame([], $this->holds($merch));
    }

    public function test_one_designation_can_sit_in_several_categories_each_with_its_own_place(): void
    {
        $general = $this->designationCategory();
        $merch = $this->designationCategory('Merchandising');
        $executive = $this->designation('201', 'Executive', 1);
        $other = $this->designation('301', 'Merchandiser', 2);

        $user = $this->manager();
        $this->actingAs($user)->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $general), ['designation_ids' => [$executive->id]]);
        $this->actingAs($user)->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $merch), ['designation_ids' => [$other->id, $executive->id]]);

        $this->assertSame(['General', 'Merchandising'], $executive->fresh()->categories->pluck('name')->all());
        // First in one ladder, second in the other.
        $this->assertSame([1, 2], $executive->fresh()->categories->map(fn ($c) => $c->pivot->serial)->all());
    }

    public function test_a_category_refuses_an_unknown_or_repeated_designation(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $one = $this->designation('301', 'Merchandiser', 1);
        $user = $this->manager();

        $this->actingAs($user)->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $merch), ['designation_ids' => [9999]])
            ->assertSessionHasErrors('designation_ids.0');

        $this->actingAs($user)->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $merch), ['designation_ids' => [$one->id, $one->id]])
            ->assertSessionHasErrors('designation_ids.1');

        $this->assertSame([], $this->holds($merch));
    }

    public function test_a_designation_in_the_trash_cannot_be_dragged_into_a_category(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $gone = $this->designation('301', 'Merchandiser', 1);
        $gone->delete();

        $this->actingAs($this->manager())->from(route('designations.category-set'))
            ->put(route('designations.categories.arrange', $merch), ['designation_ids' => [$gone->id]])
            ->assertSessionHasErrors('designation_ids.0');
    }

    // ----- adding, renaming and deleting categories -------------------------------

    public function test_a_category_can_be_added_renamed_and_deleted(): void
    {
        $user = $this->manager();

        $this->actingAs($user)->post(route('designations.categories.store'), ['name' => '  Machine   Operators '])
            ->assertRedirect(route('designations.category-set'))
            ->assertSessionHas('success');
        $category = DesignationCategory::firstWhere('name', 'Machine Operators'); // spacing tidied
        $this->assertNotNull($category);

        $this->actingAs($user)->put(route('designations.categories.update', $category), ['name' => 'Machine Men'])
            ->assertRedirect(route('designations.category-set'));
        $this->assertSame('Machine Men', $category->fresh()->name);

        $this->actingAs($user)->delete(route('designations.categories.destroy', $category))
            ->assertRedirect(route('designations.category-set'))
            ->assertSessionHas('success');
        $this->assertNull(DesignationCategory::find($category->id));
    }

    public function test_category_names_must_be_filled_in_and_unique_ignoring_case(): void
    {
        $user = $this->manager();
        $merch = $this->designationCategory('Merchandising');
        $other = $this->designationCategory('Machine Operators');

        $this->actingAs($user)->post(route('designations.categories.store'), ['name' => ''])->assertSessionHasErrors('name');
        $this->actingAs($user)->post(route('designations.categories.store'), ['name' => ' MERCHANDISING '])->assertSessionHasErrors('name');
        $this->actingAs($user)->put(route('designations.categories.update', $other), ['name' => 'merchandising'])->assertSessionHasErrors('name');
        // Saving a category under its own name (or only changing its case) is fine.
        $this->actingAs($user)->put(route('designations.categories.update', $merch), ['name' => 'MERCHANDISING'])->assertSessionHasNoErrors();

        $this->assertSame('MERCHANDISING', $merch->fresh()->name);
    }

    public function test_deleting_a_category_only_unmakes_the_arrangement(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $designation = $this->designation('301', 'Merchandiser', 1);
        $merch->designations()->attach([$designation->id => ['serial' => 1]]);

        $this->actingAs($this->manager())->delete(route('designations.categories.destroy', $merch))
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'still in the master list'));

        $this->assertNull(DesignationCategory::find($merch->id));
        // The designation itself stays, now in no category.
        $this->assertSame(1, Designation::where('code', '301')->count());
        $this->assertDatabaseCount('designation_category_designation', 0);
    }

    public function test_a_category_a_department_follows_cannot_be_deleted(): void
    {
        $merch = $this->designationCategory('Merchandising');
        Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER', 'designation_category_id' => $merch->id]);

        $this->actingAs($this->manager())->delete(route('designations.categories.destroy', $merch))
            ->assertRedirect(route('designations.category-set'))
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 department(s) follow it'));

        $this->assertNotNull(DesignationCategory::find($merch->id));
    }

    // ----- a department follows one ladder -------------------------------------------

    public function test_a_department_can_be_given_a_designation_category_and_left_without_one(): void
    {
        $merch = $this->designationCategory('Merchandising');
        $user = $this->userWith(['view departments', 'manage departments']);

        $this->actingAs($user)->post(route('departments.store'), [
            'code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER', 'designation_category_id' => $merch->id, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame($merch->id, Department::firstWhere('code', '102')->designation_category_id);

        // It is optional: an empty choice means the department follows no ladder.
        $this->actingAs($user)->post(route('departments.store'), [
            'code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR', 'designation_category_id' => '', 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertNull(Department::firstWhere('code', '101')->designation_category_id);

        $this->actingAs($user)->post(route('departments.store'), [
            'code' => '103', 'name' => 'Cutting', 'short_name' => 'CUT', 'designation_category_id' => 9999, 'is_active' => true,
        ])->assertSessionHasErrors('designation_category_id');
    }

    public function test_the_department_import_takes_the_designation_category_by_name(): void
    {
        $merch = $this->designationCategory('Merchandising');

        $this->actingAs($this->userWith(['view departments', 'manage departments', 'import departments']))
            ->post(route('departments.import'), ['file' => UploadedFile::fake()->createWithContent(
                'departments.csv',
                "Code,Department Name,Short Name,Designation Category,Description,Status\n"
                ."102,Merchandising,MER,merchandising,,Yes\n"
                ."101,Human Resources,HR,,,Yes\n",
            )])
            ->assertSessionHas('import_result', fn ($r) => $r['created_count'] === 2 && $r['error_count'] === 0);

        $this->assertSame($merch->id, Department::firstWhere('code', '102')->designation_category_id);
        $this->assertNull(Department::firstWhere('code', '101')->designation_category_id);
    }

    // ----- who may do what ------------------------------------------------------------

    public function test_categories_follow_the_designations_permissions(): void
    {
        $category = $this->designationCategory('Merchandising');

        $viewer = $this->userWith(['view designations']);
        $this->actingAs($viewer)->post(route('designations.categories.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->put(route('designations.categories.update', $category), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->put(route('designations.categories.arrange', $category), ['designation_ids' => []])->assertForbidden();
        $this->actingAs($viewer)->delete(route('designations.categories.destroy', $category))->assertForbidden();

        $adder = $this->userWith(['view designations', 'create designations']);
        $this->actingAs($adder)->post(route('designations.categories.store'), ['name' => 'Staff'])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($adder)->put(route('designations.categories.update', $category), ['name' => 'X'])->assertForbidden();
        $this->actingAs($adder)->put(route('designations.categories.arrange', $category), ['designation_ids' => []])->assertForbidden();
        $this->actingAs($adder)->delete(route('designations.categories.destroy', $category))->assertForbidden();

        $this->assertDatabaseHas('designation_categories', ['name' => 'Staff']);
        $this->assertSame('Merchandising', $category->fresh()->name);
    }

    public function test_the_page_tells_what_the_person_may_do_with_categories(): void
    {
        $this->actingAs($this->userWith(['view designations', 'create designations']))->get(route('designations.category-set'))
            ->assertInertia(fn (Assert $page) => $page->where('can.create', true)->where('can.edit', false)->where('can.delete', false));
    }

    public function test_the_level_set_and_categories_set_pages_open_for_whoever_can_open_designations(): void
    {
        $pages = ['designations.level-set' => 'MasterData/Designations/LevelSet', 'designations.category-set' => 'MasterData/Designations/CategorySet'];
        $viewer = $this->userWith(['view designations']);
        $other = $this->userWith(['view departments']);

        foreach ($pages as $route => $component) {
            $this->actingAs($viewer)->get(route($route))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component));
            $this->actingAs($other)->get(route($route))->assertForbidden();
        }
    }

    // ----- registration ---------------------------------------------------------------

    public function test_the_registration_list_is_the_master_list_most_senior_first(): void
    {
        $this->designation('302', 'Senior Merchandiser', 2);
        $this->designation('201', 'Executive', 1);
        $this->designation('202', 'Retired', 3, active: false);

        $this->get('/register')->assertInertia(fn (Assert $page) => $page
            ->has('designations', 2)
            ->where('designations.0.title', 'Executive')
            ->where('designations.1.title', 'Senior Merchandiser'));
    }

    // ----- Excel ------------------------------------------------------------------------

    public function test_the_designation_import_has_no_category_column(): void
    {
        $this->actingAs($this->userWith(['view designations', 'manage designations', 'import designations']))
            ->post(route('designations.import'), ['file' => UploadedFile::fake()->createWithContent(
                'designations.csv',
                "Code,Title,Serial,Active\n301,Merchandiser,1,Yes\n201,Executive,2,Yes\n",
            )])
            ->assertSessionHas('import_result', fn ($r) => $r['created_count'] === 2 && $r['error_count'] === 0);

        $this->assertSame(0, Designation::firstWhere('code', '301')->categories()->count());
        $this->assertSame(1, Designation::firstWhere('code', '301')->serial);
    }
}
