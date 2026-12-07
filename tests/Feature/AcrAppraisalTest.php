<?php

namespace Tests\Feature;

use App\Models\AcrAppraisal;
use App\Models\AcrTemplate;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Support\Acr\AcrForm;
use App\Support\Acr\AcrPaperForm;
use App\Support\Acr\AcrPermissions;
use App\Support\Acr\AcrScorer;
use App\Support\Employees\EmployeePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * ACR (Performance Appraisal), after the company's paper form (docs/04. GENERAL_NON_PROD_HO.PDF): the form's shape and
 * points, who reaches which employees, writing and recommending an ACR, the board's decision, and the history.
 */
class AcrAppraisalTest extends TestCase
{
    use RefreshDatabase;

    private Department $hr;

    private Department $merch;

    private Designation $executive;

    private AcrTemplate $template;

    private Employee $rashed;

    private Employee $fatema;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hr = Department::create(['code' => '101', 'name' => 'Human Resources', 'short_name' => 'HR']);
        $this->merch = Department::create(['code' => '102', 'name' => 'Merchandising', 'short_name' => 'MER']);
        $this->executive = Designation::create(['code' => '201', 'title' => 'Executive', 'serial' => 20]);

        // A new template starts as the company's paper form.
        $this->template = AcrTemplate::create(['code' => '04', 'name' => 'General Staff (Non Production Head Office)', 'is_active' => true]);

        $this->rashed = $this->employee('E1', 'Rashed Khan', $this->hr);
        $this->fatema = $this->employee('E2', 'Fatema Akter', $this->merch);
    }

    private function employee(string $code, string $name, Department $department, array $with = []): Employee
    {
        return Employee::create($with + [
            'employee_code' => $code, 'full_name' => $name, 'department_id' => $department->id,
            'designation_id' => $this->executive->id, 'joining_date' => '2019-03-01', 'status' => 'active',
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

    /** The authorized person of a department: writes its ACRs. */
    private function authorized(Department $department, string ...$more): User
    {
        $user = $this->userWith('view acr', 'appraise acr', ...$more);
        $department->acrAuthorities()->attach($user);

        return $user;
    }

    /** HR: reaches every department. */
    private function hrUser(string ...$more): User
    {
        return $this->userWith('view acr', 'appraise acr', AcrPermissions::ALL_DEPARTMENTS, ...$more);
    }

    private function board(): User
    {
        return $this->userWith('view acr', 'approve acr', AcrPermissions::ALL_DEPARTMENTS);
    }

    private function start(Employee $employee, User $as, array $with = [])
    {
        return $this->actingAs($as)->post(route('acr.store'), $with + [
            'employee_id' => $employee->id, 'acr_template_id' => $this->template->id,
            'period_from' => '2025-01-01', 'period_to' => '2025-12-31',
        ]);
    }

    private function draft(Employee $employee, User $as): AcrAppraisal
    {
        $this->start($employee, $as)->assertSessionHasNoErrors();

        return AcrAppraisal::query()->where('employee_id', $employee->id)->latest('id')->firstOrFail();
    }

    /** Every item of the paper form scored: Part A all "A" (60), Part B 28.08 -> 88.08 points, "B. Good". */
    private function scores(array $override = []): array
    {
        $scores = [];
        foreach (range(1, 12) as $i) {
            $scores['A'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)] = ['grade' => 'A'];
        }

        return array_replace($scores, [
            'B01' => ['value' => 230, 'out_of' => 240, 'note' => 'two weeks of leave'],
            'B02' => ['value' => 12, 'out_of' => 240],
            'B03' => ['points' => 8],
            'B04' => ['points' => 3],
            'B05' => ['points' => -2],
        ], $override);
    }

    private function sheet(array $with = []): array
    {
        return $with + ['scores' => $this->scores(), 'comments' => 'A steady year.', 'recommend_promotion' => false, 'recommend_increment' => true, 'proposed_increment' => '10%'];
    }

    private function save(AcrAppraisal $acr, User $as, array $with = [], string $action = 'save')
    {
        return $this->actingAs($as)->put(route('acr.update', $acr), $this->sheet($with) + ['action' => $action]);
    }

    private function submitted(?User $head = null): AcrAppraisal
    {
        $head ??= $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);
        $this->save($acr, $head, [], 'submit')->assertSessionHasNoErrors();

        return $acr->fresh();
    }

    // ----- the form and its points -------------------------------------------------------------------

    public function test_the_paper_form_has_two_parts_that_add_up_to_100(): void
    {
        $form = $this->template->form();

        $this->assertSame(['A', 'B'], array_column($form['parts'], 'key'));
        $this->assertSame([12, 5], array_map(fn ($p) => count($p['items']), $form['parts']));
        $this->assertSame([60.0, 40.0], array_map(fn ($p) => AcrForm::partMax($p, $form['grade_scale']), $form['parts']));
        $this->assertSame(100.0, AcrForm::totalMax($form['parts'], $form['grade_scale']));
        $this->assertSame(['A01', 'A12', 'B01', 'B05'], [$form['parts'][0]['items'][0]['key'], $form['parts'][0]['items'][11]['key'], $form['parts'][1]['items'][0]['key'], $form['parts'][1]['items'][4]['key']]);
        $this->assertSame(['Director', 'Director', 'Director', 'Sr. Director / CEO'], $form['approver_labels']);
        $this->assertSame('Department Head', $form['recommender_label']);
    }

    public function test_points_follow_the_kind_of_each_item(): void
    {
        $form = $this->template->form();
        $score = AcrScorer::score($form, $this->scores());

        // Part A: twelve grade ticks of A = 5 each.
        $this->assertSame(['points' => 60.0, 'max' => 60.0], $score['parts']['A']);
        // Part B: 230/240 of 10 (more is better), 12 late of 240 (less is better), then the written points.
        $this->assertSame([9.58, 9.5, 8.0, 3.0, -2.0], [$score['items']['B01'], $score['items']['B02'], $score['items']['B03'], $score['items']['B04'], $score['items']['B05']]);
        $this->assertSame(28.08, $score['parts']['B']['points']);
        $this->assertSame(88.08, $score['total']);
        $this->assertSame('B. Good', $score['grade']);
        $this->assertSame([], $score['missing']);
    }

    public function test_every_grade_is_worth_what_the_scale_says(): void
    {
        $form = $this->template->form();
        $points = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'a'] as $letter) {
            $points[] = AcrScorer::itemPoints($form['parts'][0]['items'][0], ['grade' => $letter], $form['grade_scale']);
        }

        $this->assertSame([5.0, 4.0, 3.0, 2.0, 1.0, 5.0], $points);
    }

    public function test_an_entry_that_is_missing_or_invalid_earns_nothing_and_is_listed(): void
    {
        $form = $this->template->form();
        $score = AcrScorer::score($form, $this->scores([
            'A01' => ['grade' => 'Z'],                       // not a grade
            'A02' => [],                                     // nothing ticked
            'B01' => ['value' => 300, 'out_of' => 240],      // more than the total
            'B02' => ['value' => 1],                         // no total
            'B03' => ['points' => 11],                       // above the most
            'B04' => ['points' => -6],                       // below the fewest
        ]));

        $this->assertSame(['A01', 'A02', 'B01', 'B02', 'B03', 'B04'], $score['missing']);
        $this->assertSame(50.0, $score['parts']['A']['points']);
        $this->assertSame(-2.0, $score['parts']['B']['points']);
    }

    public function test_the_final_grade_is_the_band_the_total_reaches(): void
    {
        $bands = AcrForm::defaultRatingScale();

        $this->assertSame('A. Excellent', AcrScorer::band($bands, 100.0));
        $this->assertSame('A. Excellent', AcrScorer::band($bands, 90.0));
        $this->assertSame('B. Good', AcrScorer::band($bands, 89.99));
        // A total between two bands (the bands are written to two decimals) still has a grade.
        $this->assertSame('B. Good', AcrScorer::band($bands, 89.995));
        $this->assertSame('E. Below Average', AcrScorer::band($bands, 0.0));
        $this->assertNull(AcrScorer::band([], 50.0));
        $this->assertNull(AcrScorer::band([['label' => 'Pass', 'min_score' => 50, 'max_score' => 100]], 10.0));
    }

    public function test_the_paper_form_is_installed_once(): void
    {
        $this->template->delete();
        $this->template->forceDelete();

        $this->assertTrue(AcrPaperForm::install());
        $this->assertFalse(AcrPaperForm::install());
        $installed = AcrTemplate::firstWhere('code', AcrPaperForm::CODE);
        $this->assertSame(100.0, AcrForm::totalMax($installed->parts, $installed->grade_scale));

        // Not taken away once it is in use.
        $this->start($this->rashed, $this->hrUser(), ['acr_template_id' => $installed->id])->assertSessionHasNoErrors();
        AcrPaperForm::remove();
        $this->assertNotNull(AcrTemplate::firstWhere('code', AcrPaperForm::CODE));
    }

    // ----- who reaches whom -------------------------------------------------------------------------

    public function test_the_module_needs_an_acr_permission(): void
    {
        $this->get(route('acr.index'))->assertRedirect(route('login'));
        $this->actingAs($this->userWith('view employees'))->get(route('acr.index'))->assertForbidden();
        $this->actingAs($this->userWith('view acr'))->get(route('acr.index'))->assertOk();
        $this->actingAs($this->userWith('manage acr'))->get(route('acr.index'))->assertOk();
    }

    public function test_an_authorized_person_sees_only_the_acrs_of_their_departments(): void
    {
        $mine = $this->draft($this->rashed, $this->hrUser());
        $this->draft($this->fatema, $this->hrUser());
        $head = $this->authorized($this->hr);

        $this->actingAs($head)->get(route('acr.index'))->assertInertia(fn (Assert $page) => $page
            ->has('rows', 1)->where('rows.0.id', $mine->id)->where('rows.0.employee.name', 'Rashed Khan')
            ->where('scope', ['Human Resources'])->where('stats.draft', 1));

        $this->actingAs($this->hrUser())->get(route('acr.index'))->assertInertia(fn (Assert $page) => $page->has('rows', 2)->where('scope', null));
        $this->actingAs($this->userWith('manage acr'))->get(route('acr.index'))->assertInertia(fn (Assert $page) => $page->has('rows', 2));

        // Someone listed for no department sees none.
        $this->actingAs($this->userWith('view acr'))->get(route('acr.index'))->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    }

    public function test_an_acr_of_another_department_cannot_be_opened(): void
    {
        $other = $this->draft($this->fatema, $this->hrUser());
        $head = $this->authorized($this->hr, 'approve acr', 'delete acr');

        $this->actingAs($head)->get(route('acr.show', $other))->assertForbidden();
        $this->actingAs($head)->get(route('acr.edit', $other))->assertForbidden();
        $this->actingAs($head)->get(route('acr.print', $other))->assertForbidden();
        $this->save($other, $head)->assertForbidden();
        $this->actingAs($head)->delete(route('acr.destroy', $other))->assertForbidden();
        $this->actingAs($head)->post(route('acr.approve', $other))->assertForbidden();
    }

    public function test_an_acr_stays_with_the_department_it_was_written_for(): void
    {
        $acr = $this->draft($this->rashed, $this->authorized($this->hr));
        $this->rashed->update(['department_id' => $this->merch->id]);   // moved to Merchandising later

        $this->actingAs($this->authorized($this->hr))->get(route('acr.show', $acr))->assertOk();
        $this->actingAs($this->authorized($this->merch))->get(route('acr.show', $acr))->assertForbidden();
    }

    public function test_the_employee_search_offers_only_reachable_employees_and_never_the_person(): void
    {
        $head = $this->authorized($this->hr);
        $this->employee('E3', 'Hasan Ali', $this->hr, ['user_id' => $head->id]);   // the head's own file

        $found = $this->actingAs($head)->getJson(route('acr.lookup'))->assertOk()->json();

        $this->assertSame(['Rashed Khan (E1)'], array_column($found, 'label'));
        // HR reaches everyone, in name order.
        $this->assertSame(['Fatema Akter (E2)', 'Hasan Ali (E3)', 'Rashed Khan (E1)'], array_column($this->actingAs($this->hrUser())->getJson(route('acr.lookup'))->json(), 'label'));
        $this->assertSame(['Fatema Akter (E2)'], array_column($this->actingAs($this->hrUser())->getJson(route('acr.lookup', ['q' => 'fatema']))->json(), 'label'));
        $this->actingAs($this->userWith('view acr'))->getJson(route('acr.lookup'))->assertForbidden();
    }

    // ----- starting an ACR --------------------------------------------------------------------------

    public function test_starting_an_acr_copies_the_form_and_opens_the_draft(): void
    {
        $head = $this->authorized($this->hr);

        $this->start($this->rashed, $head)->assertRedirect(route('acr.edit', AcrAppraisal::query()->latest('id')->first() ?? 1));

        $acr = AcrAppraisal::firstOrFail();
        $this->assertSame([AcrAppraisal::DRAFT, $this->hr->id, $head->id], [$acr->status, $acr->department_id, $acr->created_by]);
        $this->assertSame($this->template->form(), $acr->form);
        $this->assertSame(['created'], $acr->events->pluck('action')->all());

        // Changing the template afterwards does not change this ACR.
        $this->template->update(['parts' => [], 'name' => 'Something else']);
        $this->assertCount(2, $acr->fresh()->form['parts']);
        $this->assertSame('General Staff (Non Production Head Office)', $acr->fresh()->form['name']);
    }

    public function test_only_a_role_that_may_appraise_can_start_one(): void
    {
        $this->start($this->rashed, $this->userWith('view acr'))->assertForbidden();
        $this->actingAs($this->userWith('view acr'))->get(route('acr.create'))->assertForbidden();
        $this->start($this->rashed, $this->userWith('manage acr'))->assertSessionHasNoErrors();
        $this->assertSame(1, AcrAppraisal::count());
    }

    public function test_an_authorized_person_cannot_start_one_for_another_department_or_for_themself(): void
    {
        $head = $this->authorized($this->hr);
        $this->employee('E3', 'Hasan Ali', $this->hr, ['user_id' => $head->id]);

        $this->start($this->fatema, $head)->assertSessionHasErrors('employee_id');
        $this->start(Employee::firstWhere('employee_code', 'E3'), $head)->assertSessionHasErrors('employee_id');
        $this->start($this->rashed, $head, ['employee_id' => 99999])->assertSessionHasErrors('employee_id');
        $this->assertSame(0, AcrAppraisal::count());
    }

    public function test_the_form_and_period_are_checked(): void
    {
        $hr = $this->hrUser();

        $this->start($this->rashed, $hr, ['acr_template_id' => 99999])->assertSessionHasErrors('acr_template_id');
        $this->start($this->rashed, $hr, ['period_to' => '2024-12-31'])->assertSessionHasErrors('period_to');
        $this->start($this->rashed, $hr, ['period_from' => '', 'period_to' => ''])->assertSessionHasErrors(['period_from', 'period_to']);
        $this->start($this->rashed, $hr, ['period_from' => '2022-01-01', 'period_to' => '2025-12-31'])->assertSessionHasErrors('period_to');

        $this->template->update(['is_active' => false]);
        $this->start($this->rashed, $hr)->assertSessionHasErrors('acr_template_id');
        $this->assertSame(0, AcrAppraisal::count());
    }

    public function test_the_periods_of_one_employee_may_not_overlap(): void
    {
        $hr = $this->hrUser();
        $this->start($this->rashed, $hr)->assertSessionHasNoErrors();

        $this->start($this->rashed, $hr, ['period_from' => '2025-12-31', 'period_to' => '2026-06-30'])->assertSessionHasErrors('period_from');
        $this->start($this->rashed, $hr, ['period_from' => '2024-06-01', 'period_to' => '2025-01-01'])->assertSessionHasErrors('period_from');
        // The next period, and another employee's same period, are fine.
        $this->start($this->rashed, $hr, ['period_from' => '2026-01-01', 'period_to' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->start($this->fatema, $hr)->assertSessionHasNoErrors();
        $this->assertSame(3, AcrAppraisal::count());
    }

    // ----- writing it ---------------------------------------------------------------------------------

    public function test_a_draft_is_saved_as_it_is_filled_in_and_the_points_are_worked_out_by_the_server(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        $this->save($acr, $head, ['scores' => ['A01' => ['grade' => 'B'], 'B03' => ['points' => 8]]])->assertSessionHasNoErrors();
        $acr->refresh();

        $this->assertSame(AcrAppraisal::DRAFT, $acr->status);
        $this->assertEquals(['A' => 4, 'B' => 8], $acr->part_points);
        // Half done: no total or grade is kept.
        $this->assertNull($acr->total_points);
        $this->assertNull($acr->final_grade);
        $this->assertSame(4.0, (float) $acr->scores()->firstWhere('item_key', 'A01')->points);
        $this->assertSame('A steady year.', $acr->comments);

        // The rest is added, with a points figure that disagrees with the sums: the server's sums win.
        $this->save($acr, $head, ['scores' => $this->scores(['B01' => ['value' => 230, 'out_of' => 240, 'points' => 1, 'note' => 'two weeks of leave']])])->assertSessionHasNoErrors();
        $acr->refresh();
        $this->assertSame([88.08, 'B. Good'], [(float) $acr->total_points, $acr->final_grade]);
        $this->assertSame(9.58, (float) $acr->scores()->firstWhere('item_key', 'B01')->points);
        $this->assertSame('two weeks of leave', $acr->scores()->firstWhere('item_key', 'B01')->note);
    }

    public function test_the_entries_are_checked_whenever_they_are_saved(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        $this->save($acr, $head, ['scores' => ['A01' => ['grade' => 'Z']]])->assertSessionHasErrors('scores.A01.grade');
        $this->save($acr, $head, ['scores' => ['B01' => ['value' => 300, 'out_of' => 240]]])->assertSessionHasErrors('scores.B01.value');
        $this->save($acr, $head, ['scores' => ['B01' => ['value' => 5]]])->assertSessionHasErrors('scores.B01.out_of');
        $this->save($acr, $head, ['scores' => ['B01' => ['value' => -1, 'out_of' => 240]]])->assertSessionHasErrors('scores.B01.value');
        $this->save($acr, $head, ['scores' => ['B03' => ['points' => 11]]])->assertSessionHasErrors('scores.B03.points');
        $this->save($acr, $head, ['scores' => ['B04' => ['points' => -6]]])->assertSessionHasErrors('scores.B04.points');
        $this->save($acr, $head, ['scores' => ['B04' => ['points' => 'lots']]])->assertSessionHasErrors('scores.B04.points');
        $this->save($acr, $head, ['part_notes' => ['A' => str_repeat('x', 2001)]])->assertSessionHasErrors('part_notes.A');

        $this->assertSame(0, $acr->scores()->count());
    }

    public function test_a_deduction_is_allowed_only_where_the_form_allows_one(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        // Show Cause / Suspension Notice is (+-) 5; Dependable & Reliable is 0 to 10.
        $this->save($acr, $head, ['scores' => ['B05' => ['points' => -5], 'B03' => ['points' => 0]]])->assertSessionHasNoErrors();
        $this->save($acr, $head, ['scores' => ['B03' => ['points' => -1]]])->assertSessionHasErrors('scores.B03.points');
    }

    public function test_the_note_under_a_part_and_the_recommendations_are_kept(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        $this->save($acr, $head, [
            'part_notes' => ['A' => 'Strong on planning.'],
            'recommend_promotion' => true, 'proposed_promotion' => 'Senior Executive',
            'recommend_increment' => false, 'proposed_increment' => 'ignored',
        ])->assertSessionHasNoErrors();
        $acr->refresh();

        $this->assertSame(['A' => 'Strong on planning.'], $acr->part_notes);
        $this->assertSame([true, 'Senior Executive', false, null], [$acr->recommend_promotion, $acr->proposed_promotion, $acr->recommend_increment, $acr->proposed_increment]);
    }

    public function test_salary_is_written_only_by_a_role_that_may_see_it(): void
    {
        $withSalary = $this->authorized($this->hr, EmployeePermissions::SALARY);
        $without = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $withSalary);

        $this->save($acr, $withSalary, ['last_increment_date' => '2024-07-01', 'last_increment_amount' => 2500, 'current_gross' => 32500])->assertSessionHasNoErrors();
        $acr->refresh();
        $this->assertSame(['2024-07-01', 2500.0, 32500.0], [$acr->last_increment_date->format('Y-m-d'), (float) $acr->last_increment_amount, (float) $acr->current_gross]);

        // The page: figures for the role that may see them, "Restricted" (null) for the other.
        $this->actingAs($withSalary)->get(route('acr.edit', $acr))->assertInertia(fn (Assert $page) => $page->where('acr.official.current_gross', 32500));
        $this->actingAs($without)->get(route('acr.edit', $acr))->assertInertia(fn (Assert $page) => $page->where('acr.official', null));

        // A role without it cannot change them, and saving never clears them.
        $this->save($acr, $without, ['current_gross' => 1])->assertSessionHasNoErrors();
        $this->assertSame(32500.0, (float) $acr->fresh()->current_gross);

        $this->save($acr, $withSalary, ['last_increment_date' => '2999-01-01'])->assertSessionHasErrors('last_increment_date');
        $this->save($acr, $withSalary, ['current_gross' => -5])->assertSessionHasErrors('current_gross');
    }

    // ----- recommending it ------------------------------------------------------------------------

    public function test_submitting_needs_every_item_scored_and_both_recommendations_answered(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        $this->save($acr, $head, ['scores' => ['A03' => [], 'B02' => ['value' => 3]], 'recommend_promotion' => null, 'recommend_increment' => null], 'submit')
            ->assertSessionHasErrors(['scores.A03', 'scores.B02.out_of', 'recommend_promotion', 'recommend_increment']);
        $this->save($acr, $head, ['recommend_promotion' => true, 'proposed_promotion' => ''], 'submit')->assertSessionHasErrors('proposed_promotion');
        $this->save($acr, $head, ['recommend_increment' => true, 'proposed_increment' => ''], 'submit')->assertSessionHasErrors('proposed_increment');

        $this->assertSame(AcrAppraisal::DRAFT, $acr->fresh()->status);
        $this->assertSame(0, $acr->events()->where('action', 'submitted')->count());
    }

    public function test_a_complete_acr_is_recommended_and_locked(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        $this->save($acr, $head, [], 'submit')->assertRedirect(route('acr.show', $acr))->assertSessionHas('success');
        $acr->refresh();

        $this->assertSame([AcrAppraisal::SUBMITTED, $head->id], [$acr->status, $acr->submitted_by]);
        $this->assertSame([88.08, 'B. Good'], [(float) $acr->total_points, $acr->final_grade]);
        $this->assertNotNull($acr->submitted_at);
        $this->assertSame(['created', 'submitted'], $acr->events->pluck('action')->all());

        // No longer a draft: it cannot be changed, opened for editing or deleted.
        $this->save($acr, $head, ['comments' => 'changed'])->assertRedirect(route('acr.show', $acr))->assertSessionHas('error');
        $this->assertSame('A steady year.', $acr->fresh()->comments);
        $this->actingAs($head)->get(route('acr.edit', $acr))->assertRedirect(route('acr.show', $acr));
        $this->actingAs($this->hrUser('delete acr'))->delete(route('acr.destroy', $acr))->assertSessionHas('error');
        $this->assertNotNull($acr->fresh());
    }

    public function test_the_personal_information_comes_from_the_file_and_is_kept_once_recommended(): void
    {
        $this->rashed->update(['date_of_birth' => '1990-05-10']);
        $this->rashed->educations()->createMany([
            ['degree' => 'HSC', 'passing_year' => 2007, 'sort' => 0],
            ['degree' => 'BBA', 'passing_year' => 2012, 'sort' => 1],
        ]);
        $this->rashed->skills()->createMany([['name' => 'Excel', 'sort' => 0], ['name' => 'Negotiation', 'sort' => 1]]);
        $this->rashed->experiences()->create(['organization' => 'ABC Ltd.', 'from_date' => '2015-01-01', 'to_date' => '2017-12-31']);
        $this->rashed->lifeCycles()->create(['from_date' => '2019-03-01', 'to_date' => '2022-06-30', 'ended_by' => 'promotion']);
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        $info = $this->actingAs($head)->get(route('acr.edit', $acr))->viewData('page')['props']['acr']['employee'];
        $this->assertSame(['E1', 'Rashed Khan', 'Executive', 'Human Resources', 'BBA (2012)', 'Excel, Negotiation'], [$info['code'], $info['name'], $info['designation'], $info['department'], $info['education'], $info['specialization']]);
        // As on the period's last day (31-12-2025): 35 years old, joined 01-03-2019, promoted the day after the stage ended.
        $this->assertSame(['10-05-1990', '35 Years 7 Months', '01-03-2019', '6 Years 9 Months', '01-07-2022'], [$info['date_of_birth'], $info['age'], $info['joining_date'], $info['service_age'], $info['last_promotion_date']]);
        // Three years before joining, plus the service here.
        $this->assertSame('9 Years 9 Months', $info['total_experience']);

        // A draft follows the file; once recommended it is kept as it was.
        $this->rashed->update(['full_name' => 'Rashed Khan Jr.']);
        $this->assertSame('Rashed Khan Jr.', $this->actingAs($head)->get(route('acr.edit', $acr))->viewData('page')['props']['acr']['employee']['name']);
        $this->save($acr, $head, [], 'submit')->assertSessionHasNoErrors();
        $this->rashed->update(['full_name' => 'Someone Else']);
        $this->assertSame('Rashed Khan Jr.', $this->actingAs($head)->get(route('acr.show', $acr))->viewData('page')['props']['acr']['employee']['name']);
    }

    // ----- the board's decision ---------------------------------------------------------------------

    public function test_the_board_approves_a_recommended_acr(): void
    {
        $acr = $this->submitted();
        $board = $this->board();

        $this->actingAs($board)->post(route('acr.approve', $acr), ['board_decision' => 'Increment of 10% approved.'])
            ->assertRedirect(route('acr.show', $acr))->assertSessionHas('success', 'ACR approved.');
        $acr->refresh();

        $this->assertSame([AcrAppraisal::APPROVED, 'Increment of 10% approved.', $board->id], [$acr->status, $acr->board_decision, $acr->decided_by]);
        $this->assertNotNull($acr->decided_at);
        $this->assertSame(['created', 'submitted', 'approved'], $acr->events->pluck('action')->all());
        $this->assertSame('Increment of 10% approved.', $acr->events->last()->remarks);

        // Decided once: a second approval has nothing to decide.
        $this->actingAs($board)->post(route('acr.approve', $acr))->assertSessionHasErrors('status');
    }

    public function test_only_the_board_decides_and_not_on_a_draft(): void
    {
        $draft = $this->draft($this->fatema, $this->hrUser());
        $board = $this->board();

        $this->actingAs($board)->post(route('acr.approve', $draft))->assertSessionHasErrors('status');
        $this->actingAs($board)->post(route('acr.return', $draft), ['remarks' => 'x'])->assertSessionHasErrors('status');

        $acr = $this->submitted();
        $this->actingAs($this->authorized($this->hr))->post(route('acr.approve', $acr))->assertForbidden();
        $this->actingAs($this->userWith('view acr', AcrPermissions::ALL_DEPARTMENTS))->post(route('acr.return', $acr), ['remarks' => 'x'])->assertForbidden();
        $this->assertSame(AcrAppraisal::SUBMITTED, $acr->fresh()->status);
    }

    public function test_the_one_who_recommended_does_not_decide_unless_they_have_full_access(): void
    {
        $both = $this->userWith('view acr', 'appraise acr', 'approve acr', AcrPermissions::ALL_DEPARTMENTS);
        $acr = $this->draft($this->rashed, $both);
        $this->save($acr, $both, [], 'submit')->assertSessionHasNoErrors();

        $this->actingAs($both)->post(route('acr.approve', $acr))->assertSessionHasErrors('status');
        $this->actingAs($both)->get(route('acr.show', $acr))->assertInertia(fn (Assert $page) => $page->where('can.decide', false)->where('can.recommendedBySelf', true));

        $manager = $this->userWith('manage acr');
        $acr2 = $this->draft($this->fatema, $manager);
        $this->save($acr2, $manager, [], 'submit')->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('acr.approve', $acr2))->assertSessionHasNoErrors();
        $this->assertSame(AcrAppraisal::APPROVED, $acr2->fresh()->status);
    }

    public function test_nobody_decides_on_their_own_acr(): void
    {
        $acr = $this->submitted();
        $board = $this->board();
        $this->rashed->update(['user_id' => $board->id]);

        $this->actingAs($board)->post(route('acr.approve', $acr))->assertForbidden();
        $this->actingAs($board)->get(route('acr.show', $acr))->assertInertia(fn (Assert $page) => $page->where('can.decide', false));
    }

    public function test_sending_back_needs_a_reason_and_returns_the_acr_to_a_draft(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->submitted($head);
        $board = $this->board();

        $this->actingAs($board)->post(route('acr.return', $acr), ['remarks' => ''])->assertSessionHasErrors('remarks');
        $this->actingAs($board)->post(route('acr.return', $acr), ['remarks' => 'Attendance does not match the register.'])->assertSessionHasNoErrors();
        $acr->refresh();

        $this->assertSame([AcrAppraisal::DRAFT, null, null], [$acr->status, $acr->submitted_by, $acr->employee_snapshot]);
        $this->assertSame(['created', 'submitted', 'returned'], $acr->events->pluck('action')->all());
        $this->assertSame('Attendance does not match the register.', $acr->events->last()->remarks);

        // The authorized person can correct it again, and the entries are still there.
        $this->actingAs($head)->get(route('acr.edit', $acr))->assertOk()->assertInertia(fn (Assert $page) => $page->where('acr.entries.B01.value', 230));
    }

    public function test_an_approved_acr_is_reopened_only_with_the_permission_and_a_reason(): void
    {
        $acr = $this->submitted();
        $this->actingAs($this->board())->post(route('acr.approve', $acr), ['board_decision' => 'Approved.']);

        $this->actingAs($this->board())->post(route('acr.reopen', $acr), ['remarks' => 'Correction'])->assertForbidden();
        $reopener = $this->userWith('view acr', 'reopen acr', AcrPermissions::ALL_DEPARTMENTS);
        $this->actingAs($reopener)->post(route('acr.reopen', $acr), ['remarks' => ''])->assertSessionHasErrors('remarks');
        $this->actingAs($reopener)->post(route('acr.reopen', $acr), ['remarks' => 'The grade was typed wrong.'])->assertSessionHasNoErrors();
        $acr->refresh();

        $this->assertSame([AcrAppraisal::DRAFT, null, null], [$acr->status, $acr->board_decision, $acr->decided_by]);
        $this->assertSame(['created', 'submitted', 'approved', 'reopened'], $acr->events->pluck('action')->all());
        // The earlier decision stays in the history.
        $this->assertSame('Approved.', $acr->events->firstWhere('action', 'approved')->remarks);

        // Only an approved ACR reopens.
        $this->actingAs($reopener)->post(route('acr.reopen', $acr), ['remarks' => 'again'])->assertSessionHas('error');
    }

    public function test_only_a_draft_can_be_deleted_and_only_with_the_permission(): void
    {
        $head = $this->authorized($this->hr);
        $acr = $this->draft($this->rashed, $head);

        $this->actingAs($head)->delete(route('acr.destroy', $acr))->assertForbidden();
        $this->actingAs($this->authorized($this->hr, 'delete acr'))->delete(route('acr.destroy', $acr))->assertRedirect(route('acr.index'));
        $this->assertNull(AcrAppraisal::find($acr->id));
        $this->assertSame(0, DB::table('acr_appraisal_events')->count());
    }

    // ----- the template's form designer ---------------------------------------------------------------

    private function designer(): User
    {
        return $this->userWith('view acr templates', 'edit acr templates');
    }

    /** What the designer posts for the paper form, plus anything changed. */
    private function design(array $with = []): array
    {
        $form = $this->template->form();

        return $with + [
            'grade_scale' => $form['grade_scale'],
            'parts' => $form['parts'],
            'recommender_label' => 'Department Head',
            'approver_labels' => ['Director', 'Sr. Director / CEO'],
        ];
    }

    public function test_the_designer_opens_for_anyone_who_may_see_templates_and_saves_for_editors(): void
    {
        $this->actingAs($this->userWith('view acr templates'))->get(route('acr-templates.design', $this->template))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('MasterData/AcrTemplates/Design')->where('can.edit', false)->where('form.parts.0.items.0.key', 'A01'));
        $this->actingAs($this->userWith('view acr'))->get(route('acr-templates.design', $this->template))->assertForbidden();

        $this->actingAs($this->userWith('view acr templates'))->put(route('acr-templates.design.update', $this->template), $this->design())->assertForbidden();
        $this->actingAs($this->designer())->put(route('acr-templates.design.update', $this->template), $this->design())->assertSessionHasNoErrors();
        $this->actingAs($this->userWith('view acr templates'))->get(route('acr-templates.design', 9999))->assertNotFound();
    }

    public function test_a_designed_form_is_cleaned_and_keyed_by_the_server(): void
    {
        $parts = [
            ['title' => 'Behaviour', 'notes_label' => '', 'items' => [
                ['label' => '  Honesty ', 'kind' => 'grade', 'max' => 99, 'min' => 4, 'direction' => 'x'],   // settings of other kinds are dropped
                ['label' => 'Teamwork', 'kind' => 'grade'],
            ]],
            ['title' => 'Record', 'notes_label' => 'Remarks', 'items' => [
                ['label' => 'Punctuality', 'kind' => 'ratio', 'max' => 30, 'direction' => 'lower', 'unit' => ''],
                ['label' => 'Conduct', 'kind' => 'points', 'min' => -10, 'max' => 20],
            ]],
        ];
        // 2 x 5 + 30 + 20 = 60: the form has to reach 100 first.
        $this->actingAs($this->designer())->put(route('acr-templates.design.update', $this->template), $this->design(['parts' => $parts]))->assertSessionHasErrors('parts');

        $parts[1]['items'][0]['max'] = 70;   // 10 + 70 + 20 = 100
        $this->actingAs($this->designer())->put(route('acr-templates.design.update', $this->template), $this->design(['parts' => $parts]))->assertSessionHasNoErrors();

        $saved = $this->template->fresh()->parts;
        $this->assertSame(['A', 'B'], array_column($saved, 'key'));
        $this->assertSame(['A01', 'A02'], array_column($saved[0]['items'], 'key'));
        $this->assertSame(['B01', 'B02'], array_column($saved[1]['items'], 'key'));
        $this->assertSame(['key' => 'A01', 'label' => 'Honesty', 'kind' => 'grade'], $saved[0]['items'][0]);
        $this->assertEquals(['key' => 'B01', 'label' => 'Punctuality', 'kind' => 'ratio', 'max' => 70, 'direction' => 'lower', 'unit' => 'Days'], $saved[1]['items'][0]);
        $this->assertEquals(['key' => 'B02', 'label' => 'Conduct', 'kind' => 'points', 'min' => -10, 'max' => 20], $saved[1]['items'][1]);
        $this->assertNull($saved[0]['notes_label']);
        $this->assertSame('Remarks', $saved[1]['notes_label']);
        $this->assertSame(['Director', 'Sr. Director / CEO'], $this->template->fresh()->approver_labels);
    }

    public function test_the_designer_rules(): void
    {
        $as = $this->designer();
        $put = fn (array $with) => $this->actingAs($as)->put(route('acr-templates.design.update', $this->template), $this->design($with));
        $form = $this->template->form();

        $scale = $form['grade_scale'];
        $scale[1]['letter'] = 'a';
        $put(['grade_scale' => $scale])->assertSessionHasErrors('grade_scale.1.letter');
        $put(['grade_scale' => [['letter' => 'A', 'label' => 'Only', 'points' => 5]]])->assertSessionHasErrors('grade_scale');
        $put(['grade_scale' => [['letter' => 'A', 'label' => 'x', 'points' => 0], ['letter' => 'B', 'label' => 'y', 'points' => 0]]])->assertSessionHasErrors('grade_scale');

        $parts = $form['parts'];
        $parts[1]['items'][0]['max'] = 0;
        $put(['parts' => $parts])->assertSessionHasErrors('parts.1.items.0.max');

        $parts = $form['parts'];
        $parts[1]['items'][0]['direction'] = 'sideways';
        $put(['parts' => $parts])->assertSessionHasErrors('parts.1.items.0.direction');

        $parts = $form['parts'];
        $parts[1]['items'][3]['min'] = 6;   // the fewest above the most
        $put(['parts' => $parts])->assertSessionHasErrors('parts.1.items.3.min');

        $parts = $form['parts'];
        $parts[0]['items'][0]['kind'] = 'dance';
        $parts[0]['items'][1]['label'] = '';
        $put(['parts' => $parts])->assertSessionHasErrors(['parts.0.items.0.kind', 'parts.0.items.1.label']);

        $put(['parts' => []])->assertSessionHasErrors('parts');
        $put(['recommender_label' => ''])->assertSessionHasErrors('recommender_label');
        $put(['approver_labels' => array_fill(0, 7, 'Director')])->assertSessionHasErrors('approver_labels');

        // Nothing of the above was saved.
        $this->assertSame($form, $this->template->fresh()->form());
    }

    public function test_a_changed_template_reaches_only_the_acrs_started_afterwards(): void
    {
        $before = $this->draft($this->rashed, $this->hrUser());
        $parts = $this->template->form()['parts'];
        $parts[0]['items'][0]['label'] = 'Honesty (renamed)';
        $this->actingAs($this->designer())->put(route('acr-templates.design.update', $this->template), $this->design(['parts' => $parts]))->assertSessionHasNoErrors();

        $after = $this->draft($this->fatema, $this->hrUser());

        $this->assertSame('Honesty / Sincerity / Loyalty', $before->fresh()->form['parts'][0]['items'][0]['label']);
        $this->assertSame('Honesty (renamed)', $after->fresh()->form['parts'][0]['items'][0]['label']);
    }

    public function test_the_templates_list_links_to_the_designer_and_shows_its_form(): void
    {
        $this->actingAs($this->userWith('view acr templates'))->get(route('acr-templates.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('definition.row_link', ['route' => 'acr-templates.design', 'label' => 'Design form'])
                ->where('records.0.form_summary', '2 parts · 17 items · 100 points'));
    }

    public function test_a_template_with_acrs_written_on_it_cannot_be_trashed(): void
    {
        $this->draft($this->rashed, $this->hrUser());

        $this->actingAs($this->userWith('manage acr templates'))->delete(route('acr-templates.destroy', $this->template->id))
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 ACR(s) were written on it'));
        $this->assertNull($this->template->fresh()->deleted_at);
    }

    // ----- the employee's file and the other places ----------------------------------------------------

    public function test_the_personal_file_has_an_acr_tab_only_for_a_role_with_an_acr_permission(): void
    {
        $acr = $this->submitted();

        $this->actingAs($this->userWith('view employees'))->get(route('employees.show', $this->rashed))->assertInertia(fn (Assert $page) => $page->where('acr', null));

        $viewer = $this->userWith('view employees', 'view acr', AcrPermissions::ALL_DEPARTMENTS);
        $this->actingAs($viewer)->get(route('employees.show', ['employee' => $this->rashed->id, 'tab' => 'acr']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'acr')
                ->has('acr.rows', 1)
                ->where('acr.rows.0.id', $acr->id)
                ->where('acr.rows.0.final_grade', 'B. Good')
                ->where('acr.rows.0.status_label', 'Awaiting approval')
                ->where('acr.canCreate', false));

        // Someone authorized for another department sees none of it, and may start none.
        $this->actingAs($this->userWith('view employees', 'view acr', 'appraise acr'))->get(route('employees.show', $this->rashed))
            ->assertInertia(fn (Assert $page) => $page->has('acr.rows', 0)->where('acr.canCreate', false));
        $this->actingAs($this->userWith('view employees', 'view acr', 'appraise acr', AcrPermissions::ALL_DEPARTMENTS))->get(route('employees.show', $this->fatema))
            ->assertInertia(fn (Assert $page) => $page->where('acr.canCreate', true));
    }

    public function test_the_start_page_can_be_opened_from_an_employees_file(): void
    {
        $head = $this->authorized($this->hr);

        $this->actingAs($head)->get(route('acr.create', ['employee' => $this->rashed->id]))
            ->assertInertia(fn (Assert $page) => $page->where('employee.label', 'Rashed Khan (E1)')->has('templates', 1)->where('period.from', now()->year.'-01-01'));
        // An employee the person cannot reach is not filled in.
        $this->actingAs($head)->get(route('acr.create', ['employee' => $this->fatema->id]))->assertInertia(fn (Assert $page) => $page->where('employee', null));
    }

    public function test_the_list_filters_by_status_year_department_and_search(): void
    {
        $hr = $this->hrUser();
        $draft = $this->draft($this->rashed, $hr);
        $other = $this->draft($this->fatema, $hr);
        $this->save($other, $hr, [], 'submit');
        $this->start($this->rashed, $hr, ['period_from' => '2026-01-01', 'period_to' => '2026-12-31']);
        $ids = fn (array $query) => array_column($this->actingAs($hr)->get(route('acr.index', $query))->viewData('page')['props']['rows'], 'id');

        $this->assertCount(3, $ids([]));
        $this->assertSame([$other->id], $ids(['status' => 'submitted']));
        $this->assertContains($draft->id, $ids(['year' => '2025']));
        $this->assertCount(2, $ids(['year' => '2025']));
        $this->assertSame([$other->id], $ids(['department_id' => $this->merch->id]));
        $this->assertCount(2, $ids(['search' => 'rashed']));
        $this->assertSame([$other->id], $ids(['search' => 'E2']));
        $this->assertSame([], $ids(['search' => 'nobody']));
        // A status that does not exist is ignored.
        $this->assertCount(3, $ids(['status' => 'bogus']));
    }

    public function test_the_authorized_persons_are_chosen_by_full_access_only(): void
    {
        $manager = $this->userWith('manage acr');
        $person = $this->userWith('view acr', 'appraise acr');

        $this->actingAs($this->hrUser())->get(route('acr.authorities.index'))->assertForbidden();
        $this->actingAs($this->hrUser())->put(route('acr.authorities.update', $this->hr), ['user_ids' => [$person->id]])->assertForbidden();

        $this->actingAs($manager)->get(route('acr.authorities.index'))->assertInertia(fn (Assert $page) => $page
            ->has('departments', 2)->where('departments.0.user_ids', [])->has('users'));

        // Before: the person reaches nobody. After: Human Resources.
        $this->assertSame([], $this->actingAs($person)->getJson(route('acr.lookup'))->json());
        $this->actingAs($manager)->put(route('acr.authorities.update', $this->hr), ['user_ids' => [$person->id]])->assertSessionHasNoErrors();
        $this->assertSame(['Rashed Khan (E1)'], array_column($this->actingAs($person)->getJson(route('acr.lookup'))->json(), 'label'));

        // And taken away again.
        $this->actingAs($manager)->put(route('acr.authorities.update', $this->hr), ['user_ids' => []])->assertSessionHasNoErrors();
        $this->assertSame([], $this->actingAs($person)->getJson(route('acr.lookup'))->json());
    }

    public function test_the_authorized_persons_must_be_real_people_listed_once(): void
    {
        $manager = $this->userWith('manage acr');
        $person = $this->userWith('view acr');

        $this->actingAs($manager)->put(route('acr.authorities.update', $this->hr), ['user_ids' => [99999]])->assertSessionHasErrors('user_ids.0');
        $this->actingAs($manager)->put(route('acr.authorities.update', $this->hr), ['user_ids' => [$person->id, $person->id]])->assertSessionHasErrors('user_ids.1');
        $this->actingAs($manager)->put(route('acr.authorities.update', $this->hr), [])->assertSessionHasErrors('user_ids');
        $this->assertSame(0, $this->hr->acrAuthorities()->count());
    }

    public function test_the_role_matrix_lists_the_acr_permissions(): void
    {
        $page = $this->actingAs($this->userWith('manage roles'))->get(route('roles.index'))->viewData('page')['props'];
        $group = collect($page['employeeInformation'])->firstWhere('label', 'ACR (Performance Appraisal)');

        $this->assertSame(['view acr', 'appraise acr', 'approve acr', 'delete acr', 'reopen acr'], array_column($group['actions'], 'permission'));
        $this->assertSame('manage acr', $group['manage']);
        $this->assertSame(['acr all departments'], array_column($group['extras'], 'permission'));
        foreach (AcrPermissions::names() as $name) {
            $this->assertTrue(Permission::where('name', $name)->exists(), $name);
        }
    }

    public function test_the_print_page_and_the_view_page_carry_the_whole_form(): void
    {
        $acr = $this->submitted();
        $hr = $this->hrUser();

        $this->actingAs($hr)->get(route('acr.print', $acr))->assertInertia(fn (Assert $page) => $page
            ->component('Acr/Print')->where('acr.company', 'Clifton Group')->where('acr.score.total', 88.08)->where('acr.score.grade', 'B. Good'));
        $this->actingAs($hr)->get(route('acr.show', $acr))->assertInertia(fn (Assert $page) => $page
            ->component('Acr/Show')
            ->where('acr.status_label', 'Awaiting approval')
            ->where('acr.period', ['from' => '01-01-2025', 'to' => '31-12-2025'])
            ->where('acr.recommend_increment', true)
            ->where('acr.proposed_increment', '10%')
            ->where('acr.entries.A01.grade', 'A')
            ->has('history', 2));
    }
}
