<?php

namespace App\Support\Employees;

use App\Models\User;

/**
 * Who may do what in Employee Information.
 *
 * Ticked one by one in Role Management's matrix: `view employees`, `import employees`,
 * `create employees` (the Add Employee form), `edit employees`, and the two kinds of information
 * that are hidden unless a role is given them: `view employee identification` (NID, birth
 * certificate, passport, TIN, driving license) and `view employee salary`.
 * `manage employees` is full access and stands in for the action permissions (view, import, create,
 * edit, and the delete / export that later steps add), but NOT for the two sensitive ones: those are
 * always ticked on purpose. A role without `view employee identification` does not see those fields
 * on the form either, and saving the form never changes them.
 *
 * Route middleware, the controller and the role matrix all read the names from here, so they agree.
 */
final class EmployeePermissions
{
    /** Actions whose permission is "{action} employees". */
    public const ACTIONS = ['view', 'import', 'create', 'edit'];

    public const IDENTIFICATION = 'view employee identification';

    public const SALARY = 'view employee salary';

    /** Full access to the actions above. */
    public const MANAGE = 'manage employees';

    public static function permission(string $action): string
    {
        return "{$action} employees";
    }

    /**
     * The permissions that let someone do $action: its own, or full access.
     *
     * @return list<string>
     */
    public static function allowing(string $action): array
    {
        return [self::permission($action), self::MANAGE];
    }

    public static function middleware(string $action): string
    {
        return 'permission:'.implode('|', self::allowing($action));
    }

    /** The permissions that open the add / edit form (and its manager search): any of create or edit. @return list<string> */
    public static function allowingForm(): array
    {
        return [...self::allowing('create'), ...self::allowing('edit')];
    }

    /** Any employee permission that opens the module. @return list<string> */
    public static function opening(): array
    {
        return self::actionNames();
    }

    /** `view employees`, `import employees`, `create employees`, `edit employees`, `manage employees`. @return list<string> */
    public static function actionNames(): array
    {
        return [...array_map(self::permission(...), self::ACTIONS), self::MANAGE];
    }

    /** Every employee permission. @return list<string> */
    public static function names(): array
    {
        return [...self::actionNames(), self::IDENTIFICATION, self::SALARY];
    }

    public static function allows(?User $user, string $action): bool
    {
        return (bool) $user?->canAny(self::allowing($action));
    }

    public static function mayViewIdentification(?User $user): bool
    {
        return (bool) $user?->can(self::IDENTIFICATION);
    }

    public static function mayViewSalary(?User $user): bool
    {
        return (bool) $user?->can(self::SALARY);
    }
}
