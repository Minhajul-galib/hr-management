<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * The Add Employee / Edit Employee form. Existing installs never re-run the seeder, so the two
     * permissions are created here. The Super System Admin and the Editor (who enters the data) get
     * them; any other role is ticked in Role Management.
     */
    private const NAMES = ['create employees', 'edit employees'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::NAMES as $name) {
            Permission::findOrCreate($name);
        }

        Role::where('name', 'Super System Admin')->first()?->givePermissionTo(self::NAMES);
        Role::where('name', 'Editor')->first()?->givePermissionTo(self::NAMES);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::NAMES)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
