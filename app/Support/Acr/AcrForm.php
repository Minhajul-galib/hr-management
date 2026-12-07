<?php

namespace App\Support\Acr;

/**
 * The shape of an ACR form (an ACR template's design), in one place: the grade scale, the parts and their items, and
 * the signature lines. The company's own paper form ("Performance Appraisal Form, General Staff (Non Production Head
 * Office)", docs/04. GENERAL_NON_PROD_HO.PDF) is the default every new template starts from.
 *
 * An item is one row of the form, and earns points in one of three ways (`kind`):
 *  - `grade`:  a tick in one of the grade boxes (A. Excellent ... E. Below Average); the item earns that grade's points,
 *              so at most the top grade's points (5 on the paper form).
 *  - `ratio`:  a count out of a total the appraiser also enters (Attendance: 230 out of 240 days). Points are the item's
 *              `max` times the share: higher is better (attendance), or lower is better (late days: none late earns
 *              all the points, every day late earns none).
 *  - `points`: the appraiser writes the points, from `min` to `max`; `min` may be below zero for a deduction
 *              ("Managers' Feedback (+-) 5").
 *
 * The parts add up to 100 points, so the final grade bands of the template (0 to 100) fit every form.
 *
 * Keys are given by the server from the order: parts A, B, C ...; items A01, A02 ... An ACR keeps a copy of the form
 * it was written on, so changing a template later never changes an ACR already started.
 */
final class AcrForm
{
    public const KINDS = ['grade', 'ratio', 'points'];

    public const DIRECTIONS = ['higher', 'lower'];

    /** Every form adds up to this. */
    public const TOTAL = 100;

    public const DEFAULT_RECOMMENDER = 'Department Head';

    /** @return list<array{letter: string, label: string, points: float}> */
    public static function defaultGradeScale(): array
    {
        return [
            ['letter' => 'A', 'label' => 'Excellent', 'points' => 5.0],
            ['letter' => 'B', 'label' => 'Good', 'points' => 4.0],
            ['letter' => 'C', 'label' => 'Satisfactory', 'points' => 3.0],
            ['letter' => 'D', 'label' => 'Average', 'points' => 2.0],
            ['letter' => 'E', 'label' => 'Below Average', 'points' => 1.0],
        ];
    }

    /** The two parts of the paper form, as the designer would send them (keys are added by normalize()). @return list<array<string, mixed>> */
    public static function defaultParts(): array
    {
        $grade = fn (string $label) => ['label' => $label, 'kind' => 'grade'];

        return self::normalizeParts([
            [
                'title' => 'Part 01',
                'notes_label' => 'Additional Information (on Part A)',
                'items' => array_map($grade, [
                    'Honesty / Sincerity / Loyalty',
                    'Ability of Planning & Decision Making',
                    'Analytical & Problem-Solving Skills',
                    'Observation & Learning Skills',
                    'Professional Knowledge & Interpersonal Skills',
                    'Workability Under Teams & Peer Skills',
                    'IT Proficiency',
                    'Communication Skills (Presentation & Collaboration)',
                    'Flexibility & Adaptability Skills',
                    'Time Management Skills',
                    'Working Under Pressure',
                    'Cost Reduction & Reducing Wastes',
                ]),
            ],
            [
                'title' => 'Part 02',
                'notes_label' => null,
                'items' => [
                    ['label' => 'Attendance', 'kind' => 'ratio', 'max' => 10, 'direction' => 'higher', 'unit' => 'Days'],
                    ['label' => 'Late Days', 'kind' => 'ratio', 'max' => 10, 'direction' => 'lower', 'unit' => 'Days'],
                    ['label' => 'Dependable & Reliable for Future', 'kind' => 'points', 'min' => 0, 'max' => 10],
                    ['label' => "Managers' Feedback", 'kind' => 'points', 'min' => -5, 'max' => 5],
                    ['label' => 'Show Cause / Suspension Notice', 'kind' => 'points', 'min' => -5, 'max' => 5],
                ],
            ],
        ]);
    }

    /** @return list<string> */
    public static function defaultApprovers(): array
    {
        return ['Director', 'Director', 'Director', 'Sr. Director / CEO'];
    }

    /**
     * Final grade bands over the total (0 to 100). The paper form does not give them; these follow its own grade
     * letters and are meant to be changed on the template.
     *
     * @return list<array{label: string, min_score: float, max_score: float}>
     */
    public static function defaultRatingScale(): array
    {
        return [
            ['label' => 'A. Excellent', 'min_score' => 90.0, 'max_score' => 100.0],
            ['label' => 'B. Good', 'min_score' => 75.0, 'max_score' => 89.99],
            ['label' => 'C. Satisfactory', 'min_score' => 60.0, 'max_score' => 74.99],
            ['label' => 'D. Average', 'min_score' => 45.0, 'max_score' => 59.99],
            ['label' => 'E. Below Average', 'min_score' => 0.0, 'max_score' => 44.99],
        ];
    }

    // ----- what an item, a part and the form are worth -------------------------------------------

    /** The most points an item can earn. */
    public static function itemMax(array $item, array $gradeScale): float
    {
        return $item['kind'] === 'grade'
            ? (float) (max(array_map(fn ($g) => (float) $g['points'], $gradeScale) ?: [0]))
            : (float) ($item['max'] ?? 0);
    }

    /** The fewest points an item can earn (below zero for a deduction). */
    public static function itemMin(array $item, array $gradeScale): float
    {
        return match ($item['kind']) {
            'grade' => (float) (min(array_map(fn ($g) => (float) $g['points'], $gradeScale) ?: [0])),
            'points' => (float) ($item['min'] ?? 0),
            default => 0.0,
        };
    }

    public static function partMax(array $part, array $gradeScale): float
    {
        return round(array_sum(array_map(fn ($item) => self::itemMax($item, $gradeScale), $part['items'] ?? [])), 2);
    }

    public static function totalMax(array $parts, array $gradeScale): float
    {
        return round(array_sum(array_map(fn ($part) => self::partMax($part, $gradeScale), $parts)), 2);
    }

    // ----- cleaning what the designer sends ----------------------------------------------------

    /**
     * The parts with server-given keys, and only the settings that belong to each kind of item.
     *
     * @param  list<array<string, mixed>>  $parts
     * @return list<array<string, mixed>>
     */
    public static function normalizeParts(array $parts): array
    {
        $clean = [];
        foreach (array_values($parts) as $p => $part) {
            $key = chr(65 + $p);
            $items = [];
            foreach (array_values($part['items'] ?? []) as $i => $item) {
                $row = ['key' => $key.str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'label' => trim((string) $item['label']), 'kind' => $item['kind']];
                if ($item['kind'] === 'ratio') {
                    $row += ['max' => (float) $item['max'], 'direction' => $item['direction'], 'unit' => self::blankToNull($item['unit'] ?? null) ?? 'Days'];
                } elseif ($item['kind'] === 'points') {
                    $row += ['min' => (float) ($item['min'] ?? 0), 'max' => (float) $item['max']];
                }
                $items[] = $row;
            }
            $clean[] = [
                'key' => $key,
                'title' => trim((string) $part['title']),
                'notes_label' => self::blankToNull($part['notes_label'] ?? null),
                'items' => $items,
            ];
        }

        return $clean;
    }

    /** @param  list<array<string, mixed>>  $scale @return list<array{letter: string, label: string, points: float}> */
    public static function normalizeGradeScale(array $scale): array
    {
        return array_values(array_map(fn ($g) => [
            'letter' => strtoupper(trim((string) $g['letter'])),
            'label' => trim((string) $g['label']),
            'points' => (float) $g['points'],
        ], $scale));
    }

    /** @param  list<mixed>  $labels @return list<string> */
    public static function normalizeApprovers(array $labels): array
    {
        return array_values(array_filter(array_map(fn ($l) => trim((string) $l), $labels), fn ($l) => $l !== ''));
    }

    private static function blankToNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
