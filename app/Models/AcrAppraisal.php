<?php

namespace App\Models;

use App\Support\Acr\AcrEmployeeSnapshot;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One ACR: the Performance Appraisal of one employee for one period, on a copy of an ACR template's form.
 *
 * It goes draft -> submitted -> approved. The authorized person (department head or HR) writes the draft and
 * recommends it (submit); the board's decision approves it, or sends it back to draft with a reason. An approved ACR
 * can be opened again for correction. Every step is kept in `events`.
 */
class AcrAppraisal extends Model
{
    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const STATUSES = [self::DRAFT, self::SUBMITTED, self::APPROVED];

    protected $fillable = [
        'employee_id', 'department_id', 'acr_template_id', 'period_from', 'period_to', 'status', 'form', 'employee_snapshot',
        'last_increment_date', 'last_increment_amount', 'current_gross', 'part_notes', 'comments',
        'recommend_promotion', 'proposed_promotion', 'recommend_increment', 'proposed_increment',
        'part_points', 'total_points', 'final_grade', 'board_decision',
        'created_by', 'updated_by', 'submitted_by', 'submitted_at', 'decided_by', 'decided_at',
    ];

    protected $casts = [
        'period_from' => 'date',
        'period_to' => 'date',
        'form' => 'array',
        'employee_snapshot' => 'array',
        'last_increment_date' => 'date',
        'last_increment_amount' => 'decimal:2',
        'current_gross' => 'decimal:2',
        'part_notes' => 'array',
        'recommend_promotion' => 'boolean',
        'recommend_increment' => 'boolean',
        'part_points' => 'array',
        'total_points' => 'decimal:2',
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        // An ACR stays readable when its employee is moved to the Trash.
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class)->withTrashed();
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(AcrTemplate::class, 'acr_template_id')->withTrashed();
    }

    public function scores(): HasMany
    {
        return $this->hasMany(AcrAppraisalScore::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AcrAppraisalEvent::class)->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by')->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    /** The day the personal information is read as at: the period's last day, or today for a period not over. */
    public function asOf(): CarbonInterface
    {
        $today = Carbon::today();

        return $this->period_to && $this->period_to < $today ? $this->period_to->copy() : $today;
    }

    /**
     * The personal and official information at the top of the form: kept as it was once recommended, worked out
     * afresh from the personal file before that.
     *
     * @return array<string, string|null>
     */
    public function employeeInfo(): array
    {
        if ($this->employee_snapshot) {
            return $this->employee_snapshot;
        }

        return $this->employee ? AcrEmployeeSnapshot::for($this->employee, $this->asOf()) : [];
    }

    /**
     * What was entered for each item, keyed by item key.
     *
     * @return array<string, array{grade: string|null, value: float|null, out_of: float|null, points: float|null, note: string|null}>
     */
    public function entries(): array
    {
        return $this->scores->mapWithKeys(fn (AcrAppraisalScore $s) => [$s->item_key => [
            'grade' => $s->grade,
            'value' => $s->value !== null ? (float) $s->value : null,
            'out_of' => $s->out_of !== null ? (float) $s->out_of : null,
            'points' => $s->points !== null ? (float) $s->points : null,
            'note' => $s->note,
        ]])->all();
    }

    /** Keeps one step of the ACR's history. */
    public function record(string $action, ?string $from, string $to, ?int $userId, ?string $remarks = null): void
    {
        $this->events()->create(['action' => $action, 'from_status' => $from, 'to_status' => $to, 'user_id' => $userId, 'remarks' => $remarks]);
    }
}
