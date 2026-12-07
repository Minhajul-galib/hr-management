<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What was entered for one item of an ACR (a grade, a count out of a total, or points), and the points it earned. */
class AcrAppraisalScore extends Model
{
    protected $fillable = ['acr_appraisal_id', 'item_key', 'grade', 'value', 'out_of', 'points', 'note'];

    protected $casts = [
        'value' => 'decimal:2',
        'out_of' => 'decimal:2',
        'points' => 'decimal:2',
    ];

    public function appraisal(): BelongsTo
    {
        return $this->belongsTo(AcrAppraisal::class, 'acr_appraisal_id');
    }
}
