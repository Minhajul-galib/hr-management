<?php

namespace App\Support\Acr;

use App\Models\Employee;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * The "Personal information" and "Official information" boxes at the top of the ACR form, filled from the employee's
 * personal file, as on the period's last day (or today, for a period not over yet).
 *
 * While the ACR is a draft it is worked out afresh each time, so a correction to the personal file shows; when the ACR
 * is recommended (submitted) it is kept on the ACR as it was, so the signed form never changes afterwards.
 *
 * From the file: Education (Last) is the degree with the latest passing year; Other Specialization is the skills;
 * Service Age is the time since joining; Total Job Exp is the previous employers (Experience) plus the service here;
 * Last Promotion Date is the day after the last life cycle stage that ended by a promotion. Increment and gross salary
 * are not in the file yet: the ACR asks for them (see AcrAppraisal).
 */
final class AcrEmployeeSnapshot
{
    /** @return array<string, string|null> */
    public static function for(Employee $employee, CarbonInterface $asOf): array
    {
        $employee->loadMissing(['designation', 'department', 'section', 'unit', 'educations', 'experiences', 'skills', 'lifeCycles']);
        $asOf = $asOf->copy()->startOfDay();

        $serviceMonths = $employee->joining_date && $employee->joining_date <= $asOf ? (int) $employee->joining_date->diffInMonths($asOf) : null;

        $previousMonths = 0;
        foreach ($employee->experiences as $x) {
            if ($x->from_date && $x->to_date && $x->to_date >= $x->from_date) {
                $previousMonths += (int) $x->from_date->diffInMonths($x->to_date->copy()->addDay());
            }
        }

        $education = $employee->educations->sortByDesc(fn ($e) => [$e->passing_year ?? 0, $e->sort])->first();
        $promotion = $employee->lifeCycles->where('ended_by', 'promotion')->sortByDesc('to_date')->first();

        return [
            'code' => $employee->employee_code,
            'name' => $employee->full_name,
            'designation' => $employee->designation?->title,
            'department' => $employee->department?->name,
            'section' => $employee->section?->name,
            'unit' => $employee->unit?->name,
            'date_of_birth' => $employee->date_of_birth?->format('d-m-Y'),
            'age' => $employee->date_of_birth && $employee->date_of_birth <= $asOf ? self::duration((int) $employee->date_of_birth->diffInMonths($asOf)) : null,
            'joining_date' => $employee->joining_date?->format('d-m-Y'),
            'service_age' => $serviceMonths !== null ? self::duration($serviceMonths) : null,
            'education' => $education ? $education->degree.($education->passing_year ? " ({$education->passing_year})" : '') : null,
            'specialization' => $employee->skills->isNotEmpty() ? $employee->skills->pluck('name')->implode(', ') : null,
            'total_experience' => $previousMonths + (int) $serviceMonths > 0 ? self::duration($previousMonths + (int) $serviceMonths) : null,
            'last_promotion_date' => $promotion?->to_date?->copy()->addDay()->format('d-m-Y'),
            'as_of' => $asOf->format('d-m-Y'),
        ];
    }

    private static function duration(int $months): string
    {
        $years = intdiv($months, 12);
        $rest = $months % 12;

        return match (true) {
            $years > 0 && $rest > 0 => "{$years} ".Str::plural('Year', $years)." {$rest} ".Str::plural('Month', $rest),
            $years > 0 => "{$years} ".Str::plural('Year', $years),
            default => "{$rest} ".Str::plural('Month', $rest),
        };
    }
}
