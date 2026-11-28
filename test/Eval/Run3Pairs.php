<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{EntityIndex, EntityKeys, MatchResult};
use App\Lib\Harvester\Service\Workbook;

/**
 * The hand-labelled pairs of a ScourJet run (bin/match-eval-run3-sample.php draws them; a person
 * labels them same / different / unsure), each decided again by the CURRENT matcher, never the
 * decision recorded when the sample was drawn.
 *
 * A pair is decided the way Find duplicates decides it, with the run's own rows as context: an
 * index that knows the whole dataset (EntityIndex::emptyFor: the words and keys generic for it,
 * its listing hosts, the places its urls name) holds the side that arrived first, and the other
 * side is matched against it. The pair is merged when the match is that side. Settings are the
 * production defaults: the dataset's own schema, search location and duplicate key, and the
 * generic-token settings of harvester.yml.
 *
 * A side is a stored row, or, for a stored row the run already merged from two hosts, what one
 * host gave for it (its values and sightings from that host only). Such a row is split back
 * into its two sides, in the context too.
 *
 * Unsure pairs count in neither precision nor recall. Recall is over the sample, which is
 * stratified, not over the run.
 */
final class Run3Pairs
{
    /**
     * @param list<DatasetRow> $rows every stored row of the dataset, cut ones included
     * @param array{pairs: list<array>} $sample pairs.json
     * @param array<string, string> $labels pair id => same | different | unsure
     * @param array{share?:float, min_rows?:int} $generic
     */
    public static function measure(Dataset $ds, array $rows, array $sample, array $labels, array $generic): array
    {
        $byId = [];
        foreach ($rows as $r) { $byId[$r->id] = $r; }
        $location = $ds->sources['serp_location'] ?? null;
        $dedup = $ds->dedupKeyUserSet ? $ds->dedupKey : [];
        // What the matcher knows of the search, as a pass and a re-match give it (its kind's words, its city).
        if (class_exists(\App\Lib\Harvester\Entity\SearchContext::class)) { $generic = \App\Lib\Harvester\Entity\SearchContext::with($generic, $ds->sources); }
        // The context of every pair of two stored rows: one index over the dataset, copied per pair.
        $base = EntityIndex::emptyFor(Workbook::arrivalOrder(array_values($byId)), $ds->schema, $location, $dedup, $ds->dedupKeyUserSet, $generic);
        $baseCopy = serialize($base);
        // The words generic for the dataset, by the resolver's own test over the whole dataset (as
        // a re-match seeds it). Code from before that test was public: counted here the same way.
        $isGeneric = method_exists($base, 'isGenericToken')
            ? static fn(string $t): bool => $base->isGenericToken($t)
            : self::genericTest($byId, $ds, $base, $dedup, $generic);

        $c = ['labelled' => 0, 'unsure' => 0, 'tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0];
        $stored = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0];
        $wrong = [];
        $changed = [];
        foreach ((array) ($sample['pairs'] ?? []) as $p) {
            $label = $labels[$p['id']] ?? null;
            if (!in_array($label, ['same', 'different', 'unsure'], true)) { continue; }
            $c['labelled']++;
            if ($label === 'unsure') { $c['unsure']++; continue; }
            $ra = $byId[(string) $p['a']['row']] ?? null;
            $rb = $byId[(string) $p['b']['row']] ?? null;
            if ($ra === null || $rb === null) {
                throw new \RuntimeException("pair {$p['id']}: row {$p['a']['row']} or {$p['b']['row']} is not in the run's rows");
            }
            if ($ra->id === $rb->id) {
                // One stored row seen on two hosts: its two sides, in a context that has them instead of it.
                $a = self::sideOf($ra, self::hostOf((array) ($p['a']['sources'][0] ?? [])), '@a');
                $b = self::sideOf($rb, self::hostOf((array) ($p['b']['sources'][0] ?? [])), '@b');
                $ctx = $byId;
                unset($ctx[$ra->id]);
                $ctx[$a->id] = $a;
                $ctx[$b->id] = $b;
                $index = EntityIndex::emptyFor(Workbook::arrivalOrder(array_values($ctx)), $ds->schema, $location, $dedup, $ds->dedupKeyUserSet, $generic);
            } else {
                [$a, $b] = [$ra, $rb];
                $index = unserialize($baseCopy);
            }
            [$first, $second] = Workbook::arrivalOrder([$a, $b]);
            $index->addRow($first);
            $m = $index->match($second->fields, self::sightingsOf($second), $second->fieldSources);
            $merged = $m->kind === MatchResult::MERGE && (string) $m->rowId === $first->id;

            $k = $label === 'same' ? ($merged ? 'tp' : 'fn') : ($merged ? 'fp' : 'tn');
            $c[$k]++;
            $wasMerged = ($p['matcher'] ?? '') === 'merged';
            $stored[$label === 'same' ? ($wasMerged ? 'tp' : 'fn') : ($wasMerged ? 'fp' : 'tn')]++;
            if ($merged !== $wasMerged) { $changed[] = $p['id']; }
            if ($k === 'fp' || $k === 'fn') {
                $why = self::why($k, $m, $first, $second, $ds, $index, $isGeneric);
                $wrong[] = ['id' => $p['id'], 'kind' => $k === 'fp' ? 'wrong merge' : 'missed', 'stratum' => $p['stratum'],
                    'decision' => $m->kind . ($m->via !== null ? " via {$m->via}" : ''),
                    'a' => ['row' => $first->id, 'fields' => $first->fields, 'hosts' => self::hosts($first)],
                    'b' => ['row' => $second->id, 'fields' => $second->fields, 'hosts' => self::hosts($second)]] + $why;
            }
        }
        $patterns = array_count_values(array_column($wrong, 'pattern'));
        arsort($patterns);
        return $c + self::rates($c) + [
            'pairs' => count((array) ($sample['pairs'] ?? [])),
            'drawn_at_commit' => $sample['commit'] ?? null,
            'stored_decision' => $stored + self::rates($stored),
            'changed_since_drawn' => $changed,
            'wrong' => $wrong,
            'patterns' => $patterns,
        ];
    }

    /**
     * The operator's labels (labels.json), and the same with labels-overrides.json applied: pairs
     * re-labelled under a rule the operator gave after labelling (each with both names and its
     * reason). labels.json itself is never edited.
     *
     * @return array{labels: array<string, string>, raw: array<string, string>, overridden: list<string>}
     */
    public static function labels(string $benchDir): array
    {
        $file = json_decode((string) file_get_contents("$benchDir/labels.json"), true);
        $raw = array_map('strval', (array) ($file['labels'] ?? $file));
        $labels = $raw;
        $overridden = [];
        $o = is_file("$benchDir/labels-overrides.json") ? json_decode((string) file_get_contents("$benchDir/labels-overrides.json"), true) : [];
        foreach ((array) ($o['overrides'] ?? []) as $id => $entry) {
            $label = (string) ($entry['label'] ?? '');
            if (isset($raw[$id]) && in_array($label, ['same', 'different', 'unsure'], true) && $raw[$id] !== $label) {
                $labels[$id] = $label;
                $overridden[] = (string) $id;
            }
        }
        return ['labels' => $labels, 'raw' => $raw, 'overridden' => $overridden];
    }

    /** @return array{precision: float|null, recall: float|null, f1: float|null} */
    private static function rates(array $c): array
    {
        $p = $c['tp'] + $c['fp'] > 0 ? (float) ($c['tp'] / ($c['tp'] + $c['fp'])) : null;
        $r = $c['tp'] + $c['fn'] > 0 ? (float) ($c['tp'] / ($c['tp'] + $c['fn'])) : null;
        $f1 = $p !== null && $r !== null && $p + $r > 0 ? 2 * $p * $r / ($p + $r) : null;
        return ['precision' => $p, 'recall' => $r, 'f1' => $f1];
    }

    /**
     * Why the matcher got a pair wrong, from the signals its rules look at (EntityKeys, keyed as
     * the index keys them; name words generic for the dataset left out): a pattern shared by
     * pairs alike, and the details.
     *
     * @param callable(string): bool $isGeneric
     * @return array{pattern: string, why: string, signals: array<string, mixed>}
     */
    private static function why(string $k, MatchResult $m, DatasetRow $a, DatasetRow $b, Dataset $ds, EntityIndex $index, callable $isGeneric): array
    {
        $n = $index->normalizer();
        $ka = EntityKeys::of($a->fields, $ds->schema, $n, $index->dedupSpec(), $a->fieldSources, $index->localityOf($a));
        $kb = EntityKeys::of($b->fields, $ds->schema, $n, $index->dedupSpec(), $b->fieldSources, $index->localityFor($b->fields, self::sightingsOf($b)));
        // Keys generic for the dataset (a listing's own switchboard) are no keys: listed apart.
        $generic = [];
        foreach ($index->genericKeys() as $g) { $generic[$g['key'] . ' ' . $g['value']] = true; }
        $shared = [];
        $sharedGeneric = [];
        foreach ($ka->agreeingKinds($kb) as $kind) {
            foreach (array_intersect($ka->strong[$kind] ?? [], $kb->strong[$kind] ?? []) as $v) {
                if (isset($generic["$kind $v"])) { $sharedGeneric[] = "$kind $v"; } else { $shared[] = "$kind $v"; }
            }
        }
        $common = array_values(array_intersect($ka->core($isGeneric), $kb->core($isGeneric)));
        $s = [
            'shared_keys' => $shared,
            'generic_keys_shared' => $sharedGeneric,
            'strong_conflict' => $ka->strongConflict($kb),
            'names_compatible' => $ka->identityCompatible($kb, $isGeneric),
            'names_match' => $ka->identityMatches($kb, $isGeneric),
            'names_thin' => $ka->identityThin($kb, $isGeneric),
            'name_words_in_common' => $common,
            'two_scripts' => self::script($a) !== self::script($b) && self::script($a) !== '' && self::script($b) !== '',
            'place_on_both' => $ka->locality !== [] && $kb->locality !== [],
            'places_agree' => $ka->localityAgrees($kb, false),
        ];
        if ($k === 'fp') {
            $why = "merged via {$m->via}" . ($shared !== [] ? ' on ' . implode(', ', $shared) : '');
            return ['pattern' => "wrong merge via {$m->via}", 'why' => $why, 'signals' => $s];
        }
        if ($shared !== []) {
            $on = 'they share ' . implode(', ', $shared);
            [$pattern, $why] = match (true) {
                $s['two_scripts'] => ['shared key, names in two scripts', "$on, but one name is written in another script, so the names never agree"],
                !$s['names_compatible'] && $common === [] => ['shared key, names with no word in common', "$on, but the names have no word in common (one may name the practice, the other a person)"],
                !$s['names_compatible'] => ['shared key, names conflict', "$on, but the names conflict (differing initials, or neither name contains the other): " . implode(' ', $common) . ' in common'],
                $s['strong_conflict'] => ['shared key, another key conflicts', "$on, but another email, phone or website disagrees"],
                default => ['shared key, names agree but too thin', "$on and the names agree, but the shorter name is thin and nothing else backs it (or the key is a line shared between outlets)"],
            };
            return ['pattern' => $pattern, 'why' => $why, 'signals' => $s];
        }
        [$pattern, $why] = match (true) {
            $s['strong_conflict'] => ['names alike, keys conflict', 'no shared key, and their phones (or emails, websites) differ'],
            !$s['names_compatible'] => ['no shared key, names conflict', 'no shared key, and the names conflict (differing initials, or neither name contains the other)' . ($common !== [] ? ': ' . implode(' ', $common) . ' in common' : '')],
            !$s['names_match'] => ['no shared key, names do not match', 'no shared key, and the names share fewer than 2 words of 3+ characters once generic words are left out' . ($common !== [] ? ' (' . implode(' ', $common) . ' in common)' : '')],
            !$s['place_on_both'] => ['names match, no key and no place on both sides', 'the names match, but there is no shared key and not both sides have a place to agree on'],
            default => ['names match, places disagree', 'the names match, but their places disagree'],
        };
        return ['pattern' => $pattern, 'why' => $why, 'signals' => $s];
    }

    /**
     * For measured code without EntityIndex::isGenericToken (--code on an older tree): the words
     * generic for the dataset counted on its rows as a re-match seeds them, carried by more than
     * the generic share of rows and more than the generic minimum.
     *
     * @param array<string, DatasetRow> $rows
     * @return callable(string): bool
     */
    private static function genericTest(array $rows, Dataset $ds, EntityIndex $index, array $dedup, array $generic): callable
    {
        $n = $index->normalizer();
        $count = [];
        foreach ($rows as $row) {
            foreach (EntityKeys::of($row->fields, $ds->schema, $n, $dedup)->lookupTokens() as $t) { $count[$t] = ($count[$t] ?? 0) + 1; }
        }
        $share = (float) ($generic['share'] ?? 0.05);
        $min = (int) ($generic['min_rows'] ?? 3);
        $total = count($rows);
        return static fn(string $t): bool => ($m = $count[$t] ?? 0) > $min && $m > $total * $share;
    }

    /** 'arabic', 'latin' or '' (no letters): the script of a row's identity value. */
    private static function script(DatasetRow $row): string
    {
        $v = '';
        foreach ($row->fields as $f) {
            if (is_string($f) && trim($f) !== '') { $v = $f; break; }
        }
        if (preg_match('/\p{Arabic}/u', $v)) { return 'arabic'; }
        return preg_match('/\p{Latin}/u', $v) ? 'latin' : '';
    }

    /**
     * What one host gave for a stored row: the values it gave (the first per field) with their
     * sources, and its sightings. Its id is the row's with $suffix; its arrival is the row's.
     */
    public static function sideOf(DatasetRow $row, string $host, string $suffix): DatasetRow
    {
        $fields = [];
        $fs = [];
        foreach (array_keys($row->fields) as $name) {
            foreach ((array) ($row->fieldSources[$name] ?? []) as $e) {
                if (!is_array($e) || self::hostOf($e) !== $host) { continue; }
                $v = $e['value'] ?? '';
                if (!isset($fields[$name]) && $v !== '' && $v !== null) { $fields[$name] = $v; }
                $fs[$name][] = $e;
            }
        }
        $sightings = array_values(array_filter(self::sightingsOf($row), static fn(array $s): bool => self::hostOf($s) === $host));
        if ($fields === [] || $sightings === []) {
            throw new \RuntimeException("row {$row->id} has nothing from $host");
        }
        $source = self::hostOf($row->source) === $host ? $row->source : $sightings[0];
        return new DatasetRow($row->id . $suffix, $row->datasetId, $row->cycle, $fields, $source, [], $row->qualityScore,
            $row->reviewState, null, '', $fs, $sightings);
    }

    /** @return list<array> the row's first source and every listing it was seen on */
    private static function sightingsOf(DatasetRow $row): array
    {
        return array_values(array_filter(array_merge([$row->source], $row->sources), static fn($s): bool => is_array($s) && $s !== []));
    }

    /** @return list<string> */
    private static function hosts(DatasetRow $row): array
    {
        $out = [];
        foreach (self::sightingsOf($row) as $s) {
            $h = self::hostOf($s);
            if ($h !== '') { $out[$h] = true; }
        }
        return array_keys($out);
    }

    public static function hostOf(array $s): string
    {
        $h = strtolower((string) ($s['host'] ?? '') ?: (string) (parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST) ?: ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
