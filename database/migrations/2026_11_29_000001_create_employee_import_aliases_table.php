<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the person importing employees decided a piece of text means: "Sr. Executive" in the old system is
 * the designation "Senior Executive". Remembered so the next file, or the next batch of the same file,
 * needs no second decision. `alias` is the text as the matcher normalises it; `target_id` is the master
 * record (a section's `scope_id` is its department, since section names repeat between departments).
 * No foreign key: it points into a different table per `field`; a target that is gone is ignored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_import_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('field', 30); // department, designation, section, unit, cost_center, grade, ...
            $table->unsignedBigInteger('scope_id')->default(0);
            $table->string('alias');
            $table->string('original')->nullable(); // the text as first written, for showing it back
            $table->unsignedBigInteger('target_id');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['field', 'scope_id', 'alias']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_import_aliases');
    }
};
