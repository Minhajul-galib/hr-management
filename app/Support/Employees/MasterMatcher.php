<?php

namespace App\Support\Employees;

use Illuminate\Support\Facades\DB;

/**
 * Turns the text a person wrote (or the old system exported) into a master record: "Human Resources" ->
 * the department with that name. The import is written in names, never in the system's codes, so this is
 * what makes a file usable; whatever it cannot match is handed back, with the closest records from the
 * database as recommendations, for the person to fix before anything is saved.
 *
 * In this order, for one piece of text in one field:
 *  1. a correction the person made on the review screen (a record they picked, a text they retyped, or
 *     "leave empty"),
 *  2. an alias remembered from an earlier import,
 *  3. the record's name (or short name), compared without case, punctuation or spacing, "&" = "and",
 *     "Sr." = "Senior" ...: if two records share the name it is AMBIGUOUS, never guessed,
 *  4. the record's code, so a file that already has codes still works.
 * Records in the Trash never match. A section is looked for in the employee's own department.
 *
 * Fields come from EmployeeSheets (`lookup`). `reporting_to` is matched against employees (their code or
 * full name), which the importer adds with addRecords(): the file's own employees and the saved ones.
 */
final class MasterMatcher
{
    /** Words people abbreviate; both sides are normalised with it, so "Sr. Exec" = "Senior Executive". */
    private const ABBREVIATIONS = [
        'sr' => 'senior', 'jr' => 'junior', 'mgr' => 'manager', 'exec' => 'executive', 'asst' => 'assistant',
        'dept' => 'department', 'ofcr' => 'officer', 'supv' => 'supervisor', 'dev' => 'development', 'mktg' => 'marketing',
    ];

    private const SUGGESTIONS = 5;

    private const MIN_SCORE = 25;

    /** @var array<string, array<string, mixed>> field => the lookup spec of EmployeeSheets */
    private array $specs = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $records = [];

    /** @var array<string, array<string, list<int>>> field => normalised name => record positions */
    private array $byName = [];

    /** @var array<string, array<string, int>> field => lowercase code => record position */
    private array $byCode = [];

    /** @var array<string, array<int, array<string, int|string>>>|null field => scope => alias => target id */
    private ?array $aliases = null;

    /** @var array<string, array<string, mixed>> what was decided by a person (or remembered), by key */
    private array $applied = [];

    /**
     * @param  array<string, array<string, mixed>>  $corrections  By key(): ['text' => ?string, 'target_id' => int|string|null, 'empty' => bool, 'remember' => bool]
     */
    public function __construct(private readonly array $corrections = [])
    {
        foreach (EmployeeSheets::sheet(EmployeeSheets::EMPLOYEES)['columns'] as $column) {
            if ($column['type'] === 'lookup') {
                $this->specs[$column['key']] = $column['lookup'] + ['heading' => $column['heading'], 'required' => $column['required']];
            }
        }
    }

    // ----- the text -------------------------------------------------------------------------

    /** "Sr. Executive (HR)" and "senior executive  hr" are the same text. */
    public static function normalise(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = str_replace(['&', '+'], ' and ', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;

        $words = array_map(fn (string $w) => self::ABBREVIATIONS[$w] ?? $w, preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return implode(' ', $words);
    }

    /** The identity of one piece of text in one field (a section's text is per department). */
    public static function key(string $field, int $scope, string $text): string
    {
        return "{$field}|{$scope}|".self::normalise($text);
    }

    /** @return list<string> */
    public function fields(): array
    {
        return array_keys($this->specs);
    }

    // ----- resolving --------------------------------------------------------------------------

    /**
     * @return array{status: string, id?: int|string, label?: string, via?: string, key: string, reason?: string, suggestions?: list<array{id: int|string, label: string, score: int}>, edited?: string}
     *         status: matched | unmatched | empty
     */
    public function resolve(string $field, string $text, int $scope = 0): array
    {
        $key = self::key($field, $scope, $text);

        if (isset($this->corrections[$key])) {
            $fix = $this->corrections[$key];

            if (! empty($fix['empty'])) {
                return ['status' => 'empty', 'key' => $key];
            }
            if (($fix['target_id'] ?? null) !== null && ($record = $this->find($field, $fix['target_id'])) !== null && ! $record['trashed']) {
                return $this->matched($key, $field, $record, 'you', $fix, $text, $scope);
            }
            if (trim((string) ($fix['text'] ?? '')) !== '') {
                $found = $this->lookup($field, (string) $fix['text'], $scope);
                if ($found['status'] === 'matched') {
                    return $this->matched($key, $field, $found['record'], 'you', $fix, $text, $scope);
                }

                return ['status' => 'unmatched', 'key' => $key, 'reason' => $found['reason'], 'suggestions' => $found['suggestions'], 'edited' => trim((string) $fix['text'])];
            }
        }

        $alias = $this->alias($field, $scope, self::normalise($text));
        if ($alias !== null && ($record = $this->find($field, $alias)) !== null && ! $record['trashed']) {
            return $this->matched($key, $field, $record, 'remembered', ['remember' => false], $text, $scope);
        }

        $found = $this->lookup($field, $text, $scope);
        if ($found['status'] === 'matched') {
            return ['status' => 'matched', 'id' => $found['record']['id'], 'label' => $found['record']['label'], 'via' => $found['via'], 'key' => $key];
        }

        return ['status' => 'unmatched', 'key' => $key, 'reason' => $found['reason'], 'suggestions' => $found['suggestions']];
    }

    /** Records added from outside (the importer's employees, for Reporting To). @param list<array<string, mixed>> $records */
    public function addRecords(string $field, array $records): void
    {
        $this->records[$field] = $records;
        unset($this->byName[$field], $this->byCode[$field]);
    }

    /**
     * What the person can pick for a field, for the review screen. A section carries its department.
     *
     * @return list<array{id: int|string, label: string, department_id?: int}>
     */
    public function options(string $field): array
    {
        return array_values(array_map(
            fn (array $r) => array_filter(['id' => $r['id'], 'label' => $r['label'], 'department_id' => $r['department_id'] ?? null], fn ($v) => $v !== null),
            array_filter($this->records($field), fn (array $r) => ! $r['trashed']),
        ));
    }

    public function label(string $field): string
    {
        return $this->specs[$field]['label'] ?? 'employee';
    }

    /** The label of one record, e.g. a department's, or null when there is none. */
    public function labelOf(string $field, int|string $id): ?string
    {
        return $this->find($field, $id)['label'] ?? null;
    }

    public function heading(string $field): string
    {
        return $this->specs[$field]['heading'] ?? 'Reporting To';
    }

    /** @return array<string, array<string, mixed>> The decisions that were used, by key: for showing them and for remembering them. */
    public function applied(): array
    {
        return $this->applied;
    }

    // ----- internals ------------------------------------------------------------------------------

    /**
     * @return array{status: string, record?: array<string, mixed>, via?: string, reason?: string, suggestions?: list<array{id: int|string, label: string, score: int}>}
     */
    private function lookup(string $field, string $text, int $scope): array
    {
        $norm = self::normalise($text);
        $records = $this->records($field);
        $this->index($field);

        $inScope = fn (array $r) => $field !== 'section' || $scope === 0 || ($r['department_id'] ?? 0) === $scope;

        // The record's name.
        $named = array_map(fn (int $i) => $records[$i], $this->byName[$field][$norm] ?? []);
        $live = array_values(array_filter($named, fn ($r) => ! $r['trashed'] && $inScope($r)));
        if (count($live) === 1) {
            return ['status' => 'matched', 'record' => $live[0], 'via' => 'name'];
        }
        if (count($live) > 1) {
            return ['status' => 'unmatched', 'reason' => 'ambiguous', 'suggestions' => array_map(fn ($r) => ['id' => $r['id'], 'label' => $r['label'], 'score' => 100], $live)];
        }

        // Its code.
        $position = $this->byCode[$field][mb_strtolower(trim($text))] ?? $this->byCode[$field][$norm] ?? null;
        if ($position !== null && ! $records[$position]['trashed'] && $inScope($records[$position])) {
            return ['status' => 'matched', 'record' => $records[$position], 'via' => 'code'];
        }

        $reason = match (true) {
            array_filter($named, fn ($r) => $r['trashed'] && $inScope($r)) !== [] || ($position !== null && $records[$position]['trashed']) => 'trashed',
            array_filter($named, fn ($r) => ! $r['trashed']) !== [] => 'other_department',
            default => 'unknown',
        };

        return ['status' => 'unmatched', 'reason' => $reason, 'suggestions' => $this->suggest($field, $norm, $scope)];
    }

    /**
     * The closest records, best first: whole-name similarity, shared words, and one name inside the other.
     *
     * @return list<array{id: int|string, label: string, score: int}>
     */
    private function suggest(string $field, string $norm, int $scope): array
    {
        $words = array_unique(explode(' ', $norm));
        $scored = [];

        foreach ($this->records($field) as $record) {
            if ($record['trashed'] || ($field === 'section' && $scope > 0 && ($record['department_id'] ?? 0) !== $scope)) {
                continue;
            }

            $best = 0;
            foreach ([...$record['norms'], self::normalise($record['code'])] as $candidate) {
                if ($candidate === '') {
                    continue;
                }
                similar_text($norm, $candidate, $percent);
                $shared = count(array_intersect($words, array_unique(explode(' ', $candidate))));
                $union = count(array_unique([...$words, ...explode(' ', $candidate)]));
                $score = max($percent, $union ? 100 * $shared / $union : 0);

                if (min(mb_strlen($norm), mb_strlen($candidate)) >= 3 && (str_contains($candidate, $norm) || str_contains($norm, $candidate))) {
                    $score = max($score, 85);
                }
                $best = max($best, $score);
            }

            if ($best >= self::MIN_SCORE) {
                $scored[] = ['id' => $record['id'], 'label' => $record['label'], 'score' => (int) round($best)];
            }
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score'] ?: strcmp($a['label'], $b['label']));

        return array_slice($scored, 0, self::SUGGESTIONS);
    }

    /** @param array<string, mixed> $fix */
    private function matched(string $key, string $field, array $record, string $via, array $fix, string $text, int $scope): array
    {
        $this->applied[$key] = [
            'key' => $key, 'field' => $field, 'scope' => $scope, 'alias' => self::normalise($text), 'original' => $text,
            'target_id' => $record['id'], 'label' => $record['label'], 'via' => $via, 'remember' => ! empty($fix['remember']) && $field !== 'reporting_to',
        ];

        return ['status' => 'matched', 'id' => $record['id'], 'label' => $record['label'], 'via' => $via, 'key' => $key];
    }

    /** @return array<string, mixed>|null */
    private function find(string $field, int|string $id): ?array
    {
        foreach ($this->records($field) as $record) {
            if ($record['id'] === $id || (string) $record['id'] === (string) $id) {
                return $record;
            }
        }

        return null;
    }

    private function alias(string $field, int $scope, string $alias): int|string|null
    {
        $this->aliases ??= DB::table('employee_import_aliases')->get()->reduce(function (array $all, $row) {
            $all[$row->field][(int) $row->scope_id][$row->alias] = (int) $row->target_id;

            return $all;
        }, []);

        return $this->aliases[$field][$scope][$alias] ?? null;
    }

    private function index(string $field): void
    {
        if (isset($this->byName[$field])) {
            return;
        }

        $this->byName[$field] = [];
        $this->byCode[$field] = [];
        foreach ($this->records($field) as $i => $record) {
            foreach (array_unique($record['norms']) as $norm) {
                $this->byName[$field][$norm][] = $i;
            }
            $this->byCode[$field][mb_strtolower(trim($record['code']))] ??= $i;
            $this->byCode[$field][self::normalise($record['code'])] ??= $i;
        }
    }

    /** @return list<array<string, mixed>> */
    private function records(string $field): array
    {
        return $this->records[$field] ??= $this->load($field);
    }

    /** @return list<array<string, mixed>> */
    private function load(string $field): array
    {
        $spec = $this->specs[$field] ?? null;
        if ($spec === null) {
            return []; // reporting_to has no table: the importer supplies its employees
        }

        $categories = $field === 'designation' ? DB::table('designation_categories')->pluck('name', 'id')->all() : [];

        return DB::table($spec['table'])->get()->map(function ($row) use ($spec, $field, $categories) {
            $code = (string) $row->{$spec['column']};
            $names = array_values(array_filter(array_map(fn (string $c) => trim((string) ($row->{$c} ?? '')), $spec['names'])));
            $label = ($names[0] ?? $code).($names ? " ({$code})" : '');
            if ($field === 'designation' && isset($categories[$row->designation_category_id ?? 0])) {
                $label .= ' · '.$categories[$row->designation_category_id];
            }

            return array_filter([
                'id' => (int) $row->id,
                'code' => $code,
                'label' => $label,
                'norms' => array_map(self::normalise(...), $names),
                'trashed' => $row->deleted_at !== null,
                'department_id' => isset($row->department_id) ? (int) $row->department_id : null,
            ], fn ($v) => $v !== null);
        })->values()->all();
    }
}
