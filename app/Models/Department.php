<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\User;

class Department extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name',
        'short_name',
        'code',
        'designation_category_id',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the users in this department.
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * The ladder of job titles this department follows (Merchandising, General, ...), or none.
     * An employee's designation category is read from here, since a designation itself can sit
     * in several categories.
     */
    public function designationCategory(): BelongsTo
    {
        return $this->belongsTo(DesignationCategory::class);
    }

    /**
     * The sections inside this department.
     */
    public function sections(): HasMany
    {
        return $this->hasMany(Section::class);
    }

    /**
     * Get active departments only.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Get the count of users in this department.
     */
    public function getUsersCountAttribute(): int
    {
        return $this->users()->count();
    }

    /** The authorized persons who write this department's ACRs (department heads, HR). See App\Support\Acr\AcrAccess. */
    public function acrAuthorities(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'acr_authorities')->withTimestamps();
    }
}
