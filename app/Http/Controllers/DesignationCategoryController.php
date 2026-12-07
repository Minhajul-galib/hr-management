<?php

namespace App\Http\Controllers;

use App\Models\Designation;
use App\Models\DesignationCategory;
use App\Support\MasterData\MasterDataRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The "Categories set" page, opened from Designations. The company's kinds of designation
 * (Merchandising, Machine Operators, General, ...) are made here and filled by dragging
 * designations in from the master list beside them. Dragging up and down inside a category
 * sets its order, and the same designation may be dropped into as many categories as needed.
 *
 * Categories follow the designations permissions: store = create, update and the arrangement =
 * edit, destroy = delete. A category holding designations can still be deleted (the designations
 * stay in the master list), but not one a department follows.
 */
class DesignationCategoryController extends Controller
{
    /** Most designations one category may hold. */
    private const MAX_MEMBERS = 2000;

    /** The page: the categories with what is in them, and the whole master list to drag from. */
    public function index(Request $request): Response
    {
        $can = fn (string $action) => $request->user()->canAny(MasterDataRegistry::allowing('designations', $action));

        return Inertia::render('MasterData/Designations/CategorySet', [
            'categories' => $this->overview(),
            // The master list, in its own order, exactly as the Designations table shows it.
            'designations' => Designation::query()->orderBy('serial')->orderBy('code')
                ->get(['id', 'code', 'title', 'serial', 'is_active'])
                ->map(fn (Designation $d) => [
                    'id' => $d->id,
                    'code' => $d->code,
                    'title' => $d->title,
                    'serial' => $d->serial,
                    'is_active' => $d->is_active,
                ])->all(),
            'can' => ['create' => $can('create'), 'edit' => $can('edit'), 'delete' => $can('delete')],
        ]);
    }

    /**
     * Every category with the designations dragged into it, in their order.
     *
     * @return list<array<string, mixed>>
     */
    private function overview(): array
    {
        return DesignationCategory::with('designations:id,code,title,is_active')
            ->withCount('departments')
            ->orderBy('id')->get()
            ->map(fn (DesignationCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'color' => $category->color(),
                'departments_count' => $category->departments_count,
                'designations' => $category->designations->map(fn (Designation $d) => [
                    'id' => $d->id,
                    'code' => $d->code,
                    'title' => $d->title,
                    'is_active' => $d->is_active,
                ])->all(),
            ])->all();
    }

    public function store(Request $request): RedirectResponse
    {
        $name = $this->name($request, null);

        DesignationCategory::create(['name' => $name]);

        return redirect()->route('designations.category-set')->with('success', "Category \"{$name}\" added. Drag designations into it.");
    }

    public function update(Request $request, DesignationCategory $category): RedirectResponse
    {
        $name = $this->name($request, $category->id);

        $category->update(['name' => $name]);

        return redirect()->route('designations.category-set')->with('success', "Category \"{$name}\" updated.");
    }

    /**
     * What a category holds, after a drag: the designations in it, in order. Dropping one in,
     * taking one out and moving one up or down all send the category's whole list.
     */
    public function arrange(Request $request, DesignationCategory $category): RedirectResponse
    {
        $data = $request->validate([
            'designation_ids' => ['present', 'array', 'max:'.self::MAX_MEMBERS],
            'designation_ids.*' => ['integer', 'distinct', Rule::exists('designations', 'id')->whereNull('deleted_at')],
        ], [
            'designation_ids.max' => 'A category holds at most '.number_format(self::MAX_MEMBERS).' designations.',
            'designation_ids.*.distinct' => 'A designation can only be once in the same category.',
        ]);

        // Its place in this category is where it was dropped: 1, 2, 3 ... from the top.
        $members = [];
        foreach (array_values($data['designation_ids']) as $index => $id) {
            $members[(int) $id] = ['serial' => $index + 1];
        }

        // A designation in the Trash is not on the page, so this drag says nothing about it:
        // it keeps its place here and comes back with it when it is restored.
        $trashed = DB::table('designation_category_designation as member')
            ->join('designations as designation', 'designation.id', '=', 'member.designation_id')
            ->where('member.designation_category_id', $category->getKey())
            ->whereNotNull('designation.deleted_at')
            ->pluck('member.serial', 'member.designation_id');
        foreach ($trashed as $id => $serial) {
            $members[(int) $id] ??= ['serial' => (int) $serial];
        }

        DB::transaction(fn () => $category->designations()->sync($members));

        return back(fallback: route('designations.category-set'));
    }

    public function destroy(DesignationCategory $category): RedirectResponse
    {
        $back = redirect()->route('designations.category-set');

        // Deleting only unmakes the arrangement; the designations stay in the master list. What
        // cannot go is a category a department follows, which would quietly leave it without a ladder.
        $departments = $category->departments()->withTrashed()->count();
        if ($departments > 0) {
            return $back->with('error', "The category \"{$category->name}\" cannot be deleted because {$departments} department(s) follow it. Point them at another category first.");
        }

        $held = $category->designations()->count();
        $category->delete();

        $note = $held > 0 ? " Its {$held} designation(s) are still in the master list." : '';

        return $back->with('success', "Category \"{$category->name}\" deleted.{$note}");
    }

    /** The category's name: needed, and not another category's (ignoring case). */
    private function name(Request $request, ?int $ignore): string
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                function (string $attribute, mixed $value, \Closure $fail) use ($ignore) {
                    $taken = is_string($value) && DesignationCategory::query()
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)))])
                        ->when($ignore, fn ($q) => $q->whereKeyNot($ignore))
                        ->exists();
                    if ($taken) {
                        $fail('Another category already has this name.');
                    }
                },
            ],
        ], [
            'name.required' => 'Give the category a name, e.g. Merchandising.',
        ]);

        return trim(preg_replace('/\s+/u', ' ', $data['name']));
    }
}
