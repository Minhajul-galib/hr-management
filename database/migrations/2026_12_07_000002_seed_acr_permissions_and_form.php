<?php

use App\Support\Acr\AcrPaperForm;
use App\Support\Acr\AcrPermissions;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Existing installs never re-run the seeder, so the ACR permissions are created here (the Super System Admin
     * gets them all; every other role is ticked in Role Management), and the company's paper form is added as the
     * first ACR template. The test suite starts without that template: tests make their own.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (AcrPermissions::names() as $name) {
            Permission::findOrCreate($name);
        }
        Role::where('name', 'Super System Admin')->first()?->givePermissionTo(AcrPermissions::names());

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if (! app()->runningUnitTests()) {
            AcrPaperForm::install();
        }
    }

    public function down(): void
    {
        Permission::whereIn('name', AcrPermissions::names())->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        AcrPaperForm::remove();
    }
};
