<?php

namespace App\Support\Acr;

/**
 * Works out an ACR's points from what the appraiser entered, on the form the ACR was written on (see AcrForm). The page
 * shows the same sums as the appraiser types (resources/js/composables/acrScore.js); what is saved is always worked out
 * here.
 *
 * An entry is keyed by item key: `grade` (a letter of the grade scale), `value` and `out_of` (a ratio item), `points`
 * (a points item). An entry that is missing or not valid earns nothing and is listed in `missing`.
 */
final class AcrScorer
{
    /**
     * @param  array{grade_scale: list<array>, parts: list<array>, rating_scale?: list<array>}  $form
     * @param  array<string, array<string, mixed>>  $entries
     * @return array{items: array<string, float|null>, parts: array<string, array{points: float, max: float}>, total: float, max: float, grade: string|null, missing: list<string>}
     */
    public static function score(array $form, array $entries): array
    {
        $scale = $form['grade_scale'] ?? [];
        $items = [];
        $parts = [];
        $missing = [];

        foreach ($form['parts'] ?? [] as $part) {
            $sum = 0.0;
            foreach ($part['items'] as $item) {
                $points = self::itemPoints($item, $entries[$item['key']] ?? [], $scale);
                $items[$item['key']] = $points;
                if ($points === null) {
                    $missing[] = $item['key'];
                } else {
                    $sum += $points;
                }
            }
            $parts[$part['key']] = ['points' => round($sum, 2), 'max' => AcrForm::partMax($part, $scale)];
        }

        $total = round(array_sum(array_column($parts, 'points')), 2);

        return [
            'items' => $items,
            'parts' => $parts,
            'total' => $total,
            'max' => AcrForm::totalMax($form['parts'] ?? [], $scale),
            'grade' => self::band($form['rating_scale'] ?? [], $total),
            'missing' => $missing,
        ];
    }

    /** The points one item earns, or null when its entry is missing or not valid. */
    public static function itemPoints(array $item, array $entry, array $scale): ?float
    {
        switch ($item['kind']) {
            case 'grade':
                $letter = strtoupper(trim((string) ($entry['grade'] ?? '')));
                foreach ($scale as $grade) {
                    if ($letter !== '' && $grade['letter'] === $letter) {
                        return round((float) $grade['points'], 2);
                    }
                }

                return null;

            case 'ratio':
                $value = $entry['value'] ?? null;
                $outOf = $entry['out_of'] ?? null;
                if (! is_numeric($value) || ! is_numeric($outOf) || (float) $outOf <= 0 || (float) $value < 0 || (float) $value > (float) $outOf) {
                    return null;
                }
                $share = (float) $value / (float) $outOf;

                return round((float) $item['max'] * ($item['direction'] === 'lower' ? 1 - $share : $share), 2);

            case 'points':
                $points = $entry['points'] ?? null;
                if (! is_numeric($points) || (float) $points < (float) ($item['min'] ?? 0) || (float) $points > (float) $item['max']) {
                    return null;
                }

                return round((float) $points, 2);
        }

        return null;
    }

    /**
     * The final grade: the band with the highest start that the total reaches. Read as steps ("75 and above is Good"),
     * a total such as 89.995 between two bands still gets one.
     *
     * @param  list<array{label: string, min_score: float|int|string, max_score: float|int|string}>  $bands
     */
    public static function band(array $bands, float $total): ?string
    {
        $found = null;
        foreach ($bands as $band) {
            if ($total >= (float) $band['min_score'] && ($found === null || (float) $band['min_score'] > (float) $found['min_score'])) {
                $found = $band;
            }
        }

        return $found['label'] ?? null;
    }
}
