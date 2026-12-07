<?php

namespace App\Support\Acr;

use App\Models\User;

/**
 * Who may do what with ACRs (the yearly Performance Appraisal of an employee), under Employee Information.
 *
 * Ticked one by one in Role Management's matrix:
 *  - `view acr`      see the ACRs of the employees the person can reach (below);
 *  - `appraise acr`  write an ACR as the authorized person (department head or HR): start one, fill it in, recommend
 *                    (submit) it;
 *  - `approve acr`   record the board's decision: approve a recommended ACR, or send it back for correction;
 *  - `delete acr`    delete an ACR that is still a draft;
 *  - `reopen acr`    open an approved ACR again for correction.
 *
 * Which employees: everyone for a role given `acr all departments` (HR); otherwise the employees of the departments the
 * person is an authorized person of (ACR > Authorized persons). `manage acr` is full access: every action above, every
 * department, and choosing the authorized persons.
 *
 * Route middleware, the controllers and the role matrix all read the names from here, so they agree.
 */
final class AcrPermissions
{
    /** Actions whose permission is "{action} acr". */
    public const ACTIONS = ['view', 'appraise', 'approve', 'delete', 'reopen'];

    /** Every department, not only the ones the person is authorized for. */
    public const ALL_DEPARTMENTS = 'acr all departments';

    /** Full access. */
    public const MANAGE = 'manage acr';

    public static function permission(string $action): string
    {
        return "{$action} acr";
    }

    /** @return list<string> */
    public static function allowing(string $action): array
    {
        return [self::permission($action), self::MANAGE];
    }

    public static function middleware(string $action): string
    {
        return 'permission:'.implode('|', self::allowing($action));
    }

    /** Any ACR permission opens the module. @return list<string> */
    public static function opening(): array
    {
        return self::names();
    }

    /** @return list<string> */
    public static function names(): array
    {
        return [...array_map(self::permission(...), self::ACTIONS), self::ALL_DEPARTMENTS, self::MANAGE];
    }

    public static function allows(?User $user, string $action): bool
    {
        return (bool) $user?->canAny(self::allowing($action));
    }

    public static function manages(?User $user): bool
    {
        return (bool) $user?->can(self::MANAGE);
    }
}
