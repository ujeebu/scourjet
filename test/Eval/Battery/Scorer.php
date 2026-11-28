<?php
namespace App\Test\Eval\Battery;

use App\Lib\Engine\Price\PriceBook;
use App\Lib\Harvester\Entity\Countries;

/**
 * A battery case's search scored by rules, offline (no model, no network): from its stored rows and their sources, how many it
 * kept, how many are one entity twice (Duplicates), outside the place it asks for (Places), outside its years or with no year,
 * of another kind (the case's patterns and names), from weak hosts only; how full each column is; which of the entities any
 * good result has it found (must_include); which source paths it used against the ones the case names (Paths), and whether
 * one path or one site gave most of its rows; what it cost (page credits, AI dollars, both as the hosted edition bills them)
 * and what a good row cost. A case passes when every expectation holds; each one that fails says why with the numbers.
 *
 * What rules cannot settle (a company that may not be a startup, a row with no year that may be an online listing) is never
 * counted against the case: such rows are listed as doubtful, for a person to read.
 */
final class Scorer
{
    /** Words a column's name holds when its values are places (app/Config/place_columns.json's, in the battery's languages). */
    private const PLACE_COLUMN = '/address|adresse|direcci|morada|endere|street|city|ciudad|ville|cidade|stadt|town|location|localisation|ubicaci|area|region|country|pays|\bpais\b|\bland\b|place|lieu|lugar|venue|district|quartier|barrio|colonia|bairro|neighbou?rhood|住所|주소/iu';
    private const ADDRESS_COLUMN = '/address|adresse|direcci|morada|endere|street|calle|住所|주소/iu';
    private const WEBSITE_COLUMN = '/website|web ?site|site ?web|sitio|\bweb\b|\burl\b|homepage|instagram/iu';
    private const NAME_COLUMN = '/^(name|nom|nombre|nome|naam|company|agency|restaurant|title|model|product|event|business)\b/iu';
    private const YEAR_COLUMN = '/date|year|when|fecha|annee|année|jahr|datum|edition/iu';
    /** Rows a search keeps before the share of one path or one site among them is judged. */
    public const MIN_ROWS_FOR_PATHS = 10;
    private const CITY_COLUMN ='/\b(city|town|ville|ciudad|cidade|stadt|ort|citta|città|localidad)\b/iu';

    /** How heavily each flag weighs when the worst rows are picked as evidence. */
    private const WEIGHT = ['wrong_kind' => 3, 'outside_place' => 3, 'outside_year' => 3, 'outside_date' => 3, 'duplicate' => 2, 'yearless' => 2, 'undated' => 2, 'weak_host' => 1, 'bad_number' => 1, 'repeated' => 1, 'doubtful' => 0.5];

    /**
     * @param array<string, mixed> $case the case (Battery::case(): defaults applied)
     * @param array<string, mixed> $battery battery.json's shared parts: place_names, weak_hosts, kind_everywhere
     * @param ?array{arm: string, answer: \App\Lib\Engine\Scout\ScoutAnswer} $scout the first answer the case ran with (--scout:
     *        ScoutOption::forCase): its rows from the answer's pages are reported apart from those found beyond them (scout())
     * @return array<string, mixed>
     */
    public static function score(array $case, StoredSearch $s, array $battery = [], ?array $scout = null): array
    {
        $expect = (array) ($case['expect'] ?? []);
        $columns = $s->columns() ?: array_values((array) ($case['columns'] ?? []));
        $kept = $s->kept();
        $n = count($kept);
        $nameCol = self::column($case['name_column'] ?? null, $columns, self::NAME_COLUMN) ?? ($columns[0] ?? 'Name');
        $addressCol = self::column($case['address_column'] ?? null, $columns, self::ADDRESS_COLUMN);
        $websiteCols = array_values(array_filter($columns, static fn(string $c): bool => preg_match(self::WEBSITE_COLUMN, $c) === 1));
        $placeCols = isset($expect['place']['columns']) ? array_values((array) $expect['place']['columns'])
            : array_values(array_filter($columns, static fn(string $c): bool => preg_match(self::PLACE_COLUMN, $c) === 1));
        $placeSpec = (array) ($expect['place'] ?? []);
        $places = new Places($placeSpec, (array) ($battery['place_names'] ?? []));
        $drop = $places->ownWords();
        foreach ((array) ($case['name_words'] ?? []) as $w) { foreach (Text::words((string) $w) as $x) { $drop[$x] = true; } }

        $flags = [];   // row id => list of [flag, why]
        $flag = static function (string $id, string $f, string $why) use (&$flags): void { $flags[$id][] = [$f, $why]; };
        // A column the case names is read where the search keeps it: the same name, else the column whose name holds it
        // ("Day pass price" in "Day pass price (EUR)"), as the drafter may write a column's name its own way.
        $at = static function (?string $c) use ($columns): ?string {
            if ($c === null || in_array($c, $columns, true)) { return $c; }
            $f = Text::fold($c);
            foreach ($columns as $x) { if (Text::fold($x) === $f) { return $x; } }
            foreach ($columns as $x) { $fx = Text::fold($x); if ($f !== '' && (str_contains($fx, $f) || str_contains($f, $fx))) { return $x; } }
            return $c;
        };
        $val = static function (array $r, ?string $c) use ($at): string {
            $c = $at($c);
            return $c !== null && is_scalar($r['fields'][$c] ?? null) ? trim((string) $r['fields'][$c]) : '';
        };
        $hostsOf = static function (array $r): array {
            $h = array_map(static fn($x): string => is_array($x) ? strtolower((string) ($x['host'] ?? '')) : '', (array) ($r['sources'] ?? []));
            $h[] = strtolower((string) ($r['source']['host'] ?? ''));
            return array_values(array_unique(array_filter($h, 'strlen')));
        };
        $urlsOf = static function (array $r): array {
            $u = array_map(static fn($x): string => is_array($x) ? (string) ($x['url'] ?? '') : '', (array) ($r['sources'] ?? []));
            $u[] = (string) ($r['source']['url'] ?? '');
            return array_values(array_unique(array_filter($u, 'strlen')));
        };

        // ── Duplicates ──
        $foldValue = self::valueFolder((array) ($battery['place_names']['countries'] ?? []));
        // What tells two rows of one name apart: the case's columns, else an event's dates (a year asked) and a city column.
        $apartBy = isset($case['apart_by']) ? array_values((array) $case['apart_by']) : array_values(array_filter($columns, static fn(string $c): bool =>
            $c !== $addressCol && (preg_match(self::CITY_COLUMN, $c) === 1 || (isset($expect['year']['from']) && in_array($c, (array) ($expect['year']['columns'] ?? []), true)))));
        $dupInput = array_map(static fn(array $r): array => ['id' => (string) $r['id'], 'name' => $val($r, $nameCol), 'fields' => (array) $r['fields'],
            'address' => $val($r, $addressCol), 'website' => $websiteCols !== [] ? $val($r, $websiteCols[0]) : '', 'urls' => $urlsOf($r),
            'apart' => array_map(static fn(string $c): string => $val($r, $c), $apartBy)], $kept);
        $dups = Duplicates::find($dupInput, $drop, $foldValue);
        $byId = [];
        foreach ($kept as $r) { $byId[(string) $r['id']] = $r; }
        foreach ($dups['pairs'] as $p) { $flag($p['b'], 'duplicate', "one entity with \"" . $val($byId[$p['a']], $nameCol) . "\" ({$p['signal']})"); }

        // ── Place ──
        $place = ['asked' => $places->asked(), 'outside' => 0, 'unknown' => 0, 'columns' => $placeCols];
        if ($places->asked()) {
            foreach ($kept as $r) {
                $text = implode(', ', array_filter(array_map(static fn(string $c): string => $val($r, $c), $placeCols), 'strlen'));
                $v = $places->verdict($text);
                if ($v['verdict'] === 'out') { $place['outside']++; $flag((string) $r['id'], 'outside_place', $v['why']); }
                if ($v['verdict'] === 'unknown') { $place['unknown']++; }
            }
        }

        // ── Years ──
        $year = null;
        if (isset($expect['year']['from'])) {
            $from = (int) $expect['year']['from'];
            $to = (int) ($expect['year']['to'] ?? $from);
            $yearCols = isset($expect['year']['columns']) ? (array) $expect['year']['columns'] : array_values(array_filter($columns, static fn(string $c): bool => preg_match(self::YEAR_COLUMN, $c) === 1));
            $year = ['from' => $from, 'to' => $to, 'outside' => 0, 'yearless' => 0];
            foreach ($kept as $r) {
                $ys = Text::years(implode(' ', array_map(static fn($c): string => $val($r, (string) $c), $yearCols)));
                if ($ys === []) { $ys = Text::years($val($r, $nameCol)); }
                $in = array_filter($ys, static fn(int $y): bool => $y >= $from && $y <= $to);
                if ($ys === []) { $year['yearless']++; $flag((string) $r['id'], 'yearless', 'no year written (' . ($from === $to ? $from : "$from to $to") . ' asked)'); }
                elseif ($in === []) { $year['outside']++; $flag((string) $r['id'], 'outside_year', 'in ' . implode(', ', $ys) . ', not ' . ($from === $to ? $from : "$from to $to")); }
            }
        }

        // ── A date bound (a deadline on or after a day): each row's date in the case's columns, read by the scorer's own rules ──
        $date = null;
        if (isset($expect['date']['after']) || isset($expect['date']['before'])) {
            $after = (string) ($expect['date']['after'] ?? '');
            $before = (string) ($expect['date']['before'] ?? '');
            $dateCols = array_values(array_map('strval', (array) ($expect['date']['columns'] ?? [])));
            $span = trim(($after !== '' ? "on or after $after" : '') . ($after !== '' && $before !== '' ? ' and ' : '') . ($before !== '' ? "on or before $before" : ''));
            $date = ['after' => $after !== '' ? $after : null, 'before' => $before !== '' ? $before : null, 'outside' => 0, 'undated' => 0];
            foreach ($kept as $r) {
                $ds = Text::dates(implode(' ', array_map(static fn(string $c): string => $val($r, $c), $dateCols)), (array) ($expect['date']['languages'] ?? Text::DATE_LANGUAGES));
                $in = array_filter($ds, static fn(string $d): bool => ($after === '' || $d >= $after) && ($before === '' || $d <= $before));
                if ($ds === []) { $date['undated']++; $flag((string) $r['id'], 'undated', 'no day read in ' . implode(', ', $dateCols) . " ($span asked)"); }
                elseif ($in === []) { $date['outside']++; $flag((string) $r['id'], 'outside_date', implode(', ', $ds) . ", not $span"); }
            }
        }

        // ── Kind ──
        $kind = (array) ($expect['kind'] ?? []);
        $wrongRules = [...(array) ($battery['kind_everywhere'] ?? []), ...(array) ($kind['wrong'] ?? [])];
        $kindOut = ['wrong' => 0, 'doubtful' => 0];
        foreach ($kept as $r) {
            $id = (string) $r['id'];
            $name = Text::fold($val($r, $nameCol));
            $wrong = null;
            foreach ($wrongRules as $rule) {
                $rule = is_array($rule) ? $rule : ['pattern' => (string) $rule];
                $subject = isset($rule['column']) ? Text::fold($val($r, (string) $rule['column'])) : $name;
                if ($subject !== '' && preg_match('/' . str_replace('/', '\/', (string) $rule['pattern']) . '/iu', $subject) === 1) {
                    $wrong = (string) ($rule['why'] ?? ('matches ' . $rule['pattern'] . (isset($rule['column']) ? " in {$rule['column']}" : '')));
                    break;
                }
            }
            foreach ($wrong === null ? (array) ($kind['not_names'] ?? []) : [] as $not) {
                if (Text::names($name, Text::fold((string) $not))) { $wrong = "$not, which the case names as another kind"; break; }
            }
            // A hard requirement: a value that does not meet it is another kind; no value leaves it unread (doubtful).
            $doubt = null;
            foreach ($wrong === null ? (array) ($kind['require'] ?? []) : [] as $q) {
                $v = $val($r, (string) $q['column']);
                if ($v === '' || !Text::filled($v)) { $doubt ??= "no {$q['column']}: " . ($q['why'] ?? 'the requirement') . ' unread'; continue; }
                // Met in its folded form or as written: folding turns a link's dots into spaces, and a requirement on a link
                // (github\.com, youtube\.com) is written for the link.
                $re = '/' . str_replace('/', '\/', (string) $q['pattern']) . '/iu';
                if (preg_match($re, Text::fold($v)) !== 1 && preg_match($re, mb_strtolower($v)) !== 1) { $wrong = (string) ($q['why'] ?? "{$q['column']} does not meet the requirement"); break; }
            }
            if ($wrong !== null) { $kindOut['wrong']++; $flag($id, 'wrong_kind', $wrong); continue; }
            if ($doubt === null && ($kind['doubtful_without'] ?? []) !== []) {
                $any = false;
                foreach ((array) $kind['doubtful_without'] as $p) { if (preg_match('/' . str_replace('/', '\/', (string) $p) . '/iu', $name) === 1) { $any = true; break; } }
                if (!$any) { $doubt = 'its name shows no word of the kind'; }
            }
            if ($doubt === null && ($kind['doubtful_if_empty'] ?? []) !== []) {
                $empty = array_filter((array) $kind['doubtful_if_empty'], static fn($c): bool => !Text::filled($val($r, (string) $c)));
                if (count($empty) === count((array) $kind['doubtful_if_empty'])) { $doubt = 'no ' . implode(' and no ', (array) $kind['doubtful_if_empty']) . ': nothing shows it is one'; }
            }
            foreach ($doubt === null ? (array) ($kind['doubtful_if'] ?? []) : [] as $d) {
                $v = $val($r, (string) $d['column']);
                if ($v === '') { continue; }
                $num = Text::number($v);
                $hit = (isset($d['pattern']) && preg_match('/' . str_replace('/', '\/', (string) $d['pattern']) . '/iu', Text::fold($v)) === 1)
                    || (isset($d['below']) && $num !== null && $num < (float) $d['below']) || (isset($d['above']) && $num !== null && $num > (float) $d['above']);
                if ($hit) { $doubt = (string) ($d['why'] ?? "{$d['column']}: $v"); break; }
            }
            if ($doubt !== null) { $kindOut['doubtful']++; $flag($id, 'doubtful', $doubt); }
        }

        // ── Fill, numbers, repeated values ──
        $fill = [];
        foreach ($columns as $c) {
            $filled = 0;
            $placeholders = in_array($c, $websiteCols, true) ? Text::placeholderHosts(array_map(static fn(array $r): array => [$val($r, $nameCol), $val($r, $c)], $kept)) : [];
            foreach ($kept as $r) {
                $v = $r['fields'][$c] ?? null;
                if (!Text::filled($v)) { continue; }
                // A website a directory gave many entities (a placeholder) is no website of the row's.
                $site = $placeholders !== [] && is_scalar($v) ? Text::site((string) $v) : null;
                if ($site !== null && isset($placeholders[$site['host']])) { continue; }
                $filled++;
            }
            $fill[$c] = $n > 0 ? round($filled / $n, 3) : 0.0;
        }
        $numbers = [];
        foreach ((array) ($expect['numbers'] ?? []) as $rule) {
            $c = (string) $rule['column'];
            $bad = 0;
            foreach ($kept as $r) {
                $v = $val($r, $c);
                if ($v === '' || !Text::filled($v)) { continue; }
                $x = !empty($rule['units']) ? Text::count($v) : Text::number($v);
                if ($x === null || (isset($rule['min']) && $x < (float) $rule['min']) || (isset($rule['max']) && $x > (float) $rule['max'])) {
                    $bad++;
                    $flag((string) $r['id'], 'bad_number', "$c \"$v\" is outside " . ($rule['min'] ?? '-') . ' to ' . ($rule['max'] ?? '-'));
                }
            }
            $numbers[$c] = ['bad' => $bad, 'rate' => $n > 0 ? round($bad / $n, 3) : 0.0, 'max_bad_rate' => (float) ($rule['max_bad_rate'] ?? 0.1)];
        }
        $repeated = [];
        foreach ((array) ($expect['unique'] ?? []) as $c) {
            $seen = [];
            $repeated[$c] = 0;
            foreach ($kept as $r) {
                $v = Text::fold($val($r, (string) $c));
                if ($v === '') { continue; }
                if (isset($seen[$v])) { $repeated[$c]++; $flag((string) $r['id'], 'repeated', "$c $v is another row's too"); }
                $seen[$v] = true;
            }
        }

        // ── Weak hosts ──
        $weakList = array_values(array_unique([...(array) ($battery['weak_hosts'] ?? []), ...(array) ($expect['weak_hosts'] ?? [])]));
        $weak = ['rows' => 0, 'hosts' => []];
        foreach ($kept as $r) {
            $hosts = $hostsOf($r);
            if ($hosts === []) { continue; }
            $weakHere = array_values(array_filter($hosts, static fn(string $h): bool => Text::hostIn($h, $weakList)));
            if (count($weakHere) === count($hosts)) {
                $weak['rows']++;
                foreach ($weakHere as $h) { $weak['hosts'][$h] = ($weak['hosts'][$h] ?? 0) + 1; }
                $flag((string) $r['id'], 'weak_host', 'only from ' . implode(', ', $weakHere));
            }
        }
        arsort($weak['hosts']);

        // ── must_include recall ──
        $recall = null;
        if (($expect['must_include'] ?? []) !== []) {
            $in = (array) ($expect['must_include_in'] ?? [$nameCol]);
            $texts = array_map(static fn(array $r): array => ['words' => Text::words(implode(' ', array_map(static fn($c): string => $val($r, (string) $c), $in))),
                'base' => Text::nameParts($val($r, (string) $in[0]), $drop)['base']], $kept);
            $found = [];
            $missing = [];
            foreach ((array) $expect['must_include'] as $entry) {
                $hit = false;
                foreach (explode('|', (string) $entry) as $alias) {
                    $base = Text::nameParts($alias, $drop)['base'];
                    $aliasWords = explode(' ', $base);
                    foreach ($texts as $t) {
                        if ($base !== '' && ($t['base'] === $base || (mb_strlen($base) >= 3 && array_diff($aliasWords, $t['words']) === []))) { $hit = true; break 2; }
                    }
                }
                if ($hit) { $found[] = explode('|', (string) $entry)[0]; } else { $missing[] = explode('|', (string) $entry)[0]; }
            }
            $recall = ['asked' => count((array) $expect['must_include']), 'found' => $found, 'missing' => $missing, 'rate' => round(count($found) / max(1, count((array) $expect['must_include'])), 3)];
        }

        // ── Paths: what the run used (its passes' step families, its rows' discovery) against what the case expects ──
        $expectedPaths = array_values(array_map('strval', (array) ($case['paths'] ?? [])));
        $pathReport = Paths::report($s->runs, $kept, $expectedPaths);

        // ── Cost ──
        $credits = $s->pageCredits();
        $ai = $s->aiUsd();
        $billed = PriceBook::fromFile()->personPaysCredits((int) round($credits), $ai['total']);
        $bad = array_filter($flags, static fn(array $fs): bool => array_filter($fs, static fn(array $f): bool => !in_array($f[0], ['doubtful'], true)) !== []);
        $good = max(0, $n - count(array_intersect_key($bad, $byId)));
        $cost = ['page_credits' => $credits, 'ai_usd' => $ai, 'billed_credits' => $billed, 'minutes' => $s->minutes(), 'passes' => count($s->runs), 'good_rows' => $good,
            'per_good_row' => $good > 0 ? ['page_credits' => round($credits / $good, 1), 'ai_usd' => round($ai['total'] / $good, 4), 'billed_credits' => round($billed / $good, 1)] : null];

        // ── The first answer (--scout): the rows from its pages apart from those found beyond them ──
        $scoutOut = $scout !== null ? self::scout($scout, $kept, $bad, $s->runs, $urlsOf, static fn(array $r): string => $val($r, $nameCol)) : null;

        // ── The verdict ──
        $why = [];
        $rate = static fn(int $x): float => $n > 0 ? round($x / $n, 3) : 0.0;
        $pct = static fn(float $x): string => rtrim(rtrim(number_format(100 * $x, 1), '0'), '.') . '%';
        if ($n < (int) ($expect['min_rows'] ?? 1)) { $why[] = "$n rows kept, at least {$expect['min_rows']} expected"; }
        $dupRate = $rate(count($dups['rows']));
        if ($dupRate > (float) ($expect['max_dup_rate'] ?? 0.05) + 1e-9) { $why[] = 'duplicates ' . $pct($dupRate) . ' (' . count($dups['rows']) . " of $n rows), at most " . $pct((float) ($expect['max_dup_rate'] ?? 0.05)); }
        if ($places->asked()) {
            $place['rate'] = $rate($place['outside']);
            $max = (float) ($placeSpec['max_outside_rate'] ?? 0.05);
            if ($place['rate'] > $max + 1e-9) { $why[] = 'outside the place ' . $pct($place['rate']) . " ({$place['outside']} of $n rows), at most " . $pct($max); }
            if (isset($placeSpec['max_unknown_rate']) && $rate($place['unknown']) > (float) $placeSpec['max_unknown_rate'] + 1e-9) {
                $why[] = 'place unknown ' . $pct($rate($place['unknown'])) . ", at most " . $pct((float) $placeSpec['max_unknown_rate']);
            }
        }
        if ($year !== null) {
            $year['outside_rate'] = $rate($year['outside']);
            $year['yearless_rate'] = $rate($year['yearless']);
            if ($year['outside_rate'] > (float) ($expect['year']['max_outside_rate'] ?? 0) + 1e-9) { $why[] = 'outside the years ' . $pct($year['outside_rate']) . " ({$year['outside']} of $n rows), at most " . $pct((float) ($expect['year']['max_outside_rate'] ?? 0)); }
            if ($year['yearless_rate'] > (float) ($expect['year']['max_yearless_rate'] ?? 0.1) + 1e-9) { $why[] = 'no year ' . $pct($year['yearless_rate']) . " ({$year['yearless']} of $n rows), at most " . $pct((float) ($expect['year']['max_yearless_rate'] ?? 0.1)); }
        }
        if ($date !== null) {
            $date['outside_rate'] = $rate($date['outside']);
            $date['undated_rate'] = $rate($date['undated']);
            $maxOut = (float) ($expect['date']['max_outside_rate'] ?? 0.05);
            $maxUndated = (float) ($expect['date']['max_undated_rate'] ?? 0.2);
            if ($date['outside_rate'] > $maxOut + 1e-9) { $why[] = 'outside the dates ' . $pct($date['outside_rate']) . " ({$date['outside']} of $n rows), at most " . $pct($maxOut); }
            if ($date['undated_rate'] > $maxUndated + 1e-9) { $why[] = 'no day read ' . $pct($date['undated_rate']) . " ({$date['undated']} of $n rows), at most " . $pct($maxUndated); }
        }
        $kindOut['wrong_rate'] = $rate($kindOut['wrong']);
        if ($kindOut['wrong_rate'] > (float) ($kind['max_wrong_rate'] ?? 0.05) + 1e-9) { $why[] = 'another kind ' . $pct($kindOut['wrong_rate']) . " ({$kindOut['wrong']} of $n rows), at most " . $pct((float) ($kind['max_wrong_rate'] ?? 0.05)); }
        foreach ((array) ($expect['fill'] ?? []) as $c => $min) {
            $got = $fill[$at((string) $c)] ?? 0.0;
            if ($got < (float) $min - 1e-9) { $why[] = "$c filled " . $pct($got) . ', at least ' . $pct((float) $min); }
        }
        foreach ($numbers as $c => $x) { if ($x['rate'] > $x['max_bad_rate'] + 1e-9) { $why[] = "$c out of range " . $pct($x['rate']) . " ({$x['bad']} rows), at most " . $pct($x['max_bad_rate']); } }
        foreach ($repeated as $c => $x) { if ($x > 0) { $why[] = "$c repeated on $x rows"; } }
        $weak['share'] = $rate($weak['rows']);
        if ($weak['share'] > (float) ($expect['max_weak_host_share'] ?? 0.15) + 1e-9) { $why[] = 'from weak hosts only ' . $pct($weak['share']) . " ({$weak['rows']} of $n rows: " . implode(', ', array_keys($weak['hosts'])) . '), at most ' . $pct((float) ($expect['max_weak_host_share'] ?? 0.15)); }
        if ($recall !== null && $recall['rate'] < (float) ($expect['min_recall'] ?? 0.5) - 1e-9) { $why[] = 'found ' . count($recall['found']) . " of {$recall['asked']} known entities (missing " . implode(', ', $recall['missing']) . '), at least ' . $pct((float) ($expect['min_recall'] ?? 0.5)); }
        if (isset($expect['max_billed_per_good_row']) && ($cost['per_good_row'] === null || $cost['per_good_row']['billed_credits'] > (float) $expect['max_billed_per_good_row'])) {
            $why[] = 'a good row cost ' . ($cost['per_good_row']['billed_credits'] ?? 'no good row') . " billed credits, at most {$expect['max_billed_per_good_row']}";
        }
        // Paths: a case that expects its rows from several paths fails when one path, or one site, gives most of them (read on
        // ten rows or more: fewer say little about where rows come from).
        $rowPaths = Paths::rowPaths($expectedPaths);
        $topPath = array_key_first($pathReport['rows_by_path']);
        $maxPath = (float) ($expect['max_one_path_share'] ?? 0.8);
        $enough = $n >= self::MIN_ROWS_FOR_PATHS;
        if ($enough && count($rowPaths) >= 2 && $topPath !== null && $rate($pathReport['rows_by_path'][$topPath]) > $maxPath + 1e-9) {
            $why[] = "rows mostly from one path: $topPath " . $pct($rate($pathReport['rows_by_path'][$topPath])) . " ({$pathReport['rows_by_path'][$topPath]} of $n rows), at most "
                . $pct($maxPath) . ' when the case expects ' . implode(', ', $rowPaths);
        }
        $directories = array_values(array_map(static fn(string $p): string => substr($p, 10), array_filter($expectedPaths, static fn(string $p): bool => str_starts_with($p, 'directory:'))));
        $maxHost = (float) ($expect['max_one_host_share'] ?? 0.6);
        foreach ($enough ? $pathReport['rows_by_host'] : [] as $host => $count) {
            if (Text::hostIn((string) $host, $directories)) { continue; }
            if ($rate($count) > $maxHost + 1e-9) { $why[] = "rows mostly from one site: $host " . $pct($rate($count)) . " ($count of $n rows), at most " . $pct($maxHost); }
            break;
        }

        // ── Evidence: the worst rows, the doubtful ones ──
        $rowView = static function (array $r, array $fs) use ($hostsOf, $pathReport): array {
            $values = [];
            foreach ((array) $r['fields'] as $k => $v) { if (Text::filled($v)) { $values[(string) $k] = mb_substr(is_scalar($v) ? (string) $v : (string) json_encode($v), 0, 90); } }
            return ['id' => (string) $r['id'], 'values' => $values, 'hosts' => $hostsOf($r), 'path' => $pathReport['row_path'][(string) $r['id']] ?? null,
                'flags' => array_map(static fn(array $f): string => "{$f[0]}: {$f[1]}", $fs)];
        };
        $weights = [];
        foreach ($flags as $id => $fs) {
            if (!isset($byId[$id])) { continue; }
            $weights[$id] = array_sum(array_map(static fn(array $f): float => (float) (self::WEIGHT[$f[0]] ?? 1), $fs));
        }
        $order = array_keys($weights);
        usort($order, static fn(string $a, string $b): int => [$weights[$b], $a] <=> [$weights[$a], $b]);
        $worst = array_map(static fn(string $id): array => $rowView($byId[$id], $flags[$id]), array_slice(array_values(array_filter($order, static fn(string $id): bool => $weights[$id] >= 1)), 0, 5));
        $doubtful = [];
        $extra = array_flip($dups['rows']);
        foreach ($kept as $r) {
            // A duplicate is read on its first row: listed once.
            if (isset($extra[(string) $r['id']])) { continue; }
            foreach ($flags[(string) $r['id']] ?? [] as $f) {
                if ($f[0] === 'doubtful') { $doubtful[] = ['id' => (string) $r['id'], 'name' => $val($r, $nameCol), 'why' => $f[1], 'hosts' => $hostsOf($r)]; }
            }
        }

        $pairNames = array_map(static fn(array $p): array => ['a' => $val($byId[$p['a']], $nameCol), 'b' => $val($byId[$p['b']], $nameCol), 'signal' => $p['signal']], $dups['pairs']);
        return [
            'case' => (string) ($case['id'] ?? ''), 'request' => (string) ($s->dataset['objective'] ?? $case['request'] ?? ''), 'dataset' => (string) ($s->dataset['id'] ?? ''),
            'status' => $s->dataset['search']['status'] ?? null, 'stop' => $s->dataset['search']['stopReason'] ?? null,
            'pass' => $why === [], 'why' => $why,
            'rows' => ['kept' => $n, 'cut' => count($s->rows) - $n],
            'duplicates' => ['rows' => count($dups['rows']), 'rate' => $dupRate, 'pairs' => $pairNames],
            'place' => $place, 'year' => $year, 'date' => $date, 'kind' => $kindOut, 'fill' => $fill, 'numbers' => $numbers, 'repeated' => $repeated,
            'weak_hosts' => $weak, 'recall' => $recall, 'cost' => $cost, 'worst' => $worst, 'doubtful' => $doubtful,
            'paths' => ['expected' => $expectedPaths, 'used' => $pathReport['used'], 'missing' => $pathReport['missing'], 'rows_by_path' => $pathReport['rows_by_path'],
                'rows_by_host' => array_slice($pathReport['rows_by_host'], 0, 8, true)],
            'flags' => array_map(static fn(array $fs): array => array_map(static fn(array $f): string => $f[0], $fs), array_intersect_key($flags, $byId)),
        ] + ($scoutOut !== null ? ['scout' => $scoutOut] : []);
    }

    /**
     * What a case's search made of its first answer (--scout): the kept rows whose source is a page the answer's rows cite
     * (kept from its pages) and the others (found beyond them), each with its good rows (no flag but doubtful); the answer's
     * rows among the kept rows by name (Engine\Scout\ScoutNames), with the first ones missing; and what its passes' reads of
     * the answer's pages gave, summed over the passes (Engine\Scout\ScoutReads::trace in the run summary's retrospective.v2.scout:
     * pages read, failed, not reached; rows on their page, not on it, named only in its text, on a page not read).
     *
     * @param array{arm: string, answer: \App\Lib\Engine\Scout\ScoutAnswer} $scout
     * @param list<array<string, mixed>> $kept
     * @param array<string, mixed> $bad row id => its flags, for the rows flagged other than doubtful
     * @param list<array<string, mixed>> $runs
     * @param callable(array<string, mixed>): list<string> $urlsOf
     * @param callable(array<string, mixed>): string $nameOf
     * @return array<string, mixed>
     */
    private static function scout(array $scout, array $kept, array $bad, array $runs, callable $urlsOf, callable $nameOf): array
    {
        $answer = $scout['answer'];
        $pages = [];
        foreach ($answer->pages() as $p) { $pages[\App\Lib\Engine\Scout\ScoutAnswer::pageKey($p['url'])] = true; }
        $out = ['arm' => $scout['arm'], 'from' => $answer->from, 'searched' => $answer->searched, 'rows' => count($answer->rows), 'pages' => count($pages),
            'kept_from_its_pages' => 0, 'good_from_its_pages' => 0, 'kept_beyond' => 0, 'good_beyond' => 0];
        foreach ($kept as $r) {
            $fromIt = array_filter($urlsOf($r), static fn(string $u): bool => isset($pages[\App\Lib\Engine\Scout\ScoutAnswer::pageKey($u)])) !== [];
            $good = !isset($bad[(string) $r['id']]);
            $out[$fromIt ? 'kept_from_its_pages' : 'kept_beyond']++;
            if ($good) { $out[$fromIt ? 'good_from_its_pages' : 'good_beyond']++; }
        }
        $names = array_values(array_filter(array_map($nameOf, $kept), 'strlen'));
        $found = 0;
        $missing = [];
        foreach ($answer->rows as $row) {
            $n = $row->name();
            if ($n === '') { continue; }
            $hit = false;
            foreach ($names as $k) { if (\App\Lib\Engine\Scout\ScoutNames::same($n, $k)) { $hit = true; break; } }
            if ($hit) { $found++; } elseif (count($missing) < 10) { $missing[] = $n; }
        }
        $out['its_rows_kept'] = $found;
        $out['its_rows_missing'] = $missing;
        $passes = null;
        foreach ($runs as $run) {
            $t = $run['summary']['retrospective']['v2']['scout'] ?? null;
            if (!is_array($t)) { continue; }
            $passes ??= ['pages_read' => 0, 'pages_failed' => 0, 'pages_not_reached' => 0, 'on_page' => 0, 'not_on_page' => 0, 'named_in_text' => 0, 'unread' => 0];
            // A page is read once, in one pass: what the reads gave adds up. A page not read in one pass (failed, or not reached)
            // may be read in the next: the last pass's count of those stands.
            foreach (['pages_read', 'on_page', 'not_on_page', 'named_in_text'] as $k) { $passes[$k] += (int) ($t[$k] ?? 0); }
            foreach (['pages_failed', 'pages_not_reached', 'unread'] as $k) { $passes[$k] = (int) ($t[$k] ?? 0); }
        }
        $out['passes'] = $passes;
        return $out;
    }

    /** The column a case names, else the first whose name matches $pattern. @param list<string> $columns */
    private static function column(mixed $asked, array $columns, string $pattern): ?string
    {
        if (is_string($asked) && $asked !== '') { return $asked; }
        foreach ($columns as $c) { if (preg_match($pattern, $c) === 1) { return $c; } }
        return null;
    }

    /**
     * How values are folded when rows are compared: folded (Text::fold), each country name replaced by its code, in the app's
     * names and the battery's (Spain, España, Espanya: es), so two rows that differ only by the language of their address are one.
     *
     * @param array<string, list<string>> $extra battery.json place_names.countries
     * @return callable(string): string
     */
    public static function valueFolder(array $extra): callable
    {
        $extraFolded = [];
        foreach ($extra as $code => $names) { foreach ((array) $names as $nm) { $extraFolded[Text::fold((string) $nm)] = strtolower((string) $code); } }
        return static function (string $v) use ($extraFolded): string {
            $f = Text::fold($v);
            foreach (Countries::standard()->inText($v) as $m) {
                if ($m['ambiguous']) { continue; }
                $f = trim(str_replace(' ' . Text::fold($m['name']) . ' ', ' ' . strtolower($m['code']) . ' ', ' ' . $f . ' '));
            }
            foreach ($extraFolded as $nm => $code) { $f = trim(str_replace(' ' . $nm . ' ', ' ' . $code . ' ', ' ' . $f . ' ')); }
            return $f;
        };
    }
}
