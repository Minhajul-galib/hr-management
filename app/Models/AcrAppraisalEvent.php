<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step of an ACR's history: who started, recommended, sent back, approved or reopened it, when, and why. */
class AcrAppraisalEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['acr_appraisal_id', 'action', 'from_status', 'to_status', 'user_id', 'remarks'];

    public function appraisal(): BelongsTo
    {
        return $this->belongsTo(AcrAppraisal::class, 'acr_appraisal_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
