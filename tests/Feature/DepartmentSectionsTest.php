<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Sections belong to departments, so the Departments page manages them too: each department opens to show its
 * sections, which are added, changed and removed from there under the Sections permissions. A save made from the
 * Departments page comes back to it (`?return=departments`) instead of going to the Sections screen.
 */
class DepartmentSectionsTest extends TestCase
{
    use RefreshDatabase;

    private Department $hr;

    private Department $merch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hr = Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR']);
        $this->merch = Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER']);
    }

    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->givePermissionTo(array_map(fn ($p) => Permission::findOrCreate($p), $permissions));
        $user = User::factory()->create();
        $user->syncRoles([$role]);

        return $user;
    }

    private function manager(): User
    {
        return $this->userWith('view departments', 'manage departments', 'manage sections');
    }

    private function section(Department $department, string $code, string $name, bool $active = true): Section
    {
        return Section::create(['code' => $code, 'name' => $name, 'department_id' => $department->id, 'is_active' => $active]);
    }

    // ----- the Departments page carries the sections --------------------------------------------------

    public function test_each_department_carries_its_own_sections_in_code_order(): void
    {
        // Saved out of order on purpose; "1001" comes after "702" as a number does, not as text.
        $this->section($this->hr, '1001', 'Payroll');
        $this->section($this->hr, '702', 'Recruitment');
        $this->section($this->hr, '701', 'HR Operations', false);
        $this->section($this->merch, '801', 'Sampling');
        $this->section($this->hr, '999', 'Closed Desk')->delete();

        $this->actingAs($this->manager())->get(route('departments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MasterData/Index')
                ->where('records.0.name', 'Human Resources')
                ->where('records.0.sections', fn ($sections) => collect($sections)->pluck('code')->all() === ['701', '702', '1001'])
                ->where('records.0.sections.0', ['id' => Section::firstWhere('code', '701')->id, 'code' => '701', 'name' => 'HR Operations', 'is_active' => false])
                // Another department's sections stay with it, and a section in the Trash is not listed.
                ->where('records.1.sections', fn ($sections) => collect($sections)->pluck('code')->all() === ['801'])
                ->where('definition.columns', fn ($columns) => collect($columns)->contains(fn ($c) => $c['key'] === 'sections' && $c['type'] === 'count' && $c['child'] === true)));
    }

    public function test_the_page_says_what_the_person_may_do_with_sections(): void
    {
        $this->actingAs($this->manager())->get(route('departments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('children.key', 'sections')
                ->where('children.singular', 'Section')
                ->where('children.can', ['open' => true, 'create' => true, 'edit' => true, 'delete' => true])
                ->where('children.fields', fn ($f) => collect($f)->pluck('key')->all() === ['code', 'name']));

        // Seeing sections is not changing them.
        $this->actingAs($this->userWith('view departments', 'view sections'))->get(route('departments.index'))
            ->assertInertia(fn (Assert $page) => $page->where('children.can', ['open' => true, 'create' => false, 'edit' => false, 'delete' => false]));

        $this->actingAs($this->userWith('view departments', 'view sections', 'create sections', 'edit sections'))->get(route('departments.index'))
            ->assertInertia(fn (Assert $page) => $page->where('children.can', ['open' => true, 'create' => true, 'edit' => true, 'delete' => false]));
    }

    public function test_a_role_that_may_not_open_sections_is_sent_none_of_their_names(): void
    {
        $this->section($this->hr, '701', 'HR Operations');

        $this->actingAs($this->userWith('view departments'))->get(route('departments.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('children.can.open', false)
                ->where('records.0.sections', []));
    }

    public function test_the_other_masters_are_not_nested(): void
    {
        $this->actingAs($this->userWith('view designations', 'manage designations'))->get(route('designations.index'))
            ->assertInertia(fn (Assert $page) => $page->where('children', null));
        $this->actingAs($this->userWith('view sections', 'manage sections'))->get(route('sections.index'))
            ->assertInertia(fn (Assert $page) => $page->where('children', null));
    }

    // ----- a save made from the Departments page comes back to it ---------------------------------------

    public function test_a_section_added_from_the_departments_page_returns_to_it(): void
    {
        $this->actingAs($this->manager())
            ->post(route('sections.store', ['return' => 'departments', 'search' => 'human', 'per_page' => 50]), [
                'code' => '701', 'name' => 'HR Operations', 'department_id' => $this->hr->id, 'is_active' => true,
            ])
            // Back on the department list, at the place the person was (search and page size kept).
            ->assertRedirect(route('departments.index', ['search' => 'human', 'per_page' => 50]))
            ->assertSessionHas('success', 'Section created successfully.');

        $this->assertSame($this->hr->id, Section::firstWhere('code', '701')->department_id);
    }

    public function test_a_section_changed_or_removed_from_the_departments_page_returns_to_it(): void
    {
        $section = $this->section($this->hr, '701', 'HR Operations');
        $manager = $this->manager();

        $this->actingAs($manager)
            ->put(route('sections.update', ['id' => $section->id, 'return' => 'departments']), [
                'code' => '701', 'name' => 'People Operations', 'department_id' => $this->hr->id, 'is_active' => false,
            ])
            ->assertRedirect(route('departments.index'))
            ->assertSessionHas('success', 'Section updated successfully.');
        $this->assertSame(['People Operations', false], [$section->fresh()->name, $section->fresh()->is_active]);

        $this->actingAs($manager)
            ->delete(route('sections.destroy', ['id' => $section->id, 'return' => 'departments']))
            ->assertRedirect(route('departments.index'))
            ->assertSessionHas('success', 'Section moved to Trash.');
        $this->assertSoftDeleted('sections', ['id' => $section->id]);
    }

    public function test_without_return_a_section_still_goes_back_to_its_own_page(): void
    {
        $manager = $this->manager();

        $this->actingAs($manager)->post(route('sections.store'), ['code' => '701', 'name' => 'HR Operations', 'department_id' => $this->hr->id, 'is_active' => true])
            ->assertRedirect(route('sections.index'));

        // Only the section's own host counts: anything else in `return` is ignored.
        $this->actingAs($manager)->post(route('sections.store', ['return' => 'grades']), ['code' => '702', 'name' => 'Recruitment', 'department_id' => $this->hr->id, 'is_active' => true])
            ->assertRedirect(route('sections.index'));
        $this->actingAs($manager)->post(route('sections.store', ['return' => 'https://evil.example']), ['code' => '703', 'name' => 'Payroll', 'department_id' => $this->hr->id, 'is_active' => true])
            ->assertRedirect(route('sections.index'));

        // And a master that is not hosted by anything never moves.
        $this->actingAs($manager)->post(route('departments.store', ['return' => 'sections']), ['code' => '103', 'name' => 'Finance', 'short_name' => 'FIN', 'is_active' => true])
            ->assertRedirect(route('departments.index'));

        $this->assertSame(3, Section::count());
    }

    public function test_the_departments_page_cannot_be_used_to_skip_the_sections_permissions(): void
    {
        $section = $this->section($this->hr, '701', 'HR Operations');
        $payload = ['code' => '702', 'name' => 'Recruitment', 'department_id' => $this->hr->id, 'is_active' => true];

        // Managing departments is not managing sections.
        $departmentsOnly = $this->userWith('view departments', 'manage departments');
        $this->actingAs($departmentsOnly)->post(route('sections.store', ['return' => 'departments']), $payload)->assertForbidden();
        $this->actingAs($departmentsOnly)->put(route('sections.update', ['id' => $section->id, 'return' => 'departments']), $payload)->assertForbidden();
        $this->actingAs($departmentsOnly)->delete(route('sections.destroy', ['id' => $section->id, 'return' => 'departments']))->assertForbidden();

        // And a section viewer cannot change one.
        $viewer = $this->userWith('view departments', 'view sections');
        $this->actingAs($viewer)->post(route('sections.store', ['return' => 'departments']), $payload)->assertForbidden();

        $this->assertSame(1, Section::count());
        $this->assertSame('HR Operations', $section->fresh()->name);
    }

    public function test_the_sections_rules_still_apply_when_saving_from_the_departments_page(): void
    {
        $this->section($this->hr, '701', 'HR Operations');
        $manager = $this->manager();
        $post = fn (array $data) => $this->actingAs($manager)->post(route('sections.store', ['return' => 'departments']), $data + ['department_id' => $this->hr->id, 'is_active' => true]);

        $post(['code' => '701', 'name' => 'Something Else'])->assertSessionHasErrors('code');
        $post(['code' => '702', 'name' => 'hr operations'])->assertSessionHasErrors('name');
        $post(['code' => 'no-number', 'name' => 'Payroll'])->assertSessionHasErrors('code');
        $post(['code' => '703', 'name' => ''])->assertSessionHasErrors('name');
        $post(['code' => '704', 'name' => 'Payroll', 'department_id' => 99999])->assertSessionHasErrors('department_id');

        // The same name in ANOTHER department is fine: a section name is unique within its department.
        $post(['code' => '801', 'name' => 'HR Operations', 'department_id' => $this->merch->id])->assertSessionHasNoErrors();

        $this->assertSame(2, Section::count());
    }

    public function test_a_department_that_has_sections_still_cannot_be_trashed(): void
    {
        $this->section($this->hr, '701', 'HR Operations');

        $this->actingAs($this->manager())->delete(route('departments.destroy', $this->hr->id))
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 section(s) belong to it'));

        $this->assertNull($this->hr->fresh()->deleted_at);
    }
}
