<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of designation: "Merchandising", "Machine Operators", "General", ... Each category is its
 * own ladder, holding designations dragged into it on the Categories set page, numbered from 1 on
 * their own. The same designation may be in several categories, so a category is an arrangement of
 * the master list, not something a designation belongs to.
 *
 * A department follows one category (Department::designationCategory), which is how an employee's
 * designation category is known.
 *
 * Categories are listed in the order they were added.
 */
class DesignationCategory extends Model
{
    /** Badge colours, handed out by id so a category looks the same wherever it shows. */
    public const COLORS = ['blue', 'purple', 'green', 'orange', 'yellow'];

    protected $fillable = ['name'];

    /** Its designations, in the order they were dragged into it. */
    public function designations(): BelongsToMany
    {
        return $this->belongsToMany(Designation::class, 'designation_category_designation')
            ->withPivot('serial')
            ->orderBy('designation_category_designation.serial');
    }

    /** The departments that follow this ladder. */
    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    public function color(): string
    {
        return self::COLORS[($this->getKey() - 1) % count(self::COLORS)];
    }
}
