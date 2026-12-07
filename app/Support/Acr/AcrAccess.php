<?php

namespace App\Support\Acr;

use App\Models\AcrAppraisal;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which employees, and which ACRs, a person can reach.
 *
 * HR (`acr all departments`) and full access (`manage acr`) reach everyone. Anyone else reaches the departments they
 * are an authorized person of (table `acr_authorities`, set on ACR > Authorized persons): for a new ACR, the employees
 * who work there now; for ACRs already written, the ones written for that department (an ACR keeps the department the
 * employee was in, so a transfer does not hand last year's ACR to the new department head).
 *
 * Nobody writes or approves their own ACR (an employee linked to the person's login).
 */
final class AcrAccess
{
    public static function seesAll(?User $user): bool
    {
        return (bool) $user?->canAny([AcrPermissions::ALL_DEPARTMENTS, AcrPermissions::MANAGE]);
    }

    /** The departments the person is an authorized person of. @return list<int> */
    public static function departmentIds(User $user): array
    {
        return DB::table('acr_authorities')->where('user_id', $user->id)->pluck('department_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param  Builder<Employee>  $query */
    public static function scopeEmployees(Builder $query, User $user): Builder
    {
        return self::seesAll($user) ? $query : $query->whereIn('department_id', self::departmentIds($user));
    }

    /** @param  Builder<AcrAppraisal>  $query */
    public static function scopeAppraisals(Builder $query, User $user): Builder
    {
        return self::seesAll($user) ? $query : $query->whereIn('department_id', self::departmentIds($user));
    }

    /** Whether the person may start an ACR for this employee (where the employee works now). */
    public static function reachesEmployee(User $user, Employee $employee): bool
    {
        return self::seesAll($user) || in_array((int) $employee->department_id, self::departmentIds($user), true);
    }

    /** Whether the person may see this ACR (the department it was written for). */
    public static function reachesAppraisal(User $user, AcrAppraisal $appraisal): bool
    {
        return self::seesAll($user) || in_array((int) $appraisal->department_id, self::departmentIds($user), true);
    }

    /** The employee is the person themself (their own login is linked to the employee). */
    public static function isSelf(User $user, ?Employee $employee): bool
    {
        return $employee !== null && $employee->user_id !== null && (int) $employee->user_id === (int) $user->id;
    }
}
