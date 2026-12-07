<?php

namespace App\Http\Controllers;

use App\Models\Designation;
use App\Models\DesignationLevel;
use App\Support\MasterData\MasterDataRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The "Level set" page, opened from Designations. The company's levels are made here (1st, 2nd,
 * 3rd ... or "Top Management", "Senior Staff", whatever it calls them), put in order by dragging,
 * and every designation is dragged into the one level it belongs to.
 *
 * A designation has only ONE level (designations.designation_level_id), so a drag moves it: into
 * another level, or back to "No level yet" to clear it. Inside a level the designations keep the
 * master list's own serial order, so nothing is ordered by hand there. What IS ordered by hand is
 * the levels themselves: their position is what makes one 1st and the next 2nd.
 *
 * It follows the designations permissions, as Categories set does: store = create, update, reorder
 * and assign = edit, destroy = delete. Deleting a level only lets go of its designations.
 */
class DesignationLevelController extends Controller
{
    /** The page: the levels in order with what is in them, and the designations with no level yet. */
    public function index(Request $request): Response
    {
        $can = fn (string $action) => $request->user()->canAny(MasterDataRegistry::allowing('designations', $action));

        return Inertia::render('MasterData/Designations/LevelSet', [
            'levels' => $this->overview(),
            'unassigned' => $this->designations(Designation::query()->whereNull('designation_level_id')),
            'can' => ['create' => $can('create'), 'edit' => $can('edit'), 'delete' => $can('delete')],
        ]);
    }

    /**
     * Every level, 1st first, with the designations in it. One query for all the members.
     *
     * @return list<array<string, mixed>>
     */
    private function overview(): array
    {
        $members = Designation::query()
            ->whereNotNull('designation_level_id')
            ->orderBy('serial')->orderBy('code')
            ->get(['id', 'code', 'title', 'serial', 'is_active', 'designation_level_id'])
            ->groupBy('designation_level_id');

        return DesignationLevel::query()->orderBy('position')->orderBy('id')->get()
            ->map(fn (DesignationLevel $level) => [
                'id' => $level->id,
                'name' => $level->name,
                'position' => $level->position,
                'color' => $level->color(),
                'designations' => $this->shape($members->get($level->id, collect())),
            ])->all();
    }

    /**
     * Designations as the page shows them, in the master list's order. Those in the Trash are left
     * out: they are not on the page, so nothing here touches them and they keep their level.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Designation>  $query
     * @return list<array<string, mixed>>
     */
    private function designations($query): array
    {
        return $this->shape($query->orderBy('serial')->orderBy('code')->get(['id', 'code', 'title', 'serial', 'is_active']));
    }

    /** @param  iterable<Designation>  $designations */
    private function shape(iterable $designations): array
    {
        return collect($designations)->map(fn (Designation $d) => [
            'id' => $d->id,
            'code' => $d->code,
            'title' => $d->title,
            'serial' => $d->serial,
            'is_active' => $d->is_active,
        ])->values()->all();
    }

    /** A new level goes last: it is the next of 1st, 2nd, 3rd ... */
    public function store(Request $request): RedirectResponse
    {
        $name = $this->name($request, null);

        DB::transaction(function () use ($name) {
            DesignationLevel::create(['name' => $name, 'position' => (int) DesignationLevel::query()->max('position') + 1]);
        });

        return redirect()->route('designations.level-set')->with('success', "Level \"{$name}\" added. Drag designations into it.");
    }

    public function update(Request $request, DesignationLevel $level): RedirectResponse
    {
        $name = $this->name($request, $level->id);

        $level->update(['name' => $name]);

        return redirect()->route('designations.level-set')->with('success', "Level \"{$name}\" updated.");
    }

    /**
     * The levels' order, after one is dragged to a new place. The page sends all of them, 1st first,
     * so the order is whole or not saved at all: a list that is not the levels as they are now (one was
     * added or deleted meanwhile) is refused rather than half applied.
     */
    public function reorder(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'level_ids' => ['required', 'array', 'min:1'],
            'level_ids.*' => ['integer', 'distinct'],
        ]);

        $ids = array_map('intval', $data['level_ids']);
        $current = DesignationLevel::query()->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (count($ids) !== count($current) || array_diff($ids, $current) || array_diff($current, $ids)) {
            throw ValidationException::withMessages([
                'level_ids' => 'The levels have changed since this page was opened. Reload it and try again.',
            ]);
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids as $index => $id) {
                DesignationLevel::query()->whereKey($id)->update(['position' => $index + 1]);
            }
        });

        return back(fallback: route('designations.level-set'));
    }

    /**
     * The level one designation is in, after a drag: the level it was dropped into, or null when it
     * was dragged back to "No level yet". One drag moves one designation, so the page sends just that one.
     */
    public function assign(Request $request, Designation $designation): RedirectResponse
    {
        $data = $request->validate([
            'designation_level_id' => ['present', 'nullable', 'integer', Rule::exists('designation_levels', 'id')],
        ], [
            'designation_level_id.exists' => 'That level no longer exists. Reload the page.',
        ]);

        $designation->update(['designation_level_id' => $data['designation_level_id']]);

        return back(fallback: route('designations.level-set'));
    }

    /**
     * Deleting a level only unmakes the rung: its designations are still in the master list, back in
     * "No level yet" (the database lets them go), and the levels after it each move up one.
     */
    public function destroy(DesignationLevel $level): RedirectResponse
    {
        $held = $level->designations()->count();

        DB::transaction(function () use ($level) {
            $level->delete();

            // 1, 2, 3 ... again, with no gap where the level was.
            DesignationLevel::query()->orderBy('position')->orderBy('id')->get()
                ->each(function (DesignationLevel $remaining, int $index) {
                    if ($remaining->position !== $index + 1) {
                        $remaining->update(['position' => $index + 1]);
                    }
                });
        });

        $note = $held > 0 ? " Its {$held} designation(s) are still in the master list, with no level yet." : '';

        return redirect()->route('designations.level-set')->with('success', "Level \"{$level->name}\" deleted.{$note}");
    }

    /** The level's name: needed, and not another level's (ignoring case). */
    private function name(Request $request, ?int $ignore): string
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:100',
                function (string $attribute, mixed $value, \Closure $fail) use ($ignore) {
                    $taken = is_string($value) && DesignationLevel::query()
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)))])
                        ->when($ignore, fn ($q) => $q->whereKeyNot($ignore))
                        ->exists();
                    if ($taken) {
                        $fail('Another level already has this name.');
                    }
                },
            ],
        ], [
            'name.required' => 'Give the level a name, e.g. 1st Level or Top Management.',
        ]);

        return trim(preg_replace('/\s+/u', ' ', $data['name']));
    }
}
