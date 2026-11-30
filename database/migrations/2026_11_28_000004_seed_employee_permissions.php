<?php

use App\Support\Employees\EmployeePermissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Existing installs never re-run the seeder, so the employee permissions are created here. The
     * Super System Admin gets all of them; the Editor (who enters the data) gets view, import and
     * manage. The two sensitive ones, identification (NID ...) and salary, are given to nobody else:
     * tick them per role in Role Management.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (EmployeePermissions::names() as $name) {
            Permission::findOrCreate($name);
        }

        Role::where('name', 'Super System Admin')->first()?->givePermissionTo(EmployeePermissions::names());
        Role::where('name', 'Editor')->first()?->givePermissionTo(EmployeePermissions::actionNames());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', EmployeePermissions::names())->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
