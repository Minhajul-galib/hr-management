<?php

namespace Tests\Feature;

use App\Models\CostCenter;
use App\Models\Department;
use App\Models\EmployeeCategory;
use App\Models\EmploymentType;
use App\Models\Section;
use App\Models\User;
use App\Support\MasterData\MasterDataRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The lists the Employee Personal File points to: sections, cost centers, employee categories and
 * employment types. The generic master tests (access, trash, import samples, code format) already
 * cover them; this file covers what is specific to them.
 */
class EmployeeMastersTest extends TestCase
{
    use RefreshDatabase;

    private function manager(string $permission): User
    {
        $role = Role::create(['name' => 'Role '.uniqid()]);
        $role->givePermissionTo([Permission::findOrCreate("view {$permission}"), Permission::findOrCreate("manage {$permission}")]);

        $user = User::factory()->create();
        $user->syncRoles([$role]);

        return $user;
    }

    private function department(string $code = '101', string $name = 'Human Resources'): Department
    {
        return Department::create(['code' => $code, 'name' => $name, 'short_name' => 'D'.$code, 'is_active' => true]);
    }

    private function section(Department $department, string $code, string $name): Section
    {
        return Section::create(['code' => $code, 'name' => $name, 'department_id' => $department->id, 'is_active' => true]);
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('upload.csv', $body);
    }

    // ----- they exist and the Editor can run them -------------------------------------

    public function test_the_four_masters_are_in_the_registry_with_excel_import(): void
    {
        foreach (['sections', 'cost-centers', 'employee-categories', 'employment-types'] as $key) {
            $definition = MasterDataRegistry::find($key);
            $this->assertNotNull($definition, "{$key} is not a master");
            $this->assertArrayHasKey('import', $definition, "{$key} has no Excel import");
        }
    }

    public function test_the_editor_was_given_every_permission_of_the_four_masters(): void
    {
        // The migration does this for installs that never re-run the seeder (which covers fresh ones).
        $editor = Role::findByName('Editor');

        foreach (['sections', 'cost centers', 'employee categories', 'employment types'] as $master) {
            foreach (['view', 'create', 'edit', 'delete', 'import', 'export', 'manage'] as $action) {
                $this->assertTrue($editor->hasPermissionTo("{$action} {$master}"), "Editor lacks {$action} {$master}");
            }
        }
    }

    public function test_the_role_matrix_offers_the_four_masters_after_document_types(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'Super System Admin']));

        $this->actingAs($admin)->get(route('roles.index'))->assertOk()
            ->assertInertia(function ($page) {
                $labels = array_column($page->toArray()['props']['masterData'], 'label');
                $at = array_search('Document Types', $labels, true);

                $this->assertSame(['Sections', 'Cost Centers', 'Employee Categories', 'Employment Types', 'Holidays'], array_slice($labels, $at + 1));
            });
    }

    // ----- sections ---------------------------------------------------------------------

    public function test_a_section_belongs_to_a_department_and_needs_one(): void
    {
        $user = $this->manager('sections');

        $this->actingAs($user)->post(route('sections.store'), ['code' => '701', 'name' => 'HR Operations', 'is_active' => true])
            ->assertSessionHasErrors('department_id');

        $department = $this->department();
        $this->actingAs($user)->post(route('sections.store'), ['code' => '701', 'name' => 'HR Operations', 'department_id' => $department->id, 'is_active' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame($department->id, Section::firstWhere('code', '701')->department_id);
    }

    public function test_a_section_cannot_be_put_in_a_department_that_is_in_the_trash(): void
    {
        $department = $this->department();
        $department->delete();

        $this->actingAs($this->manager('sections'))
            ->post(route('sections.store'), ['code' => '701', 'name' => 'HR Operations', 'department_id' => $department->id, 'is_active' => true])
            ->assertSessionHasErrors('department_id');
    }

    public function test_a_section_name_is_unique_within_its_department_only(): void
    {
        $user = $this->manager('sections');
        $hr = $this->department('101', 'Human Resources');
        $merch = $this->department('102', 'Merchandising');
        $this->section($hr, '701', 'Stores');

        // Same name, same department, whatever the case: refused.
        $this->actingAs($user)->post(route('sections.store'), ['code' => '702', 'name' => 'STORES', 'department_id' => $hr->id, 'is_active' => true])
            ->assertSessionHasErrors('name');

        // Same name in another department: fine.
        $this->actingAs($user)->post(route('sections.store'), ['code' => '703', 'name' => 'Stores', 'department_id' => $merch->id, 'is_active' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, Section::where('name', 'Stores')->count());
    }

    public function test_a_section_in_the_trash_still_holds_its_name_in_its_department(): void
    {
        $user = $this->manager('sections');
        $hr = $this->department();
        $this->section($hr, '701', 'Stores')->delete();

        $this->actingAs($user)->post(route('sections.store'), ['code' => '702', 'name' => 'Stores', 'department_id' => $hr->id, 'is_active' => true])
            ->assertSessionHasErrors(['name' => 'A section with this name is in the Trash for this department. Restore it, or delete it permanently, first.']);
    }

    public function test_a_section_keeps_its_own_name_when_it_is_edited(): void
    {
        $user = $this->manager('sections');
        $hr = $this->department();
        $section = $this->section($hr, '701', 'Stores');

        $this->actingAs($user)->put(route('sections.update', $section), ['code' => '701', 'name' => 'Stores', 'department_id' => $hr->id, 'is_active' => false])
            ->assertSessionHasNoErrors();

        $this->assertFalse($section->fresh()->is_active);
    }

    public function test_a_department_with_sections_cannot_be_trashed(): void
    {
        $hr = $this->department();
        $this->section($hr, '701', 'Stores');

        $this->actingAs($this->manager('departments'))
            ->delete(route('departments.destroy', $hr))
            ->assertSessionHas('error', fn ($message) => str_contains($message, '1 section(s) belong to it'));

        $this->assertNotSoftDeleted($hr);
    }

    public function test_sections_are_imported_by_department_code(): void
    {
        $hr = $this->department('101', 'Human Resources');
        $user = $this->manager('sections');

        $this->actingAs($user)
            ->post(route('sections.import'), ['file' => $this->csv("Code,Section Name,Department Code,Active\n801,Payroll,101,Yes\n802,Welfare,101,Yes\n")])
            ->assertSessionHas('import_result', fn ($r) => $r['created_count'] === 2 && $r['error_count'] === 0);

        $this->assertSame([$hr->id, $hr->id], Section::orderBy('code')->pluck('department_id')->all());
    }

    public function test_an_unknown_department_code_is_explained_in_the_review(): void
    {
        $this->department('101', 'Human Resources');

        $response = $this->actingAs($this->manager('sections'))
            ->postJson(route('sections.import.preview'), ['file' => $this->csv("Code,Section Name,Department Code,Active\n801,Payroll,999,Yes\n")])
            ->assertOk();

        $row = collect($response->json('rows'))->firstWhere('row', 2);
        $this->assertNotSame('new', $row['status']);
        $this->assertArrayHasKey('department_id', $row['errors']);
    }

    public function test_the_same_section_name_twice_in_one_department_in_one_file_is_flagged(): void
    {
        $this->department('101', 'Human Resources');

        $response = $this->actingAs($this->manager('sections'))
            ->postJson(route('sections.import.preview'), ['file' => $this->csv("Code,Section Name,Department Code,Active\n801,Payroll,101,Yes\n802,payroll,101,Yes\n")])
            ->assertOk();

        $statuses = collect($response->json('rows'))->pluck('status')->all();
        $this->assertContains('new', $statuses);
        $this->assertNotSame(['new', 'new'], $statuses);
    }

    public function test_sections_page_lists_the_departments_to_choose_from(): void
    {
        $this->department('101', 'Human Resources');

        $this->actingAs($this->manager('sections'))->get(route('sections.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('definition.key', 'sections')
                ->where('definition.filters', ['department_id'])
                ->has('lookups.department_id', 1)
                ->where('lookups.department_id.0.label', '101 - Human Resources'));
    }

    // ----- cost centers, employee categories, employment types ----------------------------

    public function test_the_three_simple_lists_need_a_code_and_a_name_and_refuse_a_repeated_name(): void
    {
        foreach ([
            ['cost-centers', 'cost centers', CostCenter::class],
            ['employee-categories', 'employee categories', EmployeeCategory::class],
            ['employment-types', 'employment types', EmploymentType::class],
        ] as [$key, $permission, $model]) {
            $user = $this->manager($permission);

            $this->actingAs($user)->post(route("{$key}.store"), ['is_active' => true])->assertSessionHasErrors(['code', 'name']);

            $this->actingAs($user)->post(route("{$key}.store"), ['code' => '501', 'name' => 'Alpha', 'is_active' => true])->assertSessionHasNoErrors();
            $this->actingAs($user)->post(route("{$key}.store"), ['code' => '502', 'name' => 'ALPHA', 'is_active' => true])->assertSessionHasErrors('name');
            $this->actingAs($user)->post(route("{$key}.store"), ['code' => '501', 'name' => 'Beta', 'is_active' => true])->assertSessionHasErrors('code');

            $this->assertSame(1, $model::count(), "{$key}: only the first record should exist");
        }
    }

    public function test_employee_categories_are_not_designation_categories(): void
    {
        $this->actingAs($this->manager('employee categories'))
            ->post(route('employee-categories.store'), ['code' => '901', 'name' => 'Officer', 'is_active' => true])
            ->assertSessionHasNoErrors();

        // A designation category of the same name is a different record in a different list.
        $this->designationCategory('Officer');

        $this->assertSame(1, EmployeeCategory::count());
        $this->assertSame(1, \App\Models\DesignationCategory::where('name', 'Officer')->count());
    }
}
