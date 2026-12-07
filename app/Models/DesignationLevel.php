<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rung designations are ranked into: "1st Level", "Top Management", ... Its `position` (1, 2, 3 ...
 * from the Level set page's drag order) is what makes it 1st, 2nd or 3rd; the name is free text and
 * need not say so. Every designation sits in one level (Designation::level), or none yet.
 *
 * Levels are listed by position.
 */
class DesignationLevel extends Model
{
    /** Badge colours, handed out by id so a level looks the same wherever it shows. */
    public const COLORS = ['blue', 'purple', 'green', 'orange', 'yellow'];

    protected $fillable = ['name', 'position'];

    protected $casts = [
        'position' => 'integer',
    ];

    /** The designations in this level (those in the Trash stay attached, and come back with it). */
    public function designations(): HasMany
    {
        return $this->hasMany(Designation::class);
    }

    public function color(): string
    {
        return self::COLORS[($this->getKey() - 1) % count(self::COLORS)];
    }
}
