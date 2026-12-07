<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\DesignationCategory;
use App\Support\MasterData\MasterDataRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The "Ladder set" page, opened from Departments. Which ladder of job titles each department
 * follows is set here by dragging the department into a designation category (Merchandising,
 * Machine Operators, General, ...). This is the same idea as Designations > Categories set,
 * the other way round: there, designations are arranged into categories; here, departments are.
 *
 * Unlike a designation, a department follows at most ONE ladder (departments.designation_category_id),
 * so a department is a card that lives in one box only: dragging it into another category moves it,
 * and dragging it back to the "No ladder yet" list clears it. Nothing is ordered inside a box —
 * departments are always listed by code — so a drag within the same box saves nothing.
 *
 * It follows the departments permissions: the page opens for anyone who may open Departments,
 * and a drag needs `edit departments` (or full access).
 */
class DepartmentLadderController extends Controller
{
    /** The page: every category with the departments following it, and those following none. */
    public function index(Request $request): Response
    {
        return Inertia::render('MasterData/Departments/LadderSet', [
            'categories' => $this->overview(),
            'unassigned' => $this->departments(fn (Builder $query) => $query->whereNull('designation_category_id')),
            'can' => ['edit' => $request->user()->canAny(MasterDataRegistry::allowing('departments', 'edit'))],
        ]);
    }

    /**
     * Every ladder with the departments that follow it. Each also carries how many job titles the
     * ladder holds, since a department pointed at an empty ladder would offer no designation.
     *
     * @return list<array<string, mixed>>
     */
    private function overview(): array
    {
        return DesignationCategory::query()
            ->withCount('designations')
            ->orderBy('id')->get()
            ->map(fn (DesignationCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'color' => $category->color(),
                'designations_count' => $category->designations_count,
                'departments' => $this->departments(
                    fn (Builder $query) => $query->where('designation_category_id', $category->getKey()),
                ),
            ])->all();
    }

    /**
     * Departments as the page shows them, by code. Those in the Trash are left out: they are not
     * on the page, so a drag never touches them and they keep the ladder they had.
     *
     * @param  \Closure(Builder): Builder  $scope
     * @return list<array<string, mixed>>
     */
    private function departments(\Closure $scope): array
    {
        return Department::query()
            ->tap($scope)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'short_name', 'is_active'])
            ->map(fn (Department $department) => [
                'id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
                'short_name' => $department->short_name,
                'is_active' => $department->is_active,
            ])->all();
    }

    /**
     * The ladder one department follows, after a drag: the category it was dropped into, or null
     * when it was dragged back out to "No ladder yet". One drag moves one department, so the page
     * sends just that department.
     */
    public function update(Request $request, Department $department): RedirectResponse
    {
        $data = $request->validate([
            'designation_category_id' => ['present', 'nullable', 'integer', Rule::exists('designation_categories', 'id')],
        ], [
            'designation_category_id.exists' => 'That category no longer exists. Reload the page.',
        ]);

        $department->update(['designation_category_id' => $data['designation_category_id']]);

        return back(fallback: route('departments.ladder-set'));
    }
}
