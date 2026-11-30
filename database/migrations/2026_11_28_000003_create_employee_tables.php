<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Employee Personal File. `employees` holds the current values (so the list can be searched and
 * paged fast); what has several rows or sensitive content lives in its own table.
 *
 * Only the employee code and the name are NOT NULL in the database. Which other fields an import or
 * form must have ("important") is decided in code (App\Support\Employees\EmployeeSheets), so that
 * can change without a migration. Every link to a master is by id here, and by code in an import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            // Generated: EMP-<joining year>-<id>. The code below is the ERP's own and is the import key.
            $table->string('employee_id', 30)->nullable()->unique();
            $table->string('employee_code', 50)->unique();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();

            $table->string('full_name');
            $table->string('name_bn')->nullable();
            $table->string('father_name')->nullable();
            $table->string('mother_name')->nullable();
            $table->string('photo_path')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 10)->nullable();
            $table->string('blood_group', 5)->nullable();
            $table->string('marital_status', 15)->nullable();
            $table->string('religion', 50)->nullable();
            $table->string('nationality', 60)->nullable();

            $table->foreignId('designation_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('section_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('cost_center_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('grade_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('employee_category_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('employment_type_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('reporting_to_id')->nullable()->constrained('employees')->nullOnDelete();

            $table->string('employment_nature', 20)->nullable(); // probation | permanent | contract
            $table->date('joining_date')->nullable();
            $table->date('confirmation_date')->nullable();
            $table->string('status', 20)->default('active'); // active | inactive | resigned | terminated | retired

            $table->timestamp('hr_verified_at')->nullable();
            $table->foreignId('hr_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('admin_verified_at')->nullable();
            $table->foreignId('admin_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('department_id');
            $table->index('designation_id');
            $table->index('unit_id');
            $table->index('full_name');
        });

        // "E125" and "e125" are the same employee.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('create unique index employees_employee_code_lower_unique on employees (lower(employee_code))');
        }

        // Sensitive numbers, one row per employee, so who may see them is decided in one place.
        Schema::create('employee_identifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('nid_no', 50)->nullable()->index();
            $table->string('birth_certificate_no', 50)->nullable();
            $table->string('passport_no', 50)->nullable();
            $table->string('tin_no', 50)->nullable();
            $table->string('driving_license_no', 50)->nullable();
            $table->timestamps();
        });

        Schema::create('employee_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('type', 15); // present | permanent
            $table->string('village_road')->nullable();
            $table->string('post_office')->nullable();
            $table->string('police_station')->nullable();
            $table->string('district')->nullable();
            $table->string('country')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'type']);
        });

        // Parents' details, spouse, children, and anyone named as a nominee (a flag on the person).
        Schema::create('employee_family_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('relation', 20); // father | mother | spouse | child | other
            $table->string('name');
            $table->string('occupation')->nullable();
            $table->string('mobile', 30)->nullable();
            $table->string('nid_no', 50)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->boolean('is_nominee')->default(false);
            $table->decimal('nominee_share', 5, 2)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('employee_id');
        });

        Schema::create('employee_educations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('degree');
            $table->string('institution')->nullable();
            $table->string('board_university')->nullable();
            $table->unsignedSmallInteger('passing_year')->nullable();
            $table->string('result', 30)->nullable();
            $table->decimal('result_scale', 4, 2)->nullable(); // 4.00 / 5.00 for a GPA
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('employee_id');
        });

        // Previous employers (service at this company comes from the joining date).
        Schema::create('employee_experiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('organization');
            $table->string('designation')->nullable();
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->string('leaving_reason')->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index('employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_experiences');
        Schema::dropIfExists('employee_educations');
        Schema::dropIfExists('employee_family_members');
        Schema::dropIfExists('employee_addresses');
        Schema::dropIfExists('employee_identifications');
        Schema::dropIfExists('employees');
    }
};
