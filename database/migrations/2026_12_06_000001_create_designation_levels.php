<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Levels: the rungs designations are ranked into (1st, 2nd, 3rd ... or whatever the company calls
 * them, such as "Top Management"). The user adds and names them on the Level set page and puts them
 * in order by dragging; `position` is that order, 1 upwards, and decides which is 1st, 2nd, 3rd.
 *
 * Every designation sits in one level, so the level is a column on the designation. It is empty
 * until the designation is dragged into a level, and a level that is deleted just lets go of its
 * designations (they return to "No level yet").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('designation_levels')) {
            Schema::create('designation_levels', function (Blueprint $table) {
                $table->id();
                $table->string('name', 100)->unique();
                $table->unsignedInteger('position')->default(0);
                $table->timestamps();

                $table->index('position');
            });
        }

        if (! Schema::hasColumn('designations', 'designation_level_id')) {
            Schema::table('designations', function (Blueprint $table) {
                $table->foreignId('designation_level_id')->nullable()->after('serial')
                    ->constrained('designation_levels')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('designations', 'designation_level_id')) {
            Schema::table('designations', function (Blueprint $table) {
                $table->dropConstrainedForeignId('designation_level_id');
            });
        }

        Schema::dropIfExists('designation_levels');
    }
};
