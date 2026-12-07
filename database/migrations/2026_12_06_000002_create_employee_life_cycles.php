<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The life cycle: what happened to an employee AFTER joining the company (the label is the company's own,
 * "Clifton Life Cycle" until it is renamed in System Settings). Experience is the other kind of history: where
 * the person worked BEFORE joining.
 *
 * Each row is a stage that has ended: the post the employee held from one date to another, and how they moved
 * on (promotion, transfer ...). The stage they are in NOW is not stored here: it is the employee's own current
 * designation, department, section, unit and grade, starting the day after the last row ended (or at the
 * joining date), so it is always there and can never disagree with the personal file.
 *
 * Masters are linked by id and restricted, as on `employees`; every one may be empty, since the old system
 * may not know them all.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_life_cycles')) {
            return;
        }

        Schema::create('employee_life_cycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('from_date');
            $table->date('to_date');
            $table->foreignId('designation_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained()->restrictOnDelete();
            // How the stage ended: promotion | transfer | demotion | other
            $table->string('ended_by', 20)->nullable();
            $table->string('remarks')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['employee_id', 'from_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_life_cycles');
    }
};
