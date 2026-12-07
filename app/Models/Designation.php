<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A job title. Designations are one master list, ordered by their own serial; the Categories set
 * page arranges them into categories (see DesignationCategory), and the same designation may sit
 * in several of them, each with its own place in that category.
 */
class Designation extends Model
{
    use SoftDeletes;

    protected $fillable = ['code', 'title', 'serial', 'designation_level_id', 'is_active'];

    protected $casts = [
        'serial' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * The one level (1st, 2nd, 3rd ...) this designation is ranked in, or none until it is dragged
     * into one on the Level set page. Unlike categories, a designation has only one level.
     */
    public function level(): BelongsTo
    {
        return $this->belongsTo(DesignationLevel::class, 'designation_level_id');
    }

    /** The categories this designation has been put in, each with its place there (pivot serial). */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(DesignationCategory::class, 'designation_category_designation')
            ->withPivot('serial')
            ->orderBy('designation_categories.id');
    }

    public function acrTemplates(): BelongsToMany
    {
        return $this->belongsToMany(AcrTemplate::class, 'acr_template_designation');
    }
}
