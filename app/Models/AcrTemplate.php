<?php

namespace App\Models;

use App\Support\Acr\AcrForm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An ACR form: its grade scale, parts and items (designed on its "Design form" page), the final grade bands over the
 * total, the signature lines, and the designations it is meant for. See App\Support\Acr\AcrForm.
 */
class AcrTemplate extends Model
{
    use SoftDeletes;

    protected $fillable = ['code', 'name', 'grade_scale', 'parts', 'rating_scale', 'recommender_label', 'approver_labels', 'is_active'];

    protected $casts = [
        'grade_scale' => 'array',
        'parts' => 'array',
        'rating_scale' => 'array',
        'approver_labels' => 'array',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // A new template starts as the company's paper form; it is changed on its Design form page.
        static::creating(function (AcrTemplate $template) {
            $template->grade_scale = $template->grade_scale ?: AcrForm::defaultGradeScale();
            $template->parts = $template->parts ?: AcrForm::defaultParts();
            $template->rating_scale = $template->rating_scale ?: AcrForm::defaultRatingScale();
            $template->recommender_label = $template->recommender_label ?: AcrForm::DEFAULT_RECOMMENDER;
            $template->approver_labels = $template->approver_labels ?? AcrForm::defaultApprovers();
        });
    }

    /** Designations this template applies to. */
    public function designations(): BelongsToMany
    {
        return $this->belongsToMany(Designation::class, 'acr_template_designation');
    }

    public function appraisals(): HasMany
    {
        return $this->hasMany(AcrAppraisal::class);
    }

    /**
     * The form as an ACR keeps it: everything needed to show, fill in and score it without the template.
     *
     * @return array<string, mixed>
     */
    public function form(): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'grade_scale' => $this->grade_scale ?: AcrForm::defaultGradeScale(),
            'parts' => $this->parts ?: [],
            'rating_scale' => $this->rating_scale ?: [],
            'recommender_label' => $this->recommender_label ?: AcrForm::DEFAULT_RECOMMENDER,
            'approver_labels' => $this->approver_labels ?? [],
        ];
    }

    /** "17 items · 100 points", for the list of templates. */
    public function summary(): string
    {
        $items = array_sum(array_map(fn ($part) => count($part['items'] ?? []), $this->parts ?: []));
        $points = AcrForm::totalMax($this->parts ?: [], $this->grade_scale ?: AcrForm::defaultGradeScale());

        return count($this->parts ?: []).' parts · '.$items.' items · '.rtrim(rtrim(number_format($points, 2, '.', ''), '0'), '.').' points';
    }
}
