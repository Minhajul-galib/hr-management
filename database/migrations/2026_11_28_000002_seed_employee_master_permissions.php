<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** The permission name of each new master (see MasterDataRegistry); all have Excel import and export. */
    private const MASTERS = ['sections', 'cost centers', 'employee categories', 'employment types'];

    private const ACTIONS = ['view', 'create', 'edit', 'delete', 'import', 'export', 'manage'];

    /**
     * Existing installs never re-run the seeder, so the new masters' permissions are created here and
     * given to the Super System Admin and to the Editor (who enters all master data). Which other roles
     * may see or change them is set in Role Management's permission matrix.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $names = $this->names();
        foreach ($names as $name) {
            Permission::findOrCreate($name);
        }

        Role::where('name', 'Super System Admin')->first()?->givePermissionTo($names);
        Role::where('name', 'Editor')->first()?->givePermissionTo($names);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', $this->names())->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** @return list<string> */
    private function names(): array
    {
        $names = [];
        foreach (self::MASTERS as $master) {
            foreach (self::ACTIONS as $action) {
                $names[] = "{$action} {$master}";
            }
        }

        return $names;
    }
};
