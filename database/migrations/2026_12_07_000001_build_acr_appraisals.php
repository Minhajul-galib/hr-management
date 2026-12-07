<?php

use App\Support\Acr\AcrForm;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ACR (the yearly Performance Appraisal of an employee), after the company's paper form (docs/04. GENERAL_NON_PROD_HO.PDF).
 *
 * 1. An ACR template now holds the whole form (see App\Support\Acr\AcrForm): a grade scale, parts of items that earn
 *    points (a grade tick, a count out of a total, or written points), and the signature lines. The old flat list of
 *    weighted criteria becomes one part of "points" items worth their weights, so a template made before keeps its
 *    total of 100; the `criteria` column then goes.
 * 2. `acr_authorities`: the authorized persons (department heads, HR) of each department, who write its ACRs.
 * 3. `acr_appraisals`: one ACR of one employee for one period, with a copy of the form it was written on, the entries
 *    (`acr_appraisal_scores`) and every step it went through (`acr_appraisal_events`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('acr_templates', function (Blueprint $table) {
            $table->json('grade_scale')->nullable()->after('name');
            $table->json('parts')->nullable()->after('grade_scale');
            $table->string('recommender_label', 60)->nullable()->after('rating_scale');
            $table->json('approver_labels')->nullable()->after('recommender_label');
        });

        foreach (DB::table('acr_templates')->get(['id', 'criteria']) as $template) {
            $criteria = json_decode((string) $template->criteria, true) ?: [];
            $parts = $criteria ? AcrForm::normalizeParts([[
                'title' => 'Criteria',
                'notes_label' => null,
                'items' => array_map(fn ($c) => ['label' => $c['name'] ?? 'Criterion', 'kind' => 'points', 'min' => 0, 'max' => (float) ($c['weight'] ?? 0)], $criteria),
            ]]) : AcrForm::defaultParts();

            DB::table('acr_templates')->where('id', $template->id)->update([
                'grade_scale' => json_encode(AcrForm::defaultGradeScale()),
                'parts' => json_encode($parts),
                'recommender_label' => AcrForm::DEFAULT_RECOMMENDER,
                'approver_labels' => json_encode(AcrForm::defaultApprovers()),
            ]);
        }

        Schema::table('acr_templates', function (Blueprint $table) {
            $table->dropColumn('criteria');
        });

        Schema::create('acr_authorities', function (Blueprint $table) {
            $table->foreignId('department_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->primary(['department_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('acr_appraisals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            // The department the ACR is written for (the employee's at the start); it decides who can reach it.
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            // The template it was started from. The form itself is copied into `form`, so the ACR never changes
            // when the template does.
            $table->foreignId('acr_template_id')->nullable()->constrained()->nullOnDelete();
            $table->date('period_from');
            $table->date('period_to');
            // draft -> submitted (recommended by the authorized person) -> approved (the board's decision)
            $table->string('status', 20)->default('draft');
            $table->json('form');
            // Personal and official information as at the period's end, kept from the moment it is recommended.
            $table->json('employee_snapshot')->nullable();

            // Official information the personal file does not have yet (salary): asked on the ACR.
            $table->date('last_increment_date')->nullable();
            $table->decimal('last_increment_amount', 12, 2)->nullable();
            $table->decimal('current_gross', 12, 2)->nullable();

            // Free text under a part ("Additional Information (on Part A)"), by part key.
            $table->json('part_notes')->nullable();
            $table->text('comments')->nullable();
            $table->boolean('recommend_promotion')->nullable();
            $table->string('proposed_promotion')->nullable();
            $table->boolean('recommend_increment')->nullable();
            $table->string('proposed_increment')->nullable();

            // Worked out on every save (App\Support\Acr\AcrScorer).
            $table->json('part_points')->nullable();
            $table->decimal('total_points', 6, 2)->nullable();
            $table->string('final_grade', 100)->nullable();

            $table->text('board_decision')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'period_from']);
            $table->index(['status', 'period_to']);
        });

        Schema::create('acr_appraisal_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('acr_appraisal_id')->constrained()->cascadeOnDelete();
            $table->string('item_key', 10);
            $table->string('grade', 5)->nullable();
            $table->decimal('value', 8, 2)->nullable();
            $table->decimal('out_of', 8, 2)->nullable();
            $table->decimal('points', 6, 2)->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->unique(['acr_appraisal_id', 'item_key']);
        });

        Schema::create('acr_appraisal_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('acr_appraisal_id')->constrained()->cascadeOnDelete();
            // created, submitted, returned, approved, reopened
            $table->string('action', 20);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('remarks')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['acr_appraisal_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acr_appraisal_events');
        Schema::dropIfExists('acr_appraisal_scores');
        Schema::dropIfExists('acr_appraisals');
        Schema::dropIfExists('acr_authorities');

        Schema::table('acr_templates', function (Blueprint $table) {
            $table->json('criteria')->nullable()->after('name');
        });

        // Back to a flat list: every item, worth the most it can earn.
        foreach (DB::table('acr_templates')->get(['id', 'parts', 'grade_scale']) as $template) {
            $scale = json_decode((string) $template->grade_scale, true) ?: AcrForm::defaultGradeScale();
            $criteria = [];
            foreach (json_decode((string) $template->parts, true) ?: [] as $part) {
                foreach ($part['items'] ?? [] as $item) {
                    $criteria[] = ['name' => $item['label'], 'weight' => AcrForm::itemMax($item, $scale)];
                }
            }
            DB::table('acr_templates')->where('id', $template->id)->update(['criteria' => json_encode($criteria)]);
        }

        Schema::table('acr_templates', function (Blueprint $table) {
            $table->dropColumn(['grade_scale', 'parts', 'recommender_label', 'approver_labels']);
        });
    }
};
