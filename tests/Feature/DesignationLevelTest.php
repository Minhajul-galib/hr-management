<?php

namespace Tests\Feature;

use App\Models\Designation;
use App\Models\DesignationLevel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The "Level set" page of Designations: the company's levels (1st, 2nd, 3rd ... named anything) in
 * the order they are dragged into, and every designation ranked into one of them. A designation has
 * one level only, so a drag moves it; dragging it back out leaves it with no level.
 */
class DesignationLevelTest extends TestCase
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

    private function level(string $name, int $position): DesignationLevel
    {
        return DesignationLevel::create(['name' => $name, 'position' => $position]);
    }

    private function designation(string $code, string $title, int $serial = 0, ?DesignationLevel $level = null): Designation
    {
        return Designation::create([
            'code' => $code, 'title' => $title, 'serial' => $serial, 'is_active' => true,
            'designation_level_id' => $level?->id,
        ]);
    }

    /** The levels now, 1st first, as [name => position]. @return array<string, int> */
    private function levels(): array
    {
        return DesignationLevel::orderBy('position')->pluck('position', 'name')->all();
    }

    // ----- the page ------------------------------------------------------------------

    public function test_the_page_carries_the_levels_in_order_with_what_they_hold_and_those_with_none(): void
    {
        // Saved out of order on purpose: the page goes by position, not by when a level was made.
        $second = $this->level('Senior Staff', 2);
        $first = $this->level('Top Management', 1);

        $this->designation('203', 'Executive', 3, $second);
        $this->designation('201', 'Managing Director', 1, $first);
        $this->designation('202', 'Director', 2, $first);
        $this->designation('204', 'Trainee', 4);

        $this->actingAs($this->manager())->get(route('designations.level-set'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('MasterData/Designations/LevelSet')
                ->has('levels', 2)
                // 1st first, and the designations in a level in the master list's order.
                ->where('levels.0', fn ($l) => $l['name'] === 'Top Management'
                    && array_column($l['designations'], 'code') === ['201', '202'])
                ->where('levels.1', fn ($l) => $l['name'] === 'Senior Staff'
                    && array_column($l['designations'], 'code') === ['203'])
                ->where('unassigned', fn ($d) => array_column($d->toArray(), 'code') === ['204'])
                ->where('can.edit', true));
    }

    public function test_a_designation_in_the_trash_is_not_on_the_page_and_keeps_its_level(): void
    {
        $first = $this->level('Top Management', 1);
        $held = $this->designation('201', 'Managing Director', 1, $first);
        $this->designation('202', 'Director', 2)->delete();
        $held->delete();

        $this->actingAs($this->manager())->get(route('designations.level-set'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('levels.0.designations', [])
                ->where('unassigned', []));

        $held->restore();
        $this->assertSame($first->id, $held->fresh()->designation_level_id);
    }

    // ----- levels ---------------------------------------------------------------------

    public function test_a_level_is_added_last_and_may_be_named_anything(): void
    {
        $manager = $this->manager();

        $this->actingAs($manager)->post(route('designations.levels.store'), ['name' => '1st Level'])
            ->assertSessionHasNoErrors()->assertRedirect(route('designations.level-set'));
        $this->actingAs($manager)->post(route('designations.levels.store'), ['name' => '  Top   Management '])
            ->assertSessionHasNoErrors();

        // Spaces tidied, and each one goes after the last.
        $this->assertSame(['1st Level' => 1, 'Top Management' => 2], $this->levels());
    }

    public function test_a_level_name_must_be_filled_in_and_unique_ignoring_case(): void
    {
        $manager = $this->manager();
        $level = $this->level('Top Management', 1);
        $other = $this->level('Senior Staff', 2);

        $this->actingAs($manager)->post(route('designations.levels.store'), ['name' => ''])->assertSessionHasErrors('name');
        $this->actingAs($manager)->post(route('designations.levels.store'), ['name' => 'top management'])->assertSessionHasErrors('name');
        $this->actingAs($manager)->put(route('designations.levels.update', $other), ['name' => 'TOP MANAGEMENT'])->assertSessionHasErrors('name');

        // Keeping its own name is not a clash.
        $this->actingAs($manager)->put(route('designations.levels.update', $level), ['name' => 'Top management'])->assertSessionHasNoErrors();
        $this->assertSame('Top management', $level->fresh()->name);
    }

    public function test_a_level_can_be_renamed_and_its_place_stays(): void
    {
        $this->level('1st Level', 1);
        $second = $this->level('2nd Level', 2);

        $this->actingAs($this->manager())->put(route('designations.levels.update', $second), ['name' => 'Executives'])
            ->assertSessionHasNoErrors();

        $this->assertSame(['1st Level' => 1, 'Executives' => 2], $this->levels());
    }

    public function test_dragging_a_level_saves_the_whole_new_order(): void
    {
        $a = $this->level('A', 1);
        $b = $this->level('B', 2);
        $c = $this->level('C', 3);

        $this->actingAs($this->manager())
            ->put(route('designations.levels.reorder'), ['level_ids' => [$c->id, $a->id, $b->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame(['C' => 1, 'A' => 2, 'B' => 3], $this->levels());
    }

    public function test_an_order_that_is_not_the_levels_as_they_are_now_is_refused(): void
    {
        $a = $this->level('A', 1);
        $b = $this->level('B', 2);
        $manager = $this->manager();

        // One level left out, one that does not exist, and one named twice: nothing is half applied.
        $this->actingAs($manager)->put(route('designations.levels.reorder'), ['level_ids' => [$b->id]])->assertSessionHasErrors('level_ids');
        $this->actingAs($manager)->put(route('designations.levels.reorder'), ['level_ids' => [$b->id, 9999]])->assertSessionHasErrors('level_ids');
        $this->actingAs($manager)->put(route('designations.levels.reorder'), ['level_ids' => [$b->id, $b->id]])->assertSessionHasErrors('level_ids.1');
        $this->actingAs($manager)->put(route('designations.levels.reorder'), ['level_ids' => []])->assertSessionHasErrors('level_ids');

        $this->assertSame(['A' => 1, 'B' => 2], $this->levels());
    }

    public function test_deleting_a_level_lets_its_designations_go_and_closes_the_gap(): void
    {
        $first = $this->level('A', 1);
        $second = $this->level('B', 2);
        $this->level('C', 3);
        $held = $this->designation('201', 'Director', 1, $second);

        $this->actingAs($this->manager())->delete(route('designations.levels.destroy', $second))
            ->assertRedirect(route('designations.level-set'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 designation(s) are still in the master list'));

        // C moves up to 2nd, and the designation is still there, with no level.
        $this->assertSame(['A' => 1, 'C' => 2], $this->levels());
        $this->assertNotNull($held->fresh());
        $this->assertNull($held->fresh()->designation_level_id);
        $this->assertNotNull(DesignationLevel::find($first->id));
    }

    // ----- dragging a designation -------------------------------------------------------

    public function test_a_drag_puts_a_designation_in_a_level_and_moves_it_between_levels(): void
    {
        $first = $this->level('Top Management', 1);
        $second = $this->level('Senior Staff', 2);
        $designation = $this->designation('201', 'Director', 1);
        $manager = $this->manager();

        $this->actingAs($manager)->put(route('designations.level.assign', $designation), ['designation_level_id' => $first->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($first->id, $designation->fresh()->designation_level_id);

        // It has one level only, so dropping it in another moves it.
        $this->actingAs($manager)->put(route('designations.level.assign', $designation), ['designation_level_id' => $second->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($second->id, $designation->fresh()->designation_level_id);
    }

    public function test_dragging_a_designation_back_out_leaves_it_with_no_level(): void
    {
        $first = $this->level('Top Management', 1);
        $designation = $this->designation('201', 'Director', 1, $first);

        $this->actingAs($this->manager())->put(route('designations.level.assign', $designation), ['designation_level_id' => null])
            ->assertSessionHasNoErrors();

        $this->assertNull($designation->fresh()->designation_level_id);
    }

    public function test_an_unknown_level_or_a_missing_choice_is_refused(): void
    {
        $designation = $this->designation('201', 'Director', 1);
        $manager = $this->manager();

        $this->actingAs($manager)->put(route('designations.level.assign', $designation), ['designation_level_id' => 9999])
            ->assertSessionHasErrors('designation_level_id');
        // The page always says what the level now is, even when that is "none".
        $this->actingAs($manager)->put(route('designations.level.assign', $designation), [])
            ->assertSessionHasErrors('designation_level_id');

        $this->assertNull($designation->fresh()->designation_level_id);
    }

    public function test_a_designation_in_the_trash_cannot_be_dragged(): void
    {
        $first = $this->level('Top Management', 1);
        $designation = $this->designation('201', 'Director', 1);
        $designation->delete();

        $this->actingAs($this->manager())->put(route('designations.level.assign', $designation), ['designation_level_id' => $first->id])
            ->assertNotFound();
    }

    public function test_a_designation_is_still_saved_without_a_level(): void
    {
        // The Designations form has no level field: ranking is done on the Level set page.
        $this->actingAs($this->manager())
            ->post(route('designations.store'), ['code' => '201', 'title' => 'Executive', 'serial' => 1, 'is_active' => true])
            ->assertSessionHasNoErrors();

        $this->assertNull(Designation::firstWhere('code', '201')->designation_level_id);
    }

    // ----- who may do what ---------------------------------------------------------------

    public function test_levels_follow_the_designations_permissions(): void
    {
        $level = $this->level('Top Management', 1);
        $designation = $this->designation('201', 'Director', 1);

        $viewer = $this->userWith(['view designations']);
        $this->actingAs($viewer)->post(route('designations.levels.store'), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->put(route('designations.levels.update', $level), ['name' => 'X'])->assertForbidden();
        $this->actingAs($viewer)->put(route('designations.levels.reorder'), ['level_ids' => [$level->id]])->assertForbidden();
        $this->actingAs($viewer)->put(route('designations.level.assign', $designation), ['designation_level_id' => $level->id])->assertForbidden();
        $this->actingAs($viewer)->delete(route('designations.levels.destroy', $level))->assertForbidden();

        $adder = $this->userWith(['view designations', 'create designations']);
        $this->actingAs($adder)->post(route('designations.levels.store'), ['name' => 'Staff'])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($adder)->put(route('designations.levels.update', $level), ['name' => 'X'])->assertForbidden();
        $this->actingAs($adder)->put(route('designations.level.assign', $designation), ['designation_level_id' => $level->id])->assertForbidden();
        $this->actingAs($adder)->delete(route('designations.levels.destroy', $level))->assertForbidden();

        $editor = $this->userWith(['view designations', 'edit designations']);
        $this->actingAs($editor)->put(route('designations.level.assign', $designation), ['designation_level_id' => $level->id])->assertSessionHasNoErrors();
        $this->actingAs($editor)->post(route('designations.levels.store'), ['name' => 'Y'])->assertForbidden();
        $this->actingAs($editor)->delete(route('designations.levels.destroy', $level))->assertForbidden();

        $this->assertSame($level->id, $designation->fresh()->designation_level_id);
        $this->assertSame('Top Management', $level->fresh()->name);
    }

    public function test_the_page_tells_what_the_person_may_do_with_levels(): void
    {
        $this->actingAs($this->userWith(['view designations', 'create designations']))->get(route('designations.level-set'))
            ->assertInertia(fn (Assert $page) => $page->where('can.create', true)->where('can.edit', false)->where('can.delete', false));
    }
}
