<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\User;
use App\Support\Acr\AcrPermissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ACR > Authorized persons: who writes each department's ACRs (its department head, or someone of HR for it). A person
 * listed here reaches that department's employees and ACRs; what they may do there is their role's ACR permissions.
 * Needs `manage acr`. See App\Support\Acr\AcrAccess.
 */
class AcrAuthorityController extends Controller
{
    public function index(): Response
    {
        $users = User::query()->orderBy('name')->get(['id', 'name', 'email']);

        return Inertia::render('Acr/Authorities', [
            'departments' => Department::query()->with('acrAuthorities:id,name')->orderBy('name')->get(['id', 'code', 'name'])->map(fn (Department $d) => [
                'id' => $d->id,
                'code' => $d->code,
                'name' => $d->name,
                'user_ids' => $d->acrAuthorities->pluck('id')->all(),
            ])->values(),
            'users' => $users->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                // Listed for a department, but the role cannot write ACRs yet: the page says so.
                'can_appraise' => AcrPermissions::allows($u, 'appraise'),
                'all_departments' => $u->canAny([AcrPermissions::ALL_DEPARTMENTS, AcrPermissions::MANAGE]),
            ])->values(),
        ]);
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $data = $request->validate([
            'user_ids' => ['present', 'array', 'max:20'],
            'user_ids.*' => ['integer', 'distinct', Rule::exists('users', 'id')->whereNull('deleted_at')],
        ], ['user_ids.*.exists' => 'Choose people from the list.']);

        $department->acrAuthorities()->sync($data['user_ids']);

        $count = count($data['user_ids']);

        return back()->with('success', $count
            ? "{$department->name}: {$count} authorized ".($count === 1 ? 'person' : 'persons').' saved.'
            : "{$department->name} has no authorized person now.");
    }
}
