<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Repository\File\{FileDatasetRepository, FileRowRepository};

/**
 * What the attribution rules change in a dataset's stored cells, measured offline
 * (AttributionReplay): each cell that would be removed or changed, or whose row would be cut,
 * with its reason, host and pattern; the cells only flagged shared or as their practice's
 * contact; and, against a list of cells
 * that must stay (test/regression/attribution-keep.json: a reviewer's list of correct values),
 * the false removals.
 *
 * The datasets are read from a frozen copy (snapshot()): storage/benchmarks/attribution-eval/
 * snapshot holds every dataset's definition and rows but run 3's (Run3Snapshot holds those and
 * its saved pages); the other datasets' pages are AttributionPages'.
 */
final class AttributionEval
{
    public const KEEP_LIST = 'test/regression/attribution-keep.json';

    /**
     * @param list<DatasetRow> $rows every stored row of the dataset
     * @param callable(string): list<string> $copies
     * @param list<string> $keep cell ids (row id . '.' . field) that must stay as they are
     * @return array{rows:int, changed:int, tagged:int, practice:int, cut:int, by_pattern: array<string,int>, by_host: array<string,int>, by_reason: array<string,int>,
     *               cells: array<string, array{from:string, to:string, reason:string, pattern:string, host:string, entity:string}>, false_removals: list<string>}
     */
    public static function measure(Dataset $ds, array $rows, callable $copies, array $keep = []): array
    {
        $out = AttributionReplay::run($ds, $rows, $copies);
        $after = [];
        foreach ($out['rows'] as $r) { $after[$r->id] = $r; }
        $reasons = [];
        foreach ($out['changes'] as $c) { $reasons[$c['row'] . "\0" . $c['field']][] = $c; }
        $types = \App\Lib\Harvester\Entity\SchemaFields::types($ds->schema);
        $idField = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($ds->schema) ?? '';
        $m = ['rows' => count($rows), 'changed' => 0, 'tagged' => 0, 'practice' => 0, 'cut' => count($out['cut']), 'by_pattern' => [], 'by_host' => [], 'by_reason' => [], 'cells' => [], 'false_removals' => []];
        foreach ($rows as $before) {
            if ($before->reviewState === 'cut') { continue; }
            $a = $after[$before->id];
            foreach (array_keys($types) as $name) {
                $b = $before->fields[$name] ?? null;
                if ($b === null || $b === '' || $b === []) { continue; }
                $cs = $reasons[$before->id . "\0" . $name] ?? [];
                if ($a->reviewState === 'cut') {
                    $why = (string) ($out['cut'][$before->id]['reason'] ?? 'cut');
                    $host = (string) ($out['cut'][$before->id]['host'] ?? '');
                    $to = '(row dropped: ' . $why . ')';
                } elseif (($a->fields[$name] ?? null) !== $b) {
                    $drops = array_values(array_filter($cs, static fn(array $c): bool => $c['action'] === 'drop'));
                    $why = (string) ($drops[0]['reason'] ?? 'other');
                    $host = (string) ($drops[0]['host'] ?? '');
                    $to = ($a->fields[$name] ?? null) === null ? '(empty)' : (string) json_encode($a->fields[$name], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                } else {
                    if (array_filter($cs, static fn(array $c): bool => $c['action'] === 'shared') !== []) { $m['tagged']++; }
                    if (array_filter($cs, static fn(array $c): bool => $c['action'] === 'practice') !== []) { $m['practice']++; }
                    continue;
                }
                $p = self::pattern($why, $types[$name] ?? 'string');
                $id = $before->id . '.' . $name;
                $m['changed']++;
                $m['by_pattern'][$p] = ($m['by_pattern'][$p] ?? 0) + 1;
                $m['by_host'][$host] = ($m['by_host'][$host] ?? 0) + 1;
                $m['by_reason']["$why / $name"] = ($m['by_reason']["$why / $name"] ?? 0) + 1;
                $m['cells'][$id] = ['from' => is_scalar($b) ? (string) $b : (string) json_encode($b), 'to' => $to, 'reason' => $why, 'pattern' => $p, 'host' => $host,
                    'entity' => (string) ($before->fields[$idField] ?? '')];
                if (in_array($id, $keep, true)) { $m['false_removals'][] = $id; }
            }
        }
        foreach (['by_pattern', 'by_host', 'by_reason'] as $k) { arsort($m[$k]); }
        return $m;
    }

    /** The audit's patterns: 1 a site's own contact, 2 a url shared or not the entity's, 3 a value outside its block, 4 no entity, 5 a website that is no own site, 6 a page that does not name the entity. */
    public static function pattern(string $reason, string $type): string
    {
        return match (true) {
            in_array($reason, ['page_label', 'category_words'], true) => '4 no entity',
            in_array($reason, [\App\Lib\Harvester\Attribution\OwnWebsite::PROFILE, \App\Lib\Harvester\Attribution\OwnWebsite::SOCIAL,
                \App\Lib\Harvester\Attribution\OwnWebsite::LINK, \App\Lib\Harvester\Attribution\OwnWebsite::PLACEHOLDER], true) => '5 not own website',
            $reason === \App\Lib\Harvester\Attribution\EntityOnPage::NOT_ON_PAGE => '6 entity not on page',
            $reason === 'site_contact' => '1 site contact',
            $type === 'url' => '2 shared url',
            default => '3 outside own block',
        };
    }

    /**
     * Every dataset of the frozen copy, with its rows and pages (run 3 from Run3Snapshot, the
     * others from the attribution snapshot), copied to $tmp first.
     *
     * @return list<array{dataset: Dataset, rows: list<DatasetRow>, copies: callable(string): list<string>}>
     */
    public static function datasets(string $root, string $tmp): array
    {
        $bench = "$root/storage/benchmarks";
        $out = [];
        $run3 = Run3Snapshot::ensure("$bench/scourjet-run3", "$root/storage/scourjet")->copyTo("$tmp/run3");
        $pages = new AttributionPages("$bench/attribution-pages", new \App\Lib\Harvester\Read\PageCache("$run3/cache/" . Run3Snapshot::DATASET, 100000));
        $out[] = ['dataset' => Run3Snapshot::dataset($run3), 'rows' => Run3Snapshot::rows($run3), 'copies' => $pages->copies(...)];
        $snap = "$bench/attribution-eval/snapshot";
        if (!is_dir("$snap/datasets")) { return $out; }
        $others = new AttributionPages("$bench/attribution-pages");
        $dsr = new FileDatasetRepository("$snap/datasets");
        $rr = new FileRowRepository("$snap/rows");
        foreach (glob("$snap/datasets/*.json") ?: [] as $f) {
            $id = basename($f, '.json');
            if ($id === Run3Snapshot::DATASET) { continue; }
            $ds = $dsr->find($id);
            if ($ds === null) { continue; }
            $out[] = ['dataset' => $ds, 'rows' => $rr->forDataset($id), 'copies' => $others->copies(...)];
        }
        return $out;
    }

    /** Freeze every dataset of $live (definition and rows, read only) but run 3 into the attribution snapshot. @return int datasets frozen */
    public static function snapshot(string $root, string $live): int
    {
        $snap = "$root/storage/benchmarks/attribution-eval/snapshot";
        $n = 0;
        foreach (glob("$live/datasets/*.json") ?: [] as $f) {
            $id = basename($f, '.json');
            if ($id === Run3Snapshot::DATASET || !is_dir("$live/rows/$id")) { continue; }
            @mkdir("$snap/datasets", 0777, true);
            @mkdir("$snap/rows", 0777, true);
            copy($f, "$snap/datasets/$id.json");
            exec('rm -rf ' . escapeshellarg("$snap/rows/$id") . ' && cp -a ' . escapeshellarg("$live/rows/$id") . ' ' . escapeshellarg("$snap/rows/$id"), $o, $code);
            if ($code !== 0) { throw new \RuntimeException("could not copy the rows of $id"); }
            $n++;
        }
        return $n;
    }

    /** @return list<string> the urls a dataset's values were read from (maps places aside) */
    public static function urls(array $rows): array
    {
        $urls = [];
        foreach ($rows as $r) {
            $u = (string) ($r->source['url'] ?? '');
            if ($u !== '' && ($r->source['readable'] ?? true) !== false) { $urls[$u] = true; }
            foreach ($r->sources as $s) { if (is_array($s) && !empty($s['url']) && ($s['readable'] ?? true) !== false) { $urls[(string) $s['url']] = true; } }
            foreach ($r->fieldSources as $list) { foreach ((array) $list as $e) { if (is_array($e) && !empty($e['url'])) { $urls[(string) $e['url']] = true; } } }
        }
        return array_values(array_filter(array_keys($urls), static fn(string $u): bool => preg_match('#^https?://#i', $u) === 1 && !str_contains($u, 'google.com/maps')));
    }

    /**
     * The audit judge's confident verdicts (judged.json: confidence 0.7 or more, not
     * unverifiable) scored against two versions of the rows, by the cell's fill path: a cell
     * whose value a version still keeps counts correct or wrong by its verdict (any verdict but
     * `correct` is wrong); a value it no longer keeps is dropped, another value is changed.
     * Precision is correct over correct and wrong.
     *
     * @param list<DatasetRow> $before
     * @param list<DatasetRow> $after
     * @return array<string, array{before: array{correct:int, wrong:int, dropped:int, changed:int, precision: ?float}, after: array{correct:int, wrong:int, dropped:int, changed:int, precision: ?float}}> path => tallies ('all' too)
     */
    public static function judgedByPath(string $judgedFile, array $before, array $after): array
    {
        $j = json_decode((string) @file_get_contents($judgedFile), true);
        $rows = static function (array $list): array {
            $out = [];
            foreach ($list as $r) { $out[$r->id] = $r; }
            return $out;
        };
        $versions = ['before' => $rows($before), 'after' => $rows($after)];
        $empty = ['correct' => 0, 'wrong' => 0, 'dropped' => 0, 'changed' => 0, 'precision' => null];
        $out = [];
        foreach ((array) ($j['items'] ?? []) as $it) {
            $v = ($it['pass2'] ?? null)['verdict'] ?? ($it['pass1']['verdict'] ?? null);
            $c = $it['cell'] ?? [];
            if (!is_array($v) || ($v['verdict'] ?? '') === 'unverifiable' || (float) ($v['confidence'] ?? 0) < 0.7) { continue; }
            foreach (['all', (string) ($c['path'] ?? '?')] as $path) {
                foreach ($versions as $name => $byId) {
                    $out[$path][$name] ??= $empty;
                    $r = $byId[(string) ($c['row'] ?? '')] ?? null;
                    $now = $r === null || $r->reviewState === 'cut' ? null : ($r->fields[(string) $c['column']] ?? null);
                    $k = match (true) {
                        !is_scalar($now) || trim((string) $now) === '' => 'dropped',
                        trim((string) $now) !== (string) $c['value'] => 'changed',
                        $v['verdict'] === 'correct' => 'correct',
                        default => 'wrong',
                    };
                    $out[$path][$name][$k]++;
                }
            }
        }
        foreach ($out as $path => $vs) {
            foreach ($vs as $name => $t) {
                $n = $t['correct'] + $t['wrong'];
                $out[$path][$name]['precision'] = $n > 0 ? round($t['correct'] / $n, 4) : null;
            }
        }
        ksort($out);
        return $out;
    }

    /** @return array<string, list<string>> dataset id => cell ids that must stay */
    public static function keepList(string $root): array
    {
        $d = json_decode((string) @file_get_contents("$root/" . self::KEEP_LIST), true);
        return is_array($d['cells'] ?? null) ? array_map(static fn($l): array => array_values(array_map('strval', (array) $l)), $d['cells']) : [];
    }
}
