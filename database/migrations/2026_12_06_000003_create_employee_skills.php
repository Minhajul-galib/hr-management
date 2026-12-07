<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skills of an employee, shown with Experience on the "Experience & Skills" tab: what the skill is, the year it was
 * achieved, and how good the person is at it. Everything but the name may be empty (the old records may not know it).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employee_skills')) {
            return;
        }

        Schema::create('employee_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedSmallInteger('achieved_year')->nullable();
            // beginner / intermediate / advanced / expert (EmployeeSkill::LEVELS)
            $table->string('level', 20)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_skills');
    }
};
