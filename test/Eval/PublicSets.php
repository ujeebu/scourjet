<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Domain\{DatasetRow, WorkspaceContext};
use App\Lib\Harvester\Entity\{EntityIndex, EntityKeys, MatchResult, MergePolicy, Normalizer};
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{Rows, RunServiceFactory};

/**
 * The public entity-matching benchmarks (bin/fetch-match-benchmarks.sh) run through the matcher
 * as production runs it, scored on their labelled pairs. Used by bin/match-eval.php (full report)
 * and bin/regression.php (gated metrics).
 *
 * Each benchmark's two tables become one dataset's rows: a schema per benchmark (the name or
 * title is the identity field), each record seen on its table's host (abt.test, buy.test, ...).
 * The rows go through the matcher with its defaults (harvester.yml) and no tuning per benchmark:
 *   rematch  Find duplicates as a dry run (RunService::rematch over file-backed storage in a
 *            temporary folder), the stored rows replayed in arrival order;
 *   ingest   the pass's row writer path: each record matched against the rows saved before it
 *            (EntityIndex::match), merged (MergePolicy::merge) or added.
 *
 * Merges are folded into clusters; every cross-source pair in a cluster is a proposed match,
 * scored on the benchmark's labelled pairs (test split, and all splits: nothing is trained, so
 * every split is held out). Proposed pairs no split labels are counted apart.
 *
 * A sample (sample()) keeps 1 in N of table A's records (by a hash of the id, so the same ones
 * every time), every table B record a kept A record is labelled against, and 1 in N of the other
 * B records; it is scored on the labelled pairs whose A record is kept.
 */
final class PublicSets
{
    /**
     * Per benchmark: the two tables' hosts, the search scope (a real search for these restaurants
     * would be scoped to the US), the schema, and how a csv column maps to a field.
     */
    public const SPECS = [
        'abt-buy' => ['hosts' => ['abt.test', 'buy.test'], 'location' => null, 'clean' => false,
            'columns' => ['name' => 'name', 'description' => 'description', 'price' => 'price'],
            'schema' => [['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
                ['name' => 'description', 'type' => 'text'], ['name' => 'price', 'type' => 'price']]],
        'amazon-google' => ['hosts' => ['amazon.test', 'google.test'], 'location' => null, 'clean' => false,
            'columns' => ['title' => 'title', 'manufacturer' => 'manufacturer', 'price' => 'price'],
            'schema' => [['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
                ['name' => 'manufacturer', 'type' => 'string'], ['name' => 'price', 'type' => 'price']]],
        'walmart-amazon' => ['hosts' => ['walmart.test', 'amazon.test'], 'location' => null, 'clean' => false,
            'columns' => ['title' => 'title', 'category' => 'category', 'brand' => 'brand', 'modelno' => 'modelno', 'price' => 'price'],
            'schema' => [['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
                ['name' => 'category', 'type' => 'string'], ['name' => 'brand', 'type' => 'string'],
                ['name' => 'modelno', 'type' => 'string'], ['name' => 'price', 'type' => 'price']]],
        'dblp-acm' => ['hosts' => ['dblp.test', 'acm.test'], 'location' => null, 'clean' => false,
            'columns' => ['title' => 'title', 'authors' => 'authors', 'venue' => 'venue', 'year' => 'year'],
            'schema' => [['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
                ['name' => 'authors', 'type' => 'text'], ['name' => 'venue', 'type' => 'string'], ['name' => 'year', 'type' => 'date']]],
        'dblp-scholar' => ['hosts' => ['dblp.test', 'scholar.test'], 'location' => null, 'clean' => false,
            'columns' => ['title' => 'title', 'authors' => 'authors', 'venue' => 'venue', 'year' => 'year'],
            'schema' => [['name' => 'title', 'type' => 'string', 'role' => 'identity', 'required' => true],
                ['name' => 'authors', 'type' => 'text'], ['name' => 'venue', 'type' => 'string'], ['name' => 'year', 'type' => 'date']]],
        'fodors-zagat' => ['hosts' => ['fodors.test', 'zagat.test'], 'location' => 'United States', 'clean' => true,
            'columns' => ['name' => 'name', 'addr' => 'address', 'city' => 'city', 'phone' => 'phone', 'type' => 'cuisine'],
            'schema' => [['name' => 'name', 'type' => 'string', 'role' => 'identity', 'required' => true],
                ['name' => 'address', 'type' => 'address'], ['name' => 'city', 'type' => 'string'],
                ['name' => 'phone', 'type' => 'phone'], ['name' => 'cuisine', 'type' => 'string']]],
    ];

    /**
     * One benchmark, measured.
     *
     * @param string $mode rematch | ingest
     * @param array{share?:float, min_rows?:int} $generic the matcher's generic-token settings
     * @param int $sampleEvery 1: the whole benchmark; N > 1: the 1-in-N sample (sample())
     */
    public static function evaluate(string $name, string $dir, string $mode, array $generic, int $examples = 10, int $sampleEvery = 1): array
    {
        $spec = self::SPECS[$name];
        $t0 = microtime(true);
        $a = self::readTable("$dir/tableA.csv", $spec, 'A');
        $b = self::readTable("$dir/tableB.csv", $spec, 'B');
        $splits = [];
        $labelledAll = [];
        foreach (['train', 'valid', 'test'] as $split) {
            $splits[$split] = self::readLabels("$dir/$split.csv");
            array_push($labelledAll, ...$splits[$split]);
        }
        if ($sampleEvery > 1) {
            [$a, $b] = self::sample($a, $b, $labelledAll, $sampleEvery);
            foreach ($splits as $split => $pairs) {
                $splits[$split] = array_values(array_filter($pairs, static fn(array $p): bool => isset($a[$p[0]])));
            }
            $labelledAll = array_merge($splits['train'], $splits['valid'], $splits['test']);
        }
        $records = $a + $b;   // arrival order: table A, then table B
        $merges = $mode === 'rematch' ? self::viaRematch($name, $spec, $records) : self::viaIngest($spec, $records, $generic);
        $clusters = MatchScore::clusters($merges);
        $pairs = MatchScore::proposedPairs($clusters, static fn(string $id): string => $id[0], 'A');

        $labelledKeys = [];
        foreach ($labelledAll as [$l, $r]) { $labelledKeys["$l|$r"] = true; }
        $test = MatchScore::score($pairs['cross'], $splits['test']);
        $all = MatchScore::score($pairs['cross'], $labelledAll);
        $unlabelled = array_keys(array_diff_key($pairs['cross'], $labelledKeys));

        // Wrong merges: test split first, then the others.
        $wrong = array_values(array_unique(array_merge($test['false_positives'], $all['false_positives'])));
        $show = static fn(array $keys): array => array_map(static function (string $k) use ($records): array {
            [$l, $r] = explode('|', $k);
            return ['pair' => $k, 'a' => $records[$l]['fields'] ?? [], 'b' => $records[$r]['fields'] ?? []];
        }, array_slice($keys, 0, $examples));
        $strip = static fn(array $s): array => array_diff_key($s, ['false_positives' => 0, 'false_negatives' => 0]);

        return [
            'records' => ['A' => count($a), 'B' => count($b)],
            'sample_every' => $sampleEvery,
            'merges' => count($merges),
            'clusters' => count($clusters),
            'proposed_cross_pairs' => count($pairs['cross']),
            'same_source_pairs' => $pairs['same_source'],
            'unlabelled_proposals' => count($unlabelled),
            'test' => $strip($test),
            'all_splits' => $strip($all),
            'wrong_merges' => count($wrong),
            'wrong_merge_pairs' => $wrong,
            'wrong_merge_examples' => $show($wrong),
            'missed_examples' => $show($test['false_negatives']),
            'unlabelled_examples' => $show($unlabelled),
            'gates' => self::gates($spec, $records, $splits['test'], $generic),
            'seconds' => round(microtime(true) - $t0, 1),
        ];
    }

    /**
     * The 1-in-$every sample: table A records whose id hashes to 0 mod $every, the B records a
     * kept A record is labelled against (match or not), and 1 in $every of the other B records.
     *
     * @param array<string, array> $a
     * @param array<string, array> $b
     * @param list<array{0: string, 1: string, 2: int}> $labelled
     * @return array{0: array<string, array>, 1: array<string, array>} in table order
     */
    public static function sample(array $a, array $b, array $labelled, int $every): array
    {
        $kept = static fn(string $id): bool => crc32($id) % $every === 0;
        $a = array_filter($a, $kept, ARRAY_FILTER_USE_KEY);
        $partners = [];
        foreach ($labelled as [$l, $r]) {
            if (isset($a[$l])) { $partners[$r] = true; }
        }
        $b = array_filter($b, static fn(string $id): bool => isset($partners[$id]) || $kept($id), ARRAY_FILTER_USE_KEY);
        return [$a, $b];
    }

    /**
     * Why the test pairs were or weren't proposed: per labelled pair, the signals the resolver's
     * rules look at (EntityKeys, over the whole benchmark: generic name words counted on every
     * record, as a re-match seeds them). A diagnostic, not the matcher: it counts which gate a pair
     * meets, and what the name rule alone would score on these pairs (a counterfactual, never a
     * setting). Null for code without these checks.
     *
     * @param list<array{0: string, 1: string, 2: int}> $labelled
     */
    public static function gates(array $spec, array $records, array $labelled, array $generic): ?array
    {
        if (!method_exists(EntityKeys::class, 'localityAgrees') || !method_exists(EntityKeys::class, 'core')) { return null; }
        $n = Normalizer::forLocation($spec['location']);
        $keys = [];
        $count = [];
        foreach ($records as $id => $rec) {
            $keys[$id] = EntityKeys::of($rec['fields'], $spec['schema'], $n);
            foreach ($keys[$id]->lookupTokens() as $t) { $count[$t] = ($count[$t] ?? 0) + 1; }
        }
        $share = (float) ($generic['share'] ?? 0.05);
        $min = (int) ($generic['min_rows'] ?? 3);
        $total = count($records);
        $isGeneric = static fn(string $t): bool => ($m = $count[$t] ?? 0) > $min && $m > $total * $share;
        $out = ['pos' => [], 'neg' => [], 'examples' => []];
        foreach ($labelled as [$l, $r, $label]) {
            if (!isset($keys[$l], $keys[$r])) { continue; }
            [$ka, $kb] = [$keys[$l], $keys[$r]];
            $side = $label === 1 ? 'pos' : 'neg';
            $flags = [
                'shared_strong_key' => $ka->agreeingKinds($kb) !== [],
                'strong_conflict' => $ka->strongConflict($kb),
                'names_compatible' => $ka->identityCompatible($kb, $isGeneric),
                'name_rule' => $ka->identityMatches($kb, $isGeneric),
                'place_on_both' => $ka->locality !== [] && $kb->locality !== [],
                'places_agree' => $ka->localityAgrees($kb, false),
            ];
            $flags['name_rule_without_conflict'] = $flags['name_rule'] && !$flags['strong_conflict'];
            foreach ($flags as $k => $v) { $out[$side][$k] = ($out[$side][$k] ?? 0) + ($v ? 1 : 0); }
            // A few pairs of each kind the rules get wrong or would: matches whose names fail the
            // name rule, and non-matches the name rule alone would merge.
            $kind = $label === 1 ? (!$flags['name_rule'] ? 'match_names_differ' : null) : ($flags['name_rule_without_conflict'] ? 'non_match_names_agree' : null);
            if ($kind !== null && count($out['examples'][$kind] ?? []) < 3) {
                $out['examples'][$kind][] = ['pair' => "$l|$r", 'a' => $records[$l]['fields'], 'b' => $records[$r]['fields']];
            }
            $out[$side]['pairs'] = ($out[$side]['pairs'] ?? 0) + 1;
        }
        $tp = $out['pos']['name_rule_without_conflict'] ?? 0;
        $fp = $out['neg']['name_rule_without_conflict'] ?? 0;
        $out['name_rule_alone'] = ['precision' => $tp + $fp > 0 ? $tp / ($tp + $fp) : null,
            'recall' => ($out['pos']['pairs'] ?? 0) > 0 ? $tp / $out['pos']['pairs'] : null];
        return $out;
    }

    /** @return array<string, array{fields: array, host: string}> record id => record, in table order */
    public static function readTable(string $file, array $spec, string $side): array
    {
        $h = fopen($file, 'r');
        $header = fgetcsv($h, null, ',', '"', '');
        $out = [];
        while (($line = fgetcsv($h, null, ',', '"', '')) !== false) {
            if ($line === [null]) { continue; }
            $row = array_combine($header, array_pad(array_slice($line, 0, count($header)), count($header), ''));
            $fields = [];
            foreach ($spec['columns'] as $col => $field) {
                $v = trim((string) ($row[$col] ?? ''));
                $fields[$field] = $spec['clean'] ? self::cleanValue($v) : $v;
            }
            $out[self::recordId($side, (string) $row['id'])] = ['fields' => $fields, 'host' => $spec['hosts'][$side === 'A' ? 0 : 1]];
        }
        fclose($h);
        return $out;
    }

    /** Ids that sort in table order: A000012 (table A, row 12). */
    public static function recordId(string $side, string $id): string
    {
        return $side . sprintf('%06d', (int) $id);
    }

    /**
     * The Fodors-Zagat tables of this collection keep a tokenizer's quoting: "` arnie morton \ 's
     * of chicago '". Undone the same way on both sides.
     */
    public static function cleanValue(string $v): string
    {
        $v = str_replace(["\\ '", " 's"], ["'", "'s"], $v);
        $v = trim($v, " `'");
        return trim(preg_replace('/\s+/', ' ', $v) ?? $v);
    }

    /** @return list<array{0: string, 1: string, 2: int}> */
    public static function readLabels(string $file): array
    {
        $h = fopen($file, 'r');
        fgetcsv($h, null, ',', '"', '');
        $out = [];
        while (($line = fgetcsv($h, null, ',', '"', '')) !== false) {
            if (count($line) < 3) { continue; }
            $out[] = [self::recordId('A', $line[0]), self::recordId('B', $line[1]), (int) $line[2]];
        }
        fclose($h);
        return $out;
    }

    private static function sighting(string $id, array $record): array
    {
        return ['host' => $record['host'], 'url' => 'https://' . $record['host'] . '/item/' . ltrim(substr($id, 1), '0'), 'at' => '2026-11-12T09:00:00Z'];
    }

    /**
     * Find duplicates as a dry run, over the records saved as a dataset's rows in a temporary
     * file-backed storage (removed afterwards).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function viaRematch(string $name, array $spec, array $records): array
    {
        $dir = sys_get_temp_dir() . '/sj_match_eval_' . getmypid() . '_' . $name;
        self::removeTree($dir);
        mkdir($dir, 0777, true);
        try {
            $svc = RunServiceFactory::fileBacked($dir);
            $sources = ['mode' => 'search'] + ($spec['location'] !== null ? ['serp_location' => $spec['location']] : []);
            $ds = $svc->createCustomDataset(WorkspaceContext::default(), "match eval $name", $spec['schema'], $sources)->id;
            // The default a plan gives a dataset: the first column, not set by the user.
            $svc->updateDataset($ds, ['dedupKey' => [$spec['schema'][0]['name']], 'dedupKeyUserSet' => false]);
            $repo = new FileRowRepository($dir . '/rows');
            foreach ($records as $id => $rec) {
                $seen = self::sighting($id, $rec);
                $repo->save(new DatasetRow($id, $ds, 1, $rec['fields'], $seen, [], 50, 'pending', null, 'raw:' . $id,
                    Rows::fieldSourcesFor($rec['fields'], $seen), [$seen]));
            }
            $result = $svc->rematch($ds, true);
            return array_map(static fn(array $m): array => [(string) $m['keep'], (string) $m['merged']], $result['merges']);
        } finally {
            self::removeTree($dir);
        }
    }

    /**
     * The pass's row writer path (PassRowWriter::write), in memory: each record is matched against
     * the rows before it; a match merges into that row, otherwise the record is a new row.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function viaIngest(array $spec, array $records, array $generic): array
    {
        $schema = $spec['schema'];
        $index = EntityIndex::fromRows([], $schema, $spec['location'], [$schema[0]['name']], false, $generic);
        $policy = new MergePolicy($schema, Normalizer::forLocation($spec['location']));
        /** @var array<string, DatasetRow> $rows */
        $rows = [];
        $merges = [];
        foreach ($records as $id => $rec) {
            $seen = self::sighting($id, $rec);
            $m = $index->match($rec['fields'], [$seen]);
            if ($m->kind === MatchResult::MERGE && isset($rows[(string) $m->rowId])) {
                $target = (string) $m->rowId;
                $rows[$target] = $policy->merge($rows[$target], $rec['fields'], $seen);
                $merges[] = [$target, $id];
                self::reindex($index, $rows[$target]);
                continue;
            }
            $rows[$id] = new DatasetRow($id, 'eval', 1, $rec['fields'], $seen, [], 50, 'pending', null, 'raw:' . $id,
                Rows::fieldSourcesFor($rec['fields'], $seen), [$seen]);
            self::reindex($index, $rows[$id]);
        }
        return $merges;
    }

    private static function reindex(EntityIndex $index, DatasetRow $row): void
    {
        if (method_exists($index, 'addRow')) { $index->addRow($row); return; }
        $index->add($row->id, $row->fields, $row->fieldSources);
    }

    /** Removes a folder and what it holds. A symbolic link is removed, never followed. */
    public static function removeTree(string $path): void
    {
        if (is_link($path)) { unlink($path); return; }
        if (!is_dir($path)) { return; }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
        rmdir($path);
    }
}
