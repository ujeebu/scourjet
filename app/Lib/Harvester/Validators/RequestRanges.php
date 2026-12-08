<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Clock;

/**
 * The range and threshold rules that come from the user's request ("published in 2025 and
 * 2026", "scheduled for 2027", "over 100,000 subscribers"): a field rule whose bound, pattern
 * year or allowed values the request itself names. They filter rows, they never check values: a
 * row whose value falls outside one is cut (reversibly, Service\RelevanceCuts), its value kept to
 * show why; a row whose value is unknown is kept, its field left for the fills. Every other rule (a
 * title's length, a DOI's pattern, a price of at least 0) is a check: a value it rejects is no value.
 */
final class RequestRanges
{
    /** The reason code of a cut made for a value outside a requested range (notes.relevance.code). */
    public const CODE = 'outside_range';

    /** The reason such a cut shows. */
    public const REASON = 'outside the requested range';

    /** Why a drafted constraint is refused when it names no column of the schema (it has nothing to apply to). */
    public const NO_COLUMN = 'it names no column of the schema: the condition has no column to apply to';

    private const TEXT_TYPES = ['string', 'text'];

    /**
     * @param array $schema stored fields (arrays) or Field objects
     * @return array<string, array<string,mixed>> field => its rules that come from the request (min, max, regex, in)
     */
    public static function of(string $objective, array $schema, array $constraints = []): array
    {
        // The constraints the drafter stated in words, resolved against the run date (constraints()); a count the request only
        // lists in full ("1, 2 or 3 Michelin stars": listed()) is no bound of it.
        $listed = self::listed($objective);
        $drafted = array_filter(self::constraints($constraints, $schema), static fn(array $rules): bool => !self::onlyListed($rules, $listed));
        $out = self::fromObjective($objective, $schema, $drafted);
        foreach ($drafted as $name => $rules) {
            $out[$name] = ($out[$name] ?? []) + $rules;
        }
        return $out;
    }

    /**
     * The numbers the request writes only in a list of every level of a count from its first ("holding 1, 2 or 3 Michelin
     * stars": 1, 2 and 3), never as a bound elsewhere in it: a list of each level from the first names the kind (a restaurant
     * with any of the stars), it bounds nothing. A list that starts higher ("3, 4 or 5 stars": the lower ones left out), a list
     * of two ("4 or 5 stars"), or a span ("1 to 3", "1-3") is a bound.
     *
     * @return list<float>
     */
    private static function listed(string $objective): array
    {
        $text = \App\Lib\Harvester\Language\LocaleNumbers::ascii($objective);
        $in = [];
        if (preg_match_all(self::LIST, $text, $m) > 0) {
            foreach ($m[0] as $list) {
                preg_match_all('/\d+/', $list, $n);
                $levels = array_map('intval', $n[0]);
                if (count($levels) < 3 || !in_array($levels[0], [0, 1], true) || $levels !== range($levels[0], $levels[0] + count($levels) - 1)) { continue; }
                foreach ($levels as $x) { $in[(string) $x] = (float) $x; }
            }
        }
        if ($in === []) { return []; }
        // A number the request also writes outside a list (a bound of its own) stays a bound.
        $outside = self::numbers((string) preg_replace(self::LIST, ' ', $text));
        return array_values(array_filter($in, static fn(float $x): bool => !in_array($x, $outside, true)));
    }

    /** Whole numbers joined by commas and a space ("1, 2"; no thousands "100,000"), the last by a comma or one short word ("or 3", "o 3", "oder 3"). */
    private const LIST = '/(?<![\d.,])\d{1,3}(?:\s*,\s+\d{1,3})+(?:\s*,?\s+\p{L}{1,4}\s+\d{1,3})?(?![\d.,]*\d)/u';

    /** Whether a column's number bounds (min, max) are all numbers the request only lists (listed()). @param array<string,mixed> $rules @param list<float> $listed */
    private static function onlyListed(array $rules, array $listed): bool
    {
        $bounds = array_values(array_intersect_key($rules, ['min' => 1, 'max' => 1]));
        if ($listed === [] || $bounds === [] || count($bounds) !== count($rules)) { return false; }
        foreach ($bounds as $b) { if (!is_numeric($b) || !in_array((float) $b, $listed, true)) { return false; } }
        return true;
    }

    /**
     * The constraints a request states in words, as the drafter gave them (data: the column, the
     * comparison and the bound; no status vocabulary here): "last 30 days" is {published_date,
     * at_least, run_date-30d}, an "open" tender {closing_date, at_least, run_date}, an "upcoming"
     * event {start_date, at_least, run_date}, "released in 2026" {release_year, at_least, 2026} and
     * {release_year, at_most, 2026}. The bound is "run_date", "run_date-<n>d" / "run_date+<n>d"
     * (RunDate::today()), a date or a number. On a date column they are the rules after / before (an
     * ISO date); on a number column min / max. One that names no column of the schema is left out.
     *
     * @param list<array<string,mixed>> $constraints
     * @param array $schema stored fields (arrays) or Field objects
     * @return array<string, array<string,mixed>>
     */
    public static function constraints(array $constraints, array $schema): array
    {
        $types = [];
        foreach ($schema as $f) {
            $types[(string) (is_object($f) ? $f->name : ($f['name'] ?? ''))] = strtolower((string) (is_object($f) ? $f->type : ($f['type'] ?? 'string')));
        }
        $out = [];
        foreach ($constraints as $c) {
            if (!is_array($c)) { continue; }
            $col = (string) ($c['column'] ?? '');
            $cmp = (string) ($c['comparison'] ?? '');
            if (!isset($types[$col]) || !in_array($cmp, ['at_least', 'at_most'], true)) { continue; }
            $bound = self::bound(trim((string) ($c['bound'] ?? '')));
            if ($bound === null) { continue; }
            if ($types[$col] === 'date') {
                $date = preg_match('/^\d{4}$/', $bound) === 1 ? $bound . ($cmp === 'at_least' ? '-01-01' : '-12-31') : $bound;
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) { continue; }
                $out[$col][$cmp === 'at_least' ? 'after' : 'before'] = $date;
            } elseif (!in_array($types[$col], self::TEXT_TYPES, true) && is_numeric($bound)) {
                $out[$col][$cmp === 'at_least' ? 'min' : 'max'] = $bound + 0;
            } elseif (preg_match(self::YEAR, $bound) === 1) {
                // A year bound on a text column ("Dates": "May 06-07, 2027"): the years its value writes (yearOutside()).
                $out[$col][$cmp === 'at_least' ? 'year_min' : 'year_max'] = (int) $bound;
            }
        }
        return $out;
    }

    /** A bound resolved: "run_date±<n>d" against the run date, else as given; null when it is none. */
    private static function bound(string $b): ?string
    {
        if (preg_match('/^run_date(?:\s*([+-])\s*(\d+)\s*d(?:ays?)?)?$/i', $b, $m) === 1) {
            $days = isset($m[2]) ? (int) $m[2] * ($m[1] === '-' ? -1 : 1) : 0;
            return gmdate('Y-m-d', (int) strtotime(RunDate::today() . ' 00:00:00 UTC', Clock::now()) + $days * 86400);
        }
        return $b === '' ? null : $b;
    }

    /**
     * @param array<string, array<string,mixed>> $drafted the constraints' ranges (constraints()): a date column they bound
     *        otherwise than by the request's years takes no year period here
     * @return array<string, array<string,mixed>> the ranges the objective's own words name
     */
    private static function fromObjective(string $objective, array $schema, array $drafted = []): array
    {
        $numbers = self::numbers($objective);
        // A number the request only lists with every other level of the count ("1, 2 or 3 Michelin stars") bounds nothing.
        $listed = self::listed($objective);
        $bounds = array_values(array_filter($numbers, static fn(float $n): bool => !in_array($n, $listed, true)));
        $words = self::words($objective);
        $out = [];
        foreach ($schema as $f) {
            $name = (string) (is_object($f) ? $f->name : ($f['name'] ?? ''));
            $type = strtolower((string) (is_object($f) ? $f->type : ($f['type'] ?? 'string')));
            $rules = (array) (is_object($f) ? $f->rules : ($f['rules'] ?? []));
            if ($name === '' || $rules === []) { continue; }
            $mine = [];
            if (!in_array($type, self::TEXT_TYPES, true)) {
                foreach (['min', 'max'] as $k) {
                    if (isset($rules[$k]) && is_numeric($rules[$k]) && in_array((float) $rules[$k], $bounds, true)) { $mine[$k] = $rules[$k]; }
                }
            }
            // A drafted "contains <year>" the request names ("conferences in 2027"): the period, a range of the request's own, never a
            // check (RuleBreaker never switches it off for the many values that write no year; such a value is unknown).
            if (is_scalar($rules['contains'] ?? null) && preg_match(self::YEAR, trim((string) $rules['contains'])) === 1
                && in_array((float) trim((string) $rules['contains']), $numbers, true)) {
                $mine['contains'] = trim((string) $rules['contains']);
            }
            if (is_string($rules['regex'] ?? null) && $rules['regex'] !== '') {
                // The pattern's own numbers (not its counts, {4,}): every one named by the request.
                preg_match_all('/(?<![{,\d])\d{2,}(?![\d,}])/', $rules['regex'], $m);
                if ($m[0] !== [] && array_diff(array_map('floatval', $m[0]), $numbers) === []) { $mine['regex'] = $rules['regex']; }
            }
            foreach (['in', 'hint'] as $k) {
                $values = array_values(array_filter(array_map(static fn($v): string => mb_strtolower(trim((string) $v)), (array) ($rules[$k] ?? [])), 'strlen'));
                if ($values !== [] && array_diff($values, $words) === [] && !isset($mine['in'])) { $mine['in'] = array_map('strval', (array) $rules[$k]); }
            }
            if ($mine !== []) { $out[$name] = $mine; }
        }
        // The years the request names are the period its entities' dates fall in, drafted rule or not. Not a date the drafter's
        // constraints bound otherwise: "open for applications to their 2027 cohorts" is the deadline on or after the run date
        // (in 2026), the year the cohort's.
        $years = self::yearRange($objective);
        if ($years !== []) {
            foreach ($schema as $f) {
                $name = (string) (is_object($f) ? $f->name : ($f['name'] ?? ''));
                $type = strtolower((string) (is_object($f) ? $f->type : ($f['type'] ?? 'string')));
                $role = (string) (is_object($f) ? ($f->role ?? '') : ($f['role'] ?? ''));
                if ($name === '' || $type !== 'date' || $role === 'meta' || isset($out[$name]['regex']) || isset($out[$name]['in'])) { continue; }
                if (self::boundOtherwise($drafted[$name] ?? [], $years)) { continue; }
                $out[$name] = ($out[$name] ?? []) + ['regex' => '\\b(' . implode('|', $years) . ')\\b'];
            }
        }
        return $out;
    }

    /**
     * Whether a date column's drafted bounds (after, before) are another condition than the request's years: none of them falls
     * in those years (an "open" call's deadline on or after the run date). Bounds of the period itself ("2027-01-01") are not.
     * With multi_country_reading on, a bound inside those years that is not the period's own first or last day is another
     * condition too: "a deadline on or after 1 February 2027" ({after: 2027-02-01}) bounds the deadline from that day on, and
     * a deadline in 2028 is inside it (off, the request's year 2027 was also required of it, and such a row was cut).
     *
     * @param array<string,mixed> $rules @param list<string> $years
     */
    private static function boundOtherwise(array $rules, array $years): bool
    {
        $dates = array_filter(['after' => $rules['after'] ?? null, 'before' => $rules['before'] ?? null], 'is_string');
        if ($dates === []) { return false; }
        $own = $years === [] ? [] : ['after' => min($years) . '-01-01', 'before' => max($years) . '-12-31'];
        $edgesOnly = \App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Entity\CountryGroups::SWITCH);
        $inside = false;
        foreach ($dates as $k => $d) {
            if (!in_array(substr($d, 0, 4), $years, true)) { continue; }
            if ($edgesOnly && $d !== ($own[$k] ?? null)) { return true; }
            $inside = true;
        }
        return !$inside;
    }

    /** Most years apart the years of one period may be ("2025 and 2026", "2025-2027"). */
    private const PERIOD_SPAN = 3;

    /**
     * The columns of $ranges (as of() gives them) that hold a year: a column that is not a date
     * whose every bound is a year (its allowed values, its least and most), as "published in 2025
     * and 2026" puts on a year column. A date the page gives for such an entity is its year there.
     *
     * @param array<string, array<string,mixed>> $ranges
     * @param array $schema stored fields (arrays) or Field objects
     * @return list<string>
     */
    public static function yearFields(array $ranges, array $schema): array
    {
        $types = [];
        foreach ($schema as $f) {
            $types[(string) (is_object($f) ? $f->name : ($f['name'] ?? ''))] = strtolower((string) (is_object($f) ? $f->type : ($f['type'] ?? 'string')));
        }
        $year = static fn($v): bool => is_scalar($v) && preg_match('/^(1[89]|2[01])\d{2}$/', trim((string) $v)) === 1;
        $out = [];
        foreach ($ranges as $name => $rules) {
            $name = (string) $name;
            if (!isset($types[$name]) || $types[$name] === 'date') { continue; }
            $bounds = array_merge((array) ($rules['in'] ?? []), array_key_exists('min', $rules) ? [$rules['min']] : [], array_key_exists('max', $rules) ? [$rules['max']] : []);
            if ($bounds !== [] && count(array_filter($bounds, $year)) === count($bounds)) { $out[] = $name; }
        }
        return $out;
    }

    /**
     * The years the request names as the period it is about ("conferences in 2027", "published in
     * 2025 and 2026"): none when a year stands next to a word that makes it a bound ("after 2026",
     * "since 2020": app/Config/range_words.json) or when the years are too far apart to be one
     * period ("founded in 1999, hiring in 2026").
     *
     * @return list<string>
     */
    public static function yearRange(string $objective): array
    {
        $words = self::words($objective);
        $bounds = self::boundWords();
        $years = [];
        foreach ($words as $i => $w) {
            if (preg_match('/^(19|20)\d{2}$/', $w) !== 1) { continue; }
            if (isset($bounds[$words[$i - 1] ?? '']) || isset($bounds[$words[$i - 2] ?? ''])) { return []; }
            $years[$w] = (int) $w;
        }
        if ($years === [] || max($years) - min($years) > self::PERIOD_SPAN) { return []; }
        ksort($years);
        return array_map('strval', array_keys($years));
    }

    /** @var array<string, true>|null */
    private static ?array $bounds = null;

    /** @return array<string, true> */
    private static function boundWords(): array
    {
        if (self::$bounds === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/range_words.json'), true);
            self::$bounds = array_fill_keys(array_map(static fn($w): string => mb_strtolower((string) $w), (array) ($j['bounds'] ?? [])), true);
        }
        return self::$bounds;
    }

    /**
     * A column's requested range in words, as a cut says it ("on or after 2027-02-01", "at least 100000", "in 2027").
     *
     * @param array<string,mixed> $rules the column's rules that come from the request (of())
     */
    public static function describe(array $rules): string
    {
        $parts = [];
        if (is_scalar($rules['after'] ?? null)) { $parts[] = 'on or after ' . $rules['after']; }
        if (is_scalar($rules['before'] ?? null)) { $parts[] = 'on or before ' . $rules['before']; }
        if (is_scalar($rules['min'] ?? null)) { $parts[] = 'at least ' . $rules['min']; }
        if (is_scalar($rules['max'] ?? null)) { $parts[] = 'at most ' . $rules['max']; }
        $years = self::yearBounds($rules);
        if ($years !== null) {
            $parts[] = $years[0] === $years[1] ? 'in ' . $years[0] : ($years[0] === PHP_INT_MIN ? 'in ' . $years[1] . ' or before'
                : ($years[1] === PHP_INT_MAX ? 'in ' . $years[0] . ' or after' : 'in ' . $years[0] . ' to ' . $years[1]));
        }
        if (is_string($rules['regex'] ?? null) && ($named = self::patternNumbers($rules['regex'])) !== []) { $parts[] = 'naming ' . implode(' or ', $named); }
        if (is_array($rules['in'] ?? null) && $rules['in'] !== []) { $parts[] = 'one of ' . implode(', ', array_map('strval', $rules['in'])); }
        return implode('; ', $parts);
    }

    /**
     * Why a row is cut for a value outside a requested range, in plain words with its column and the value: "Posted more
     * than 30 days ago (45 days ago)" for a bound the request counts back from the run date ("posted in the last 30 days":
     * run_date-30d, its column "Posted date"), "Deadline before 2027-02-01 (2027-01-15)", "Subscribers under 100,000
     * (45,000)", "Date not in 2027 (Dec 8, 2026)". The rule the value breaks is named; a value whose broken rule can't be
     * told is said with the range ("Price outside the range asked for, at least 10; at most 20 (35)").
     *
     * @param array<string,mixed> $rules the column's rules that come from the request (of())
     * @param list<mixed> $constraints the drafter's constraints (sources.constraints): a bound counted from the run date
     * @param ?int $readAt when the value was read (unix seconds), for a date written relative to it ("45 days ago": RelativeDate)
     */
    public static function reason(string $field, array $rules, string $value, array $constraints = [], ?int $readAt = null): string
    {
        $label = \App\Lib\Harvester\Service\Workbook::label($field);
        $value = trim($value);
        $shown = mb_strlen($value) > 60 ? rtrim(mb_substr($value, 0, 57)) . '...' : $value;
        $num = static function (mixed $n): string {
            if (!is_numeric($n)) { return (string) $n; }
            $f = (float) $n;
            return floor($f) === $f && abs($f) < 1e15 ? number_format($f) : rtrim(rtrim(number_format($f, 2), '0'), '.');
        };
        // A date bound counted from the run date ("in the last 30 days"): said as days ago, the value's own days ago beside it.
        $relative = [];
        foreach ($constraints as $c) {
            if (!is_array($c) || (string) ($c['column'] ?? '') !== $field) { continue; }
            if (preg_match('/^run_date\s*([+-])\s*(\d+)\s*d(?:ays?)?$/i', trim((string) ($c['bound'] ?? '')), $m) === 1) {
                $relative[(string) ($c['comparison'] ?? '')] = [(int) $m[2], $m[1]];
            }
        }
        $iso = RuleValidator::isoDate($value);
        $today = strtotime(RunDate::today() . ' 00:00:00 UTC', Clock::now());
        $daysAgo = $iso !== null && $today !== false && ($t = strtotime($iso . ' 00:00:00 UTC', Clock::now())) !== false ? (int) round(($today - $t) / 86400) : null;
        $ago = static fn(int $d): string => $d === 0 ? 'today' : ($d > 0 ? $d . ($d === 1 ? ' day ago' : ' days ago') : (-$d) . ((-$d) === 1 ? ' day ahead' : ' days ahead'));
        // A date written relative to its reading ("45 days ago") is outside when every day it can mean is: said as written.
        $span = $iso === null ? RelativeDate::days($value, $readAt) : null;
        $early = $iso ?? ($span !== null ? $span[1] : null);    // its latest day: before an "after" bound when even that is
        $late = $iso ?? ($span !== null ? $span[0] : null);     // its earliest day: after a "before" bound when even that is
        // Read days before the run, it says when ("4 days ago, read Oct 20"): as written it would seem inside.
        if ($span !== null && $readAt !== null && $today !== false && $today - $readAt > 2 * 86400) { $shown .= ', read ' . gmdate('M j', $readAt); }
        // A date column named for what happened ("Posted date", "Published date") reads as the event: "Posted more than 30 days ago".
        $when = (string) preg_replace('/^(\S+ed) date$/i', '$1', $label);
        if (isset($rules['after']) && $early !== null && $early < (string) $rules['after']) {
            [$n, $sign] = $relative['at_least'] ?? [null, null];
            if ($n !== null && $sign === '-') { return $when . ' more than ' . $n . ($n === 1 ? ' day' : ' days') . ' ago (' . ($daysAgo !== null ? $ago($daysAgo) : $shown) . ')'; }
            return $when . ' before ' . $rules['after'] . ' (' . $shown . ')';
        }
        if (isset($rules['before']) && $late !== null && $late > (string) $rules['before']) {
            [$n, $sign] = $relative['at_most'] ?? [null, null];
            if ($n !== null && $sign === '+') { return $when . ' more than ' . $n . ($n === 1 ? ' day' : ' days') . ' ahead (' . ($daysAgo !== null ? $ago($daysAgo) : $shown) . ')'; }
            return $when . ' after ' . $rules['before'] . ' (' . $shown . ')';
        }
        $years = self::yearBounds($rules);
        if ($years !== null && self::yearOutside($value, $years) === true) {
            $in = $years[0] === $years[1] ? 'in ' . $years[0] : ($years[0] === PHP_INT_MIN ? 'in ' . $years[1] . ' or before'
                : ($years[1] === PHP_INT_MAX ? 'in ' . $years[0] . ' or after' : 'in ' . $years[0] . ' to ' . $years[1]));
            return $label . ' not ' . $in . ' (' . $shown . ')';
        }
        if ((isset($rules['min']) || isset($rules['max'])) && ($n = ValueCleaner::number($value)) !== null) {
            // A year is said as a year: "Year before 2025 (2024)", never "under 2,025".
            $year = preg_match('/\byear\b/i', $label) === 1;
            if (isset($rules['min']) && is_numeric($rules['min']) && $n < (float) $rules['min']) { return $label . ($year ? ' before ' . (int) $rules['min'] : ' under ' . $num($rules['min'])) . ' (' . $shown . ')'; }
            if (isset($rules['max']) && is_numeric($rules['max']) && $n > (float) $rules['max']) { return $label . ($year ? ' after ' . (int) $rules['max'] : ' over ' . $num($rules['max'])) . ' (' . $shown . ')'; }
        }
        if (is_string($rules['regex'] ?? null) && ($named = self::patternNumbers($rules['regex'])) !== []) {
            return $label . ' not ' . implode(' or ', $named) . ' (' . $shown . ')';
        }
        if (is_array($rules['in'] ?? null) && $rules['in'] !== []) {
            return $label . ' not ' . implode(' or ', array_map('strval', $rules['in'])) . ' (' . $shown . ')';
        }
        $range = self::describe($rules);
        return $label . ' outside the range asked for' . ($range !== '' ? ', ' . $range : '') . ' (' . $shown . ')';
    }

    /**
     * A field's rules less the request's: what a value is checked with.
     *
     * @param array<string,mixed> $rules
     * @param array<string,mixed> $request the field's rules that come from the request (of())
     * @return array<string,mixed>
     */
    public static function checks(array $rules, array $request): array
    {
        return array_diff_key($rules, $request);
    }

    /**
     * The first requested range a row's known values fall outside, or null (inside, or unknown).
     *
     * @param array<string,mixed> $fields the row's values
     * @param array<string, array<string,mixed>> $ranges of()
     * @param array<string,string> $types field => type
     * @param array<string,int> $readAt field => when its value was read (unix seconds: RelativeDate::readTimes, readNow): a
     *        date written relative to it ("4 days ago") is the days it can mean from then; without one it is unknown
     * @return ?array{field: string, value: string}
     */
    public static function outside(array $fields, array $ranges, array $types, array $readAt = []): ?array
    {
        foreach ($ranges as $field => $rules) {
            $v = $fields[$field] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '') { continue; }
            // The years a text value writes ("8th Dec": none, unknown; "Dec 8, 2026": outside 2027; "May 06-07, 2027": inside).
            if (($years = self::yearBounds($rules)) !== null) {
                if (self::yearOutside((string) $v, $years) === true) { return ['field' => (string) $field, 'value' => trim((string) $v)]; }
                continue;
            }
            // A date bound compares the whole date the value writes: a value that writes none (a year alone) is unknown, one
            // written relative to its reading ("4 days ago") the days it can mean from then (RelativeDate), outside only when all are.
            if ((isset($rules['after']) || isset($rules['before'])) && RuleValidator::isoDate((string) $v) === null) {
                if (RelativeDate::within((string) $v, $readAt[$field] ?? null, $rules) === false) { return ['field' => (string) $field, 'value' => trim((string) $v)]; }
                continue;
            }
            // A bound on a number compares the number the value holds: a value that holds none is unknown, never outside.
            if ((isset($rules['min']) || isset($rules['max'])) && !in_array(strtolower((string) ($types[$field] ?? '')), self::TEXT_TYPES, true)) {
                $n = ValueCleaner::number((string) $v);
                if ($n === null) { continue; }
                if ((new RuleValidator($rules, $types[$field] ?? null))->validate($n)->valid) { continue; }
                return ['field' => (string) $field, 'value' => trim((string) $v)];
            }
            // A pattern that names the request's numbers ("^65\s?inches?$" for 65-inch) is the number, however the page
            // writes it: a value writing one of them is inside ('65"', "65-inch", "55, 65, 77 inches"), one writing none is unknown.
            if (is_string($rules['regex'] ?? null) && ($named = self::patternNumbers($rules['regex'])) !== []) {
                // A period of years ("\b(2026)\b": "posted in 2026"): a date written relative to its reading ("4 days ago") is
                // the days it can mean from then (RelativeDate), outside only when none is in those years.
                if (($period = self::periodYears($named)) !== null && RelativeDate::age((string) $v) !== null) {
                    if (RelativeDate::inYears((string) $v, $readAt[$field] ?? null, $period) === false) { return ['field' => (string) $field, 'value' => trim((string) $v)]; }
                    continue;
                }
                $written = self::writtenNumbers((string) $v);
                if ($written === [] || array_intersect($named, $written) !== []) { continue; }
                if (!(new RuleValidator(['regex' => $rules['regex']], $types[$field] ?? null))->validate((string) $v)->valid) {
                    return ['field' => (string) $field, 'value' => trim((string) $v)];
                }
                continue;
            }
            // A value that writes every word of an allowed value ("QD-OLED" for OLED) is that kind, maybe a variant of it: never outside.
            if (self::writesAllowed((string) $v, (array) ($rules['in'] ?? []))) { continue; }
            if (!(new RuleValidator($rules, $types[$field] ?? null))->validate((string) $v)->valid && !self::sameCountry((string) $v, (array) ($rules['in'] ?? []))) {
                return ['field' => (string) $field, 'value' => trim((string) $v)];
            }
        }
        return null;
    }

    /**
     * The fields of a range the request names whose value the row does not give: empty, or for a
     * date bound no whole date, nor a relative one ("4 days ago") the bound, or a period of years,
     * decides from when it was read (RelativeDate). Such a row is no confirmed row of the request yet.
     *
     * @param array<string,mixed> $fields @param array<string, array<string,mixed>> $ranges of()
     * @param array<string,int> $readAt field => when its value was read (unix seconds), as for outside()
     * @return list<string>
     */
    public static function unknown(array $fields, array $ranges, string $name = '', array $readAt = []): array
    {
        // Columns under one same range (the years on a start and an end date), and the date bounds of one period
        // (start on or after, end on or before), are one fact: unknown only when none of them gives it.
        $groups = [];
        foreach ($ranges as $field => $rules) {
            $v = $fields[$field] ?? null;
            $dated = isset($rules['after']) || isset($rules['before']);
            $years = self::yearBounds($rules);
            $gone = !is_scalar($v) || trim((string) $v) === ''
                || ($dated && RuleValidator::isoDate((string) $v) === null && RelativeDate::within((string) $v, $readAt[$field] ?? null, $rules) === null)
                || ($years !== null && self::yearOutside((string) $v, $years) === null)
                || (($period = self::periodYears(is_string($rules['regex'] ?? null) ? self::patternNumbers($rules['regex']) : [])) !== null
                    && RelativeDate::age((string) $v) !== null && RelativeDate::inYears((string) $v, $readAt[$field] ?? null, $period) === null);
            $groups[$dated ? 'dates' : (string) json_encode($rules)][(string) $field] = $gone;
        }
        $out = [];
        foreach ($groups as $key => $g) {
            if (in_array(false, $g, true)) { continue; }
            // A whole year the row's own name writes, inside every date bound ("Summit 2027" for a request of 2027), dates it.
            if ($key === 'dates' && self::namedYearInside($name, array_intersect_key($ranges, $g))) { continue; }
            array_push($out, ...array_keys($g));
        }
        return $out;
    }

    /** A year: 1800 to 2199. */
    private const YEAR = '/^(1[89]|2[01])\d{2}$/';

    /**
     * The years a field's request rules bound, [least, most] (null for none): a year bound on a text column (year_min,
     * year_max) or a "contains <year>" the request names. @param array<string,mixed> $rules @return ?array{0: int, 1: int}
     */
    private static function yearBounds(array $rules): ?array
    {
        $min = isset($rules['year_min']) ? (int) $rules['year_min'] : null;
        $max = isset($rules['year_max']) ? (int) $rules['year_max'] : null;
        if (is_scalar($rules['contains'] ?? null) && preg_match(self::YEAR, trim((string) $rules['contains'])) === 1) {
            $y = (int) trim((string) $rules['contains']);
            $min = max($min ?? $y, $y);
            $max = min($max ?? $y, $y);
        }
        return $min === null && $max === null ? null : [$min ?? PHP_INT_MIN, $max ?? PHP_INT_MAX];
    }

    /**
     * Whether a text value's years fall outside [least, most]: null when it writes no year (a date without its year, "8th
     * Dec", says nothing of the period: unknown, never inside), false when one of its years is inside, true when all are out.
     * @param array{0: int, 1: int} $years
     */
    private static function yearOutside(string $value, array $years): ?bool
    {
        if (preg_match_all('/(?<!\d)(1[89]|2[01])\d{2}(?!\d)/', \App\Lib\Harvester\Language\LocaleNumbers::ascii($value), $m) < 1) { return null; }
        foreach ($m[0] as $y) {
            if ((int) $y >= $years[0] && (int) $y <= $years[1]) { return false; }
        }
        return true;
    }

    /** True when $name writes a year whose every day lies inside each date bound of $ranges. @param array<string, array<string,mixed>> $ranges */
    private static function namedYearInside(string $name, array $ranges): bool
    {
        if (preg_match_all('/(?<!\d)(19|20)\d{2}(?!\d)/', $name, $m) < 1) { return false; }
        foreach (array_unique($m[0]) as $y) {
            $inside = true;
            foreach ($ranges as $rules) {
                if (isset($rules['after']) && "$y-01-01" < (string) $rules['after']) { $inside = false; }
                if (isset($rules['before']) && "$y-12-31" > (string) $rules['before']) { $inside = false; }
            }
            if ($inside) { return true; }
        }
        return false;
    }

    /** True when $value writes every word of one of the allowed values. @param list<mixed> $allowed */
    private static function writesAllowed(string $value, array $allowed): bool
    {
        $words = \App\Lib\Harvester\Entity\IdentityTokens::sequence($value);
        foreach ($allowed as $a) {
            $need = \App\Lib\Harvester\Entity\IdentityTokens::sequence((string) $a);
            if ($need !== [] && array_diff($need, $words) === []) { return true; }
        }
        return false;
    }

    /** The numbers a pattern names (not its counts, {4,}). @return list<string> */
    private static function patternNumbers(string $regex): array
    {
        preg_match_all('/(?<![{,\d])\d{2,}(?![\d,}])/', $regex, $m);
        return array_values(array_unique(array_map(static fn(string $n): string => ltrim($n, '0'), $m[0])));
    }

    /** The years a pattern's numbers are when every one is a year (a period: "\b(2025|2026)\b"), else null. @param list<string> $named @return ?list<int> */
    private static function periodYears(array $named): ?array
    {
        if ($named === []) { return null; }
        foreach ($named as $n) { if (preg_match(self::YEAR, $n) !== 1) { return null; } }
        return array_map('intval', $named);
    }

    /** The whole numbers a value writes. @return list<string> */
    private static function writtenNumbers(string $value): array
    {
        preg_match_all('/\d+/', \App\Lib\Harvester\Language\LocaleNumbers::ascii($value), $m);   // digits of any script (٢٠٢٧)
        return array_values(array_unique(array_map(static fn(string $n): string => ltrim($n, '0'), $m[0])));
    }

    /**
     * True when $value names one country that one of the allowed values names too ("United States"
     * against "US", "Great Britain" against "UK"): the same place written another way is inside.
     *
     * @param list<mixed> $allowed
     */
    private static function sameCountry(string $value, array $allowed): bool
    {
        if ($allowed === []) { return false; }
        $countries = \App\Lib\Harvester\Entity\Countries::standard();
        $mine = $countries->resolve([trim($value)]);
        if ($mine === null || count($mine) !== 1) { return false; }
        foreach ($allowed as $a) {
            $theirs = is_scalar($a) ? $countries->resolve([trim((string) $a)]) : null;
            if ($theirs !== null && $theirs === $mine) { return true; }
        }
        return false;
    }

    /** @return list<float> the numbers the text names (100,000 and 100k as 100000) */
    private static function numbers(string $text): array
    {
        $out = [];
        if (preg_match_all('/(\d[\d,.]*\d|\d)\s*(k|m|thousand|million)?\b/i', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $digits = preg_match('/^\d{1,3}(,\d{3})+$/', $x[1]) ? str_replace(',', '', $x[1]) : $x[1];
                if (!is_numeric($digits)) { continue; }
                $scale = match (strtolower($x[2] ?? '')) { 'k', 'thousand' => 1e3, 'm', 'million' => 1e6, default => 1.0 };
                $out[] = (float) $digits * $scale;
                $out[] = (float) $digits;
            }
        }
        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** @return list<string> the text's words, lower-cased */
    private static function words(string $text): array
    {
        // Digits of any script read as ASCII digits; a number written against a word of a script with no
        // spaces ("2027年に") is a word of its own.
        $text = \App\Lib\Harvester\Language\LocaleNumbers::ascii($text);
        return preg_split('/[^\p{L}\p{N}]+|(?<=\p{N})(?=[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Hangul}])|(?<=[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Hangul}])(?=\p{N})/u',
            mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
