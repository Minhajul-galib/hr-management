<?php

namespace App\Support\Acr;

use Illuminate\Support\Facades\DB;

/**
 * The company's paper form ("Performance Appraisal Form, General Staff (Non Production Head Office)", docs/04.
 * GENERAL_NON_PROD_HO.PDF) as the first ACR template, so ACRs can be written right after the system is updated.
 * Installed once: when a template with its code or name is already there, nothing is added.
 */
final class AcrPaperForm
{
    public const CODE = '04';

    public const NAME = 'General Staff (Non Production Head Office)';

    /** Adds the template unless its code or name is taken. Returns whether it was added. */
    public static function install(): bool
    {
        if (DB::table('acr_templates')->where('code', self::CODE)->orWhere('name', self::NAME)->exists()) {
            return false;
        }

        DB::table('acr_templates')->insert([
            'code' => self::CODE,
            'name' => self::NAME,
            'grade_scale' => json_encode(AcrForm::defaultGradeScale()),
            'parts' => json_encode(AcrForm::defaultParts()),
            'rating_scale' => json_encode(AcrForm::defaultRatingScale()),
            'recommender_label' => AcrForm::DEFAULT_RECOMMENDER,
            'approver_labels' => json_encode(AcrForm::defaultApprovers()),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    /** Takes the template away again, unless it is in use (designations linked or ACRs written on it). */
    public static function remove(): void
    {
        $id = DB::table('acr_templates')->where('code', self::CODE)->where('name', self::NAME)->value('id');
        if (! $id) {
            return;
        }
        $used = DB::table('acr_template_designation')->where('acr_template_id', $id)->exists()
            || (DB::getSchemaBuilder()->hasTable('acr_appraisals') && DB::table('acr_appraisals')->where('acr_template_id', $id)->exists());
        if (! $used) {
            DB::table('acr_templates')->where('id', $id)->delete();
        }
    }
}
