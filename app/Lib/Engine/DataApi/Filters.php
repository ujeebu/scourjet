<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Entity\Countries;

/**
 * A data API's query language as a few typed filters (ApiDescription::filters()), the same seven types for every API:
 * - codes: classification codes, each a code or its prefix (`trailing_zeros`: a code's trailing zeros are its level, so
 *   72000000 is the prefix 72), at least `min_length` long, matching `pattern` once `strip` is taken off (a check digit), at
 *   most `max`; a code a shorter one in the list holds is left out;
 * - countries: names in any language the vocabulary knows, two- or three-letter codes, or a group (European Union), as ISO
 *   alpha-2 codes within the API's coverage; written in its `code` (alpha3 or alpha2; `lower`: in lower case), at most `max`;
 * - date_range: {from, to} days (YYYY-MM-DD, YYYYMMDD, 1 February 2027...), written in its `format`, each end by its own
 *   template, or both in one (`both`, an end not given taken from `open`);
 * - choice: one or more of its `choices`, each written as its API values;
 * - text: plain words, at most `max_words`, written whole (`clause`) or each word by `each`;
 * - terms: a list of words or slugs (a language, a topic, a category), each lower-cased unless `lower` is false, its spaces
 *   written as `space`, matching `pattern`, at most `max`;
 * - number_range: {from, to} whole numbers (1200, "1.2k", "3M"), written as a date range is.
 * check() normalises what the planner gave and leaves out, with a reason, an unknown filter and a value that is none; clauses()
 * writes the checked filters as the API's query clauses, in the description's order (a template with {value} or {values}); a
 * filter with `in` goes to that part of the request (groups(): OpenAlex's search words apart from its filters).
 */
final class Filters
{
    /** Date forms read (besides YYYY-MM-DD with one-digit parts). */
    private const DATE_FORMATS = ['!Ymd', '!Y/m/d', '!j F Y', '!F j, Y', '!F j Y', '!j M Y', '!M j, Y', '!M j Y', '!d.m.Y'];

    /**
     * The planner's filters checked against the API: each known one normalised; an unknown filter, a value that is none, or a
     * filter left with no value, left out with a reason (the plan card's note).
     *
     * @param array<string, mixed> $given
     * @return array{0: array<string, mixed>, 1: list<string>} the checked filters (in the description's order), the reasons
     */
    public static function check(ApiDescription $api, array $given): array
    {
        $specs = $api->filters();
        $notes = [];
        $byName = [];
        foreach ($given as $name => $value) {
            $key = self::key((string) $name);
            if (!isset($specs[$key])) {
                $notes[] = $api->name() . ': left out the filter ' . (string) $name . ' (it has no such filter; its filters: ' . implode(', ', array_keys($specs)) . ')';
                continue;
            }
            $byName[$key] = $value;
        }
        $out = [];
        foreach ($specs as $name => $spec) {
            if (!array_key_exists($name, $byName)) { continue; }
            [$v, $why] = match ((string) $spec['type']) {
                'codes' => self::codes($spec, $byName[$name]),
                'countries' => self::countries($spec, $byName[$name], $api->coverage()),
                'date_range' => self::dateRange($byName[$name]),
                'choice' => self::choice($spec, $byName[$name]),
                'text' => self::text($spec, $byName[$name]),
                'terms' => self::terms($spec, $byName[$name]),
                'number_range' => self::numberRange($byName[$name]),
                default => [null, ['its type is unknown']],
            };
            foreach ($why as $w) { $notes[] = $api->name() . ': ' . $name . ': ' . $w; }
            if ($v === null || $v === []) {
                if ($why === []) { $notes[] = $api->name() . ': left out the filter ' . $name . ' (no value)'; }
                continue;
            }
            $out[$name] = $v;
        }
        return [$out, $notes];
    }

    /** True when checked filters hold one of those the API needs one of (none needed: always). */
    public static function enough(ApiDescription $api, array $filters): bool
    {
        $needs = $api->needsOneOf();
        return $needs === [] || array_intersect($needs, array_keys($filters)) !== [];
    }

    /**
     * The checked filters as the API's query clauses, in the description's order of filters (every part of the request together).
     *
     * @param array<string, mixed> $filters
     * @return list<string>
     */
    public static function clauses(ApiDescription $api, array $filters): array
    {
        $out = [];
        foreach (self::groups($api, $filters) as $clauses) { array_push($out, ...$clauses); }
        return $out;
    }

    /**
     * The checked filters' clauses by the part of the request each goes to (its `in`; '' the query), in the description's order.
     *
     * @param array<string, mixed> $filters
     * @return array<string, list<string>>
     */
    public static function groups(ApiDescription $api, array $filters): array
    {
        $out = [];
        foreach ($api->filters() as $name => $spec) {
            $v = $filters[$name] ?? null;
            if ($v === null || $v === []) { continue; }
            $group = is_string($spec['in'] ?? null) ? $spec['in'] : '';
            $clause = self::clause($spec, $v);
            // A range with no template for both ends writes each end as a clause of its own.
            foreach (is_array($clause) ? $clause : [$clause] as $c) {
                if (is_string($c) && $c !== '') { $out[$group][] = $c; }
            }
        }
        return $out;
    }

    /**
     * One checked filter's clause, written by its spec's templates (a range: one clause each end, unless one template writes
     * both); null when it writes nothing. @param array<string, mixed> $spec @return string|list<string>|null
     */
    private static function clause(array $spec, mixed $v): string|array|null
    {
        switch ((string) $spec['type']) {
            case 'codes':
                return self::listed($spec, array_map(static fn(string $c): string => str_replace('{code}', $c, (string) ($spec['value'] ?? '{code}')), (array) $v));
            case 'terms':
                return self::listed($spec, array_map('strval', (array) $v));
            case 'countries':
                $codes = array_values(array_filter(array_map(static fn(string $c): ?string => match ((string) ($spec['code'] ?? 'alpha2')) {
                    'alpha3' => IsoCodes::alpha3($c),
                    // A country's English name, as the API writes it when its own `names` say otherwise (ClinicalTrials.gov's "Korea, Republic of").
                    'english' => is_string($spec['names'][$c] ?? null) ? $spec['names'][$c] : RecordMapper::countryName($c, 'en'),
                    default => $c,
                }, (array) $v)));
                if (!empty($spec['lower'])) { $codes = array_map('strtolower', $codes); }
                return $codes !== [] ? str_replace('{values}', implode((string) ($spec['join'] ?? ' '), $codes), (string) $spec['clause']) : null;
            case 'date_range':
                $ends = [];
                foreach (['from', 'to'] as $end) {
                    // A range written in one template (`both`) takes the end it was not given from `open`.
                    $day = is_string($v[$end] ?? null) ? $v[$end] : (is_string($spec['both'] ?? null) && is_string($spec['open'][$end] ?? null) ? $spec['open'][$end] : null);
                    $d = $day !== null ? \DateTimeImmutable::createFromFormat('!Y-m-d', $day) : false;
                    if ($d !== false) { $ends[$end] = $d->format((string) ($spec['format'] ?? 'Y-m-d')); }
                }
                return self::range($spec, $ends);
            case 'number_range':
                $ends = [];
                foreach (['from', 'to'] as $end) {
                    $n = $v[$end] ?? (is_string($spec['both'] ?? null) && isset($spec['open'][$end]) ? $spec['open'][$end] : null);
                    if (is_int($n)) { $ends[$end] = (string) $n; }
                }
                return self::range($spec, $ends);
            case 'choice':
                $values = [];
                foreach ((array) $v as $k) { array_push($values, ...array_map('strval', (array) ($spec['choices'][$k]['values'] ?? []))); }
                $values = array_values(array_unique($values));
                return $values !== [] ? str_replace('{values}', implode((string) ($spec['join'] ?? ' '), $values), (string) $spec['clause']) : null;
            case 'text':
                if (is_string($spec['each'] ?? null)) {
                    $words = preg_split('/\s+/u', (string) $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    return self::listed($spec + ['join' => ' AND '], $words);
                }
                return str_replace('{value}', (string) $v, (string) $spec['clause']);
        }
        return null;
    }

    /**
     * A list's clause: each value by `each`, joined by `join` (in brackets when several, unless `brackets` is false), else the
     * values joined into `clause` ({values}). @param list<string> $values
     */
    private static function listed(array $spec, array $values): ?string
    {
        if ($values === []) { return null; }
        if (is_string($spec['each'] ?? null)) {
            $each = array_map(static fn(string $x): string => str_replace('{value}', $x, (string) $spec['each']), $values);
            $joined = implode((string) ($spec['join'] ?? ' OR '), $each);
            return count($each) > 1 && ($spec['brackets'] ?? true) !== false ? '(' . $joined . ')' : $joined;
        }
        return str_replace('{values}', implode((string) ($spec['join'] ?? ' '), $values), (string) $spec['clause']);
    }

    /**
     * A range's clauses: both ends in `both` ({from}, {to}) when it has one, else each end by its own template ({value}).
     *
     * @param array{from?: string, to?: string} $ends
     * @return list<string>
     */
    private static function range(array $spec, array $ends): array
    {
        if ($ends === []) { return []; }
        if (is_string($spec['both'] ?? null) && isset($ends['from'], $ends['to'])) {
            return [str_replace(['{from}', '{to}'], [$ends['from'], $ends['to']], $spec['both'])];
        }
        $parts = [];
        foreach ($ends as $end => $value) {
            if (is_string($spec[$end] ?? null)) { $parts[] = str_replace('{value}', $value, $spec[$end]); }
        }
        return $parts;
    }

    /**
     * Checked filters in one short line, the same for the same filters (the pass's action and the plan card): each filter with
     * its values; a long list of countries counted.
     *
     * @param array<string, mixed> $filters
     */
    public static function label(ApiDescription $api, array $filters): string
    {
        $parts = [];
        foreach ($api->filters() as $name => $spec) {
            $v = $filters[$name] ?? null;
            if ($v === null || $v === []) { continue; }
            $words = str_replace('_', ' ', $name);
            $parts[] = match ((string) $spec['type']) {
                'countries' => $words . ' ' . (count((array) $v) > 6 ? count((array) $v) . ' countries' : implode(', ', (array) $v)),
                'date_range', 'number_range' => $words . (isset($v['from']) ? ' from ' . $v['from'] : '') . (isset($v['to']) ? ' to ' . $v['to'] : ''),
                'text' => $words . ' "' . (string) $v . '"',
                default => $words . ' ' . implode(', ', array_map('strval', (array) $v)),
            };
        }
        return $api->name() . ': ' . implode('; ', $parts);
    }

    /** A filter's or a choice's name as the planner may write it ("buyer country", "Buyer-Country"), as the description keys it. */
    public static function key(string $name): string
    {
        return strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '_', $name), '_'));
    }

    /** A stable key of checked filters, whatever their order (the plan's action and its cursor share it). @param array<string, mixed> $filters */
    public static function hash(array $filters): string
    {
        return substr(sha1((string) json_encode(self::sorted($filters), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 12);
    }

    private static function sorted(mixed $v): mixed
    {
        if (!is_array($v)) { return $v; }
        if (!array_is_list($v)) { ksort($v); }
        return array_map([self::class, 'sorted'], $v);
    }

    /** @return list<string> a list the planner wrote as a list, or as one text with commas or semicolons */
    private static function items(mixed $v, bool $splitSpaces = false): array
    {
        $raw = is_array($v) ? $v : [$v];
        $out = [];
        foreach ($raw as $x) {
            if (!is_scalar($x)) { continue; }
            foreach (preg_split($splitSpaces ? '/[,;\s]+/u' : '/[,;]+/u', (string) $x, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $p) {
                if (trim($p) !== '') { $out[] = trim($p); }
            }
        }
        return $out;
    }

    /** @return array{0: ?list<string>, 1: list<string>} */
    private static function codes(array $spec, mixed $value): array
    {
        $why = [];
        $min = max(1, (int) ($spec['min_length'] ?? 1));
        $kept = [];
        foreach (self::items($value, true) as $raw) {
            // A word with no digit beside the codes ("CPV 72", "72 and 48") is no code, and says nothing.
            if (preg_match('/\d/', $raw) !== 1) { continue; }
            $c = (string) preg_replace('/\s+/', '', $raw);
            if (is_string($spec['strip'] ?? null)) { $c = (string) preg_replace('/' . $spec['strip'] . '/', '', $c); }
            $c = rtrim($c, '*');
            // A code in the case and writing the API takes (NAF's 6920z as 69.20Z): upper-cased, then rewritten by its pattern.
            if (!empty($spec['upper'])) { $c = strtoupper($c); }
            if (is_array($spec['rewrite'] ?? null) && is_string($spec['rewrite'][0] ?? null) && is_string($spec['rewrite'][1] ?? null)) {
                $c = (string) preg_replace(ApiDescription::pattern($spec['rewrite'][0]), $spec['rewrite'][1], $c);
            }
            if (!empty($spec['trailing_zeros']) && preg_match('/^[0-9]+$/', $c) === 1) {
                $t = rtrim($c, '0');
                $c = strlen($t) >= $min ? $t : substr($c, 0, $min);
            }
            if (strlen($c) < $min || (is_string($spec['pattern'] ?? null) && preg_match('/' . $spec['pattern'] . '/', $c) !== 1)) {
                $why[] = 'left out "' . $raw . '" (no code)';
                continue;
            }
            $kept[$c] = true;
        }
        $codes = array_keys($kept);
        // A code a shorter one in the list holds (722 under 72) adds nothing.
        $codes = array_values(array_filter($codes, static function ($c) use ($codes): bool {
            foreach ($codes as $o) { if ($o !== $c && str_starts_with((string) $c, (string) $o)) { return false; } }
            return true;
        }));
        $max = (int) ($spec['max'] ?? 0);
        if ($max > 0 && count($codes) > $max) {
            $why[] = 'kept the first ' . $max . ' of ' . count($codes) . ' codes';
            $codes = array_slice($codes, 0, $max);
        }
        return [array_map('strval', $codes), $why];
    }

    /** @param list<string> $coverage @return array{0: ?list<string>, 1: list<string>} */
    private static function countries(array $spec, mixed $value, array $coverage): array
    {
        $why = [];
        $codes = [];
        $vocabulary = Countries::standard();
        foreach (self::items($value) as $raw) {
            $three = preg_match('/^[A-Za-z]{3}$/', $raw) === 1 ? IsoCodes::alpha2($raw) : null;
            $found = $three !== null ? [$three] : $vocabulary->codesOf($raw);
            if ($found === []) { $why[] = 'left out "' . $raw . '" (no country)'; continue; }
            foreach ($found as $c) { $codes[strtoupper((string) $c)] = true; }
        }
        $codes = array_keys($codes);
        if ($coverage !== []) {
            $outside = array_values(array_diff($codes, $coverage));
            if ($outside !== []) { $why[] = 'left out ' . implode(', ', $outside) . ' (outside its coverage)'; }
            $codes = array_values(array_intersect($codes, $coverage));
        }
        sort($codes);
        $max = (int) ($spec['max'] ?? 0);
        if ($max > 0 && count($codes) > $max) {
            $why[] = 'kept ' . implode(', ', array_slice($codes, 0, $max)) . ' of ' . count($codes) . ' countries (at most ' . $max . ')';
            $codes = array_slice($codes, 0, $max);
        }
        return [$codes === [] ? null : array_map('strval', $codes), $why];
    }

    /** @return array{0: ?list<string>, 1: list<string>} */
    private static function terms(array $spec, mixed $value): array
    {
        $why = [];
        $kept = [];
        foreach (self::items($value) as $raw) {
            $t = trim((string) preg_replace('/\s+/u', ' ', $raw), " \t\"'");
            if (($spec['lower'] ?? true) !== false) { $t = mb_strtolower($t); }
            if (is_string($spec['space'] ?? null)) { $t = str_replace(' ', $spec['space'], $t); }
            if ($t === '' || (is_string($spec['pattern'] ?? null) && preg_match(ApiDescription::pattern($spec['pattern']), $t) !== 1)) {
                $why[] = 'left out "' . $raw . '" (' . (string) ($spec['none'] ?? 'not one it takes') . ')';
                continue;
            }
            $kept[$t] = true;
        }
        $terms = array_map('strval', array_keys($kept));
        $max = (int) ($spec['max'] ?? 0);
        if ($max > 0 && count($terms) > $max) {
            $why[] = 'kept the first ' . $max . ' of ' . count($terms);
            $terms = array_slice($terms, 0, $max);
        }
        return [$terms === [] ? null : $terms, $why];
    }

    /** @return array{0: ?array{from?: int, to?: int}, 1: list<string>} */
    private static function numberRange(mixed $value): array
    {
        $why = [];
        $ends = [];
        if (is_array($value) && !array_is_list($value)) {
            foreach (['from' => ['from', 'min', 'at_least', 'gte', 'over', 'above', 'start'], 'to' => ['to', 'max', 'at_most', 'lte', 'under', 'below', 'end']] as $end => $keys) {
                foreach ($keys as $k) { if (isset($value[$k]) && is_scalar($value[$k]) && trim((string) $value[$k]) !== '') { $ends[$end] = trim((string) $value[$k]); break; } }
            }
        } elseif (is_scalar($value) && trim((string) $value) !== '') {
            $s = trim((string) $value);
            if (preg_match('/^(\S+?)\s*(?:\.\.|\bto\b)\s*(\S+)$/i', $s, $m) === 1) { $ends = ['from' => $m[1], 'to' => $m[2]]; }
            elseif (preg_match('/^(?:>=?|at least|over|more than)\s*(.+)$/i', $s, $m) === 1) { $ends = ['from' => $m[1]]; }
            elseif (preg_match('/^(?:<=?|at most|under|less than)\s*(.+)$/i', $s, $m) === 1) { $ends = ['to' => $m[1]]; }
            else { $ends = ['from' => $s]; $why[] = 'one number given, read as its least'; }
        }
        $out = [];
        foreach ($ends as $end => $raw) {
            $n = self::number($raw);
            if ($n === null) { $why[] = 'left out its ' . $end . ' "' . $raw . '" (no number)'; continue; }
            $out[$end] = $n;
        }
        if (isset($out['from'], $out['to']) && $out['from'] > $out['to']) {
            return [null, [...$why, 'left out: its least (' . $out['from'] . ') is above its most (' . $out['to'] . ')']];
        }
        return [$out === [] ? null : $out, $why];
    }

    /** A whole number as a planner writes one (1200, "1,200", "1.2k", "3M"); null when it is none. */
    public static function number(mixed $raw): ?int
    {
        if (is_int($raw)) { return $raw; }
        if (is_float($raw)) { return (int) round($raw); }
        $s = strtolower(str_replace([',', '_', ' '], '', trim((string) $raw)));
        if (preg_match('/^(\d+(?:\.\d+)?)(k|m|b)?$/', $s, $m) !== 1) { return null; }
        $mult = match ($m[2] ?? '') { 'k' => 1_000, 'm' => 1_000_000, 'b' => 1_000_000_000, default => 1 };
        return (int) round((float) $m[1] * $mult);
    }

    /** @return array{0: ?array{from?: string, to?: string}, 1: list<string>} */
    private static function dateRange(mixed $value): array
    {
        $why = [];
        $ends = [];
        if (is_array($value) && !array_is_list($value)) {
            foreach (['from' => ['from', 'after', 'start', 'min', 'since', 'on_or_after'], 'to' => ['to', 'before', 'end', 'max', 'until', 'on_or_before']] as $end => $keys) {
                foreach ($keys as $k) { if (isset($value[$k]) && is_scalar($value[$k]) && trim((string) $value[$k]) !== '') { $ends[$end] = trim((string) $value[$k]); break; } }
            }
        } elseif (is_scalar($value) && trim((string) $value) !== '') {
            $parts = preg_split('/\s+(?:to|until|\.\.)\s+|\s*\.\.\s*/i', trim((string) $value)) ?: [];
            if (count($parts) === 2) { $ends = ['from' => trim($parts[0]), 'to' => trim($parts[1])]; }
            else { $ends = ['from' => trim((string) $value)]; $why[] = 'one day given, read as its start'; }
        }
        $out = [];
        foreach ($ends as $end => $raw) {
            $d = self::date($raw);
            if ($d === null) { $why[] = 'left out its ' . $end . ' "' . $raw . '" (no day)'; continue; }
            $out[$end] = $d;
        }
        if (isset($out['from'], $out['to']) && $out['from'] > $out['to']) {
            return [null, [...$why, 'left out: its start (' . $out['from'] . ') is after its end (' . $out['to'] . ')']];
        }
        return [$out === [] ? null : $out, $why];
    }

    /** A day as YYYY-MM-DD from the forms a planner writes; null when it is none. */
    public static function date(string $s): ?string
    {
        $s = trim($s);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T ].*)?$/', $s, $m) === 1) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
        }
        foreach (self::DATE_FORMATS as $f) {
            $d = \DateTimeImmutable::createFromFormat($f, $s);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($d !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) { return $d->format('Y-m-d'); }
        }
        return null;
    }

    /** @return array{0: ?list<string>, 1: list<string>} */
    private static function choice(array $spec, mixed $value): array
    {
        $why = [];
        $choices = (array) ($spec['choices'] ?? []);
        $byValue = [];
        foreach ($choices as $k => $c) { foreach ((array) ($c['values'] ?? []) as $v) { $byValue[strtolower((string) $v)] = (string) $k; } }
        $picked = [];
        foreach (self::items($value) as $raw) {
            $k = self::key($raw);
            $k = isset($choices[$k]) ? $k : ($byValue[strtolower($raw)] ?? null);
            if ($k === null) { $why[] = 'left out "' . $raw . '" (none of ' . implode(', ', array_keys($choices)) . ')'; continue; }
            $picked[$k] = true;
        }
        // In the description's order.
        $out = array_values(array_filter(array_map('strval', array_keys($choices)), static fn(string $k): bool => isset($picked[$k])));
        return [$out === [] ? null : $out, $why];
    }

    /** @return array{0: ?string, 1: list<string>} */
    private static function text(array $spec, mixed $value): array
    {
        $s = is_array($value) ? implode(' ', array_filter($value, 'is_scalar')) : (is_scalar($value) ? (string) $value : '');
        $words = preg_split('/\s+/u', trim((string) preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $s)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $max = (int) ($spec['max_words'] ?? 0);
        $why = [];
        if ($max > 0 && count($words) > $max) { $why[] = 'kept its first ' . $max . ' words'; $words = array_slice($words, 0, $max); }
        return [$words === [] ? null : implode(' ', $words), $why];
    }
}
