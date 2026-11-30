<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The four lookup lists the Employee Personal File points to: sections (inside a department),
 * cost centers, employee categories (Officer / Staff / Worker ...) and employment types
 * (Full Time / Part Time ...). Like every other master each is identified by a unique code,
 * keeps its code in the Trash, and is what an employee will link to by code later.
 *
 * Employee categories are NOT the designation categories (Merchandising, General ...); those stay
 * on designations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->foreignId('department_id')->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            // The same section name may exist in two departments, never twice in one.
            $table->unique(['department_id', 'name']);
        });

        foreach (['cost_centers', 'employee_categories', 'employment_types'] as $name) {
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name')->unique();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employment_types');
        Schema::dropIfExists('employee_categories');
        Schema::dropIfExists('cost_centers');
        Schema::dropIfExists('sections');
    }
};
