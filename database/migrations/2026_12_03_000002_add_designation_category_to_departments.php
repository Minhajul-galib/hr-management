<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which ladder of job titles a department follows: Merchandising, General, Machine Operators, ...
 * (see the Categories set page). A designation can belong to several categories, so an employee's
 * category is not read off their designation any more — it comes from their department.
 *
 * Nullable: a department need not follow a ladder, and the categories are arranged by the user.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('departments', 'designation_category_id')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table) {
            $table->foreignId('designation_category_id')->nullable()->after('code')
                ->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('departments', 'designation_category_id')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('designation_category_id');
        });
    }
};
