<?php
namespace App\Test\Eval;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmRecorder, LlmReplay, TaphraLlm};
use App\Test\Eval\Replay\{OracleAiProvider, RefusingAiProvider, ReplayExecutor, ReplayOracle, ReplayTransport};

/**
 * Run 3 replayed through the real engine (bin/regression.php --full), offline:
 * - a fresh search of the run's dataset (its schema, sources, budget and approved plan), in a
 *   file-backed storage under /tmp, with as many passes as the run had;
 * - it runs at the run's clock, not today's (App\Lib\Clock::runFrom, as RunReplay): from the time
 *   its first pass started (its recording's, else its start in the storage);
 * - its pages come from a /tmp copy of the pages the run saved (their fetch times set to the
 *   replay's now, so none is stale); the transport answers the search API from the run's records and refuses
 *   every other call (ReplayTransport), so a page the run never saved fails to read;
 * - the LLM answers come from the run's LLM recording (llm-log, LlmReplay: exact) when the
 *   snapshot has one; run 3 ran before answers were recorded, so its LLMs are the oracle
 *   (OracleAiProvider), an approximate stand-in: a page's entries are the ones the run saved from
 *   it (ReplayOracle). The report labels which.
 *
 * Everything else is the engine as it is now: discovery and the frontier, pagination, detail
 * reads and the gap fill, normalisation, the matcher and merges. What it reports: rows, the share
 * with a phone, the hosts they come from, rows merged across hosts, and, for the operator-labelled
 * pairs whose two sides it finds again, the merges it makes (right and wrong).
 *
 * No network: SCOURJET_STORAGE points at the /tmp storage, the provider keys are blanked (the
 * search provider gets a dummy one, so it is wired) and the transport sends nothing.
 */
final class Run3Replay
{
    /** How far the replay's row count may move either way (about 1% of run 3's replay). */
    private const ROWS_TOLERANCE = 3;

    /** @param array<string, mixed> $spec run 3's spec in the wins registry (its `frozen.run3` entry): its invariants are measured as frozen.run3.* */
    public static function measure(string $root, Run3Snapshot $snapshot, string $bench, array $spec = []): array
    {
        $t0 = microtime(true);
        $tmp = sys_get_temp_dir() . '/sj_regression_replay_' . getmypid();
        $src = $snapshot->copyTo("$tmp/source");
        $dir = "$tmp/replay/scourjet";
        $id = Run3Snapshot::DATASET;
        try {
            // From here the engine reads the run's time, not today's (RunReplay::runClock).
            $firstRun = (new \App\Lib\Harvester\Repository\File\FileRunRepository("$src/runs"))->find(Run3Snapshot::RUNS[0]);
            $firstRecording = LlmRecorder::file("$src/llm-log", $id, Run3Snapshot::RUNS[0]);
            if ($firstRun !== null) {
                Clock::runFrom(Replay\RunReplay::runClock(is_file($firstRecording) ? LlmReplay::fromFiles([$firstRecording]) : null, $firstRun)['at']);
            }
            self::offline($dir);
            $ds = Run3Snapshot::dataset($src);
            $runRows = Run3Snapshot::rows($src);
            $frontier = (array) json_decode((string) file_get_contents("$src/frontier/$id.json"), true);

            // The dataset as it was before its search: no rows, no frontier, no search state.
            @mkdir("$dir/datasets", 0777, true);
            $record = (array) json_decode((string) file_get_contents("$src/datasets/$id.json"), true);
            $record['search'] = [];
            $record['stats'] = [];
            file_put_contents("$dir/datasets/$id.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            foreach (["plans/$id", "cache/$id", 'knowledge/ujeebu'] as $p) {
                @mkdir(dirname("$dir/$p"), 0777, true);
                exec('cp -a ' . escapeshellarg("$src/$p") . ' ' . escapeshellarg("$dir/$p"));
            }
            $pages = self::refreshPages("$dir/cache/$id");

            $oracle = ReplayOracle::fromRun($runRows, $frontier, $ds->schema);
            $calls = new \ArrayObject();
            $transport = new ReplayTransport($oracle);
            // The run's LLM answers when they were recorded (exact); else the oracle, an approximate
            // stand-in that answers from the rows the run saved (run 3 ran before answers were recorded).
            $recordings = array_values(array_filter(array_map(static fn(string $run): string => LlmRecorder::file("$src/llm-log", $id, $run), Run3Snapshot::RUNS), 'is_file'));
            $tape = $recordings !== [] ? LlmReplay::fromFiles($recordings) : null;
            $llm = $tape !== null ? new RefusingAiProvider() : new OracleAiProvider($oracle, $calls);
            ReplayExecutor::onlyOracle($llm);
            $previousTape = ActiveLlmTape::swap($tape);
            try {
                $svc = RunServiceFactory::fileBacked($dir, $tape !== null ? new TaphraLlm() : null, new ReplayExecutor($transport, $llm), false, new FileCancellationStore("$dir/cancel"));
                $svc->searchLoop()->begin($id, ['max_passes' => count(Run3Snapshot::RUNS)]);
            } finally {
                ActiveLlmTape::swap($previousTape);
            }

            $rows = Run3Snapshot::rows($dir);
            $passes = [];
            $runs = $svc->runs($id);
            $unread = self::unreadDocuments(array_map(static fn($run): array => (array) $run->summary, $runs));
            usort($runs, static fn($a, $b) => $a->cycle <=> $b->cycle);
            foreach ($runs as $run) {
                $s = $run->summary;
                $passes[] = ['status' => $run->status->value, 'halt' => $run->haltReason, 'rows' => $s['newRows'] ?? null,
                    'merged' => $s['merged'] ?? null, 'filled' => $s['filled'] ?? null, 'pages' => $s['pages'] ?? null,
                    'detail_pages' => $s['detailPages'] ?? null, 'stop' => $s['stopReason'] ?? null];
            }
            $search = $svc->getDataset($id)->search;
        } finally {
            Clock::runFrom(null);
            PublicSets::removeTree($tmp);
        }

        $now = self::shape($rows, $ds->schema);
        $then = self::shape($runRows, $ds->schema);
        $labels = self::labelled($bench, $runRows, $rows, $ds->schema);
        $metric = static fn(float|int|null $v, string $better, int $tolerance = 0): array => ['value' => is_float($v) ? round($v, 6) : $v, 'better' => $better, 'tolerance' => $tolerance];
        $refused = $transport->refused;
        $unique = array_values(array_unique($refused));
        sort($unique);
        $metrics = [];
        if ($tape !== null) {
            // A call the recording does not hold failed: a changed prompt, or a call the run never made.
            // A reused answer (asked more often than the run did) is a divergence and counts too.
            $st = $tape->stats();
            $metrics['replay.llm_misses'] = $metric($st['misses'] + $st['reused'] + $st['search']['misses'] + $st['search']['reused'], 'lower');
        }
        // The invariants every frozen search is held to (Wins\Invariants), on the replay's rows.
        $inv = Wins\Invariants::measure(Replay\RunReplay::stableRows($rows), $ds->schema, 0, (array) ($spec['spec'] ?? []));
        foreach ($inv as $k => $v) {
            $metrics["frozen.run3.$k"] = $metric($v, in_array($k, ['outside_range', 'outside_range_flagged', 'other_kind', 'identity_copied', 'unverified', 'cut'], true) ? 'lower' : 'higher');
        }
        $metrics['frozen.run3.wrong_merges'] = $metric($labels['wrong_merges'], 'lower');
        return [
            // The replay's rows in a stable form, for bin/effect.php (not part of the suite's report).
            'rows_final' => Replay\RunReplay::stableRows($rows),
            'metrics' => $metrics + [
                // Neither more nor fewer rows is better in itself (fewer: a lost source; more: a lost
                // merge): a move of more than ROWS_TOLERANCE either way is a change to review.
                'replay.rows' => $metric($now['rows'], 'both', self::ROWS_TOLERANCE),
                'replay.multi_host_rows' => $metric($now['multi_host_rows'], 'higher'),
                'replay.calls_refused' => $metric(count($refused), 'lower'),
                'replay.phone_share' => $metric($now['phone_share'], 'higher'),
                'replay.hosts' => $metric($now['hosts'], 'higher'),
                'replay.labelled_same_merged' => $metric($labels['same_merged'], 'higher'),
                'replay.wrong_merges' => $metric($labels['wrong_merges'], 'lower'),
            ],
            'details' => [
                'replay' => $now, 'run3' => $then, 'labelled' => $labels, 'passes' => $passes,
                'search' => ['status' => $search['status'] ?? null, 'stop' => $search['stopReason'] ?? null, 'passes' => $search['passes'] ?? null],
                // Informational, not gated: documents the passes saw but could not read (task #49's measure).
                'unread_documents' => $unread,
                'saved_pages' => $pages, 'searches_answered' => $transport->searches, 'calls_refused' => count($refused),
                'refused' => $unique, 'refused_examples' => array_slice(array_values(array_unique($refused)), 0, 10), 'oracle' => $oracle->stats(), 'llm_calls' => $calls->getArrayCopy(),
                'llm_answers' => $tape !== null ? 'recorded' : 'approximate', 'llm_replay' => $tape?->stats(),
                'seconds' => round(microtime(true) - $t0, 1),
            ],
        ];
    }

    /**
     * This process can reach nothing: storage under /tmp, every provider key blank but a dummy one
     * for the search provider (so it is wired; its transport is the ReplayTransport).
     */
    private static function offline(string $dir): void
    {
        @mkdir($dir, 0777, true);
        putenv("SCOURJET_STORAGE=$dir");
        foreach (['ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'SERPER_API_KEY', 'SCRAPERAPI_KEY', 'UJEEBU_QA_KEY', 'UJEEBU_USE_QA'] as $k) { putenv("$k="); }
        putenv('UJEEBU_PROD_KEY=replay-offline');
        putenv('OLLAMA_BASE_URL=http://127.0.0.1:9');
    }

    /** The saved pages as fetched now on the replay's clock (entry times and file times), so none is past its freshness. @return int pages */
    private static function refreshPages(string $cache): int
    {
        $now = Clock::now();
        $n = 0;
        foreach (glob("$cache/*.json.gz") ?: [] as $f) {
            $entry = json_decode((string) gzdecode((string) file_get_contents($f)), true);
            if (!is_array($entry)) { continue; }
            $entry['fetched_at'] = $now;
            file_put_contents($f, gzencode((string) json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE)));
            touch($f, $now);
            $n++;
        }
        foreach (glob("$cache/*.at") ?: [] as $f) { touch($f, $now); }
        return $n;
    }

    /**
     * @param list<DatasetRow> $rows
     * @return array{rows: int, phone_share: float|null, hosts: int, multi_host_rows: int, merged_across_hosts: list<string>}
     */
    private static function shape(array $rows, array $schema): array
    {
        $phone = null;
        foreach ($schema as $f) {
            if (($f['type'] ?? '') === 'phone') { $phone = (string) $f['name']; break; }
        }
        $kept = array_values(array_filter($rows, static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $hosts = [];
        $withPhone = 0;
        $multi = 0;
        $names = [];
        foreach ($kept as $r) {
            $seen = [];
            foreach (array_merge([$r->source], $r->sources) as $s) {
                $h = is_array($s) ? Run3Pairs::hostOf($s) : '';
                if ($h !== '') { $seen[$h] = true; $hosts[$h] = true; }
            }
            if (count($seen) > 1) {
                $multi++;
                $names[] = implode(' / ', array_map('strval', array_filter($r->fields, 'is_scalar'))) . ' (' . implode(', ', array_keys($seen)) . ')';
            }
            if ($phone !== null && trim((string) ($r->fields[$phone] ?? '')) !== '') { $withPhone++; }
        }
        return ['rows' => count($kept), 'phone_share' => $kept === [] ? null : $withPhone / count($kept), 'hosts' => count($hosts), 'multi_host_rows' => $multi, 'merged_across_hosts' => $names];
    }

    /**
     * The labelled pairs, found again in the replay: each side is the replay row holding the
     * identity value the run read for it on the same page. Two sides on one row are a merge.
     *
     * @param list<DatasetRow> $runRows
     * @param list<DatasetRow> $replayRows
     */
    private static function labelled(string $bench, array $runRows, array $replayRows, array $schema): array
    {
        $out = ['pairs' => 0, 'found' => 0, 'same_merged' => 0, 'same_apart' => 0, 'wrong_merges' => 0, 'different_apart' => 0, 'wrong_merge_pairs' => [], 'same_merged_pairs' => []];
        if (!is_file("$bench/pairs.json") || !is_file("$bench/labels.json")) { return $out; }
        $identity = null;
        foreach ($schema as $f) {
            if (($f['role'] ?? '') === 'identity') { $identity = (string) $f['name']; break; }
        }
        $identity ??= (string) $schema[0]['name'];
        $where = [];   // "url\0folded name" => replay row ids
        foreach ($replayRows as $r) {
            foreach ((array) ($r->fieldSources[$identity] ?? []) as $e) {
                if (is_array($e) && is_scalar($e['value'] ?? null)) { $where[($e['url'] ?? '') . "\0" . ReplayOracle::fold((string) $e['value'])][$r->id] = true; }
            }
        }
        $byId = [];
        foreach ($runRows as $r) { $byId[$r->id] = $r; }
        $locate = static function (array $side) use ($byId, $where, $identity): ?string {
            $row = $byId[(string) ($side['row'] ?? '')] ?? null;
            if ($row === null) { return null; }
            $host = Run3Pairs::hostOf((array) ($side['sources'][0] ?? []));
            $votes = [];
            foreach ((array) ($row->fieldSources[$identity] ?? []) as $e) {
                if (!is_array($e) || !is_scalar($e['value'] ?? null) || Run3Pairs::hostOf($e) !== $host) { continue; }
                foreach (array_keys($where[($e['url'] ?? '') . "\0" . ReplayOracle::fold((string) $e['value'])] ?? []) as $rid) {
                    $votes[(string) $rid] = ($votes[(string) $rid] ?? 0) + 1;
                }
            }
            if ($votes === []) { return null; }
            uksort($votes, static fn($a, $b) => [$votes[$b], $a] <=> [$votes[$a], $b]);
            return (string) array_key_first($votes);
        };
        $sample = json_decode((string) file_get_contents("$bench/pairs.json"), true);
        $labels = json_decode((string) file_get_contents("$bench/labels.json"), true);
        $labels = (array) ($labels['labels'] ?? $labels);
        foreach ((array) ($sample['pairs'] ?? []) as $p) {
            $label = $labels[$p['id']] ?? null;
            if (!in_array($label, ['same', 'different'], true)) { continue; }
            $out['pairs']++;
            $a = $locate((array) $p['a']);
            $b = $locate((array) $p['b']);
            if ($a === null || $b === null) { continue; }
            $out['found']++;
            $together = $a === $b;
            $k = $label === 'same' ? ($together ? 'same_merged' : 'same_apart') : ($together ? 'wrong_merges' : 'different_apart');
            $out[$k]++;
            if ($k === 'wrong_merges') { $out['wrong_merge_pairs'][] = $p['id']; }
            if ($k === 'same_merged') { $out['same_merged_pairs'][] = $p['id']; }
        }
        return $out;
    }

    /** The report's section. */
    /**
     * The documents the passes saw but could not read, summed over the passes (their summaries'
     * unreadDocuments), most first.
     *
     * @param list<array<string,mixed>> $summaries
     * @return array<string, array{links: int, rows: int}>
     */
    public static function unreadDocuments(array $summaries): array
    {
        $out = [];
        foreach ($summaries as $s) {
            foreach ((array) ($s['unreadDocuments'] ?? []) as $type => $n) {
                $out[$type]['links'] = ($out[$type]['links'] ?? 0) + (int) ($n['links'] ?? 0);
                $out[$type]['rows'] = ($out[$type]['rows'] ?? 0) + (int) ($n['rows'] ?? 0);
            }
        }
        uksort($out, static fn($a, $b): int => [$out[$b]['links'], $a] <=> [$out[$a]['links'], $b]);
        return $out;
    }

    /** @param array<string, array{links: int, rows: int}> $unread */
    public static function unreadLine(array $unread): string
    {
        return \App\Lib\Harvester\Campaign\UnreadDocuments::sentence($unread) ?? 'none';
    }

    public static function section(array $d): string
    {
        $pct = static fn(?float $v): string => $v === null ? 'n/a' : sprintf('%.1f%%', 100 * $v);
        $md = "## Run 3 replayed offline\n\n";
        $md .= ($d['llm_answers'] ?? 'approximate') === 'recorded'
            ? 'LLM answers: **recorded** (exact, from the run\'s LLM recording): ' . json_encode($d['llm_replay']) . "\n\n"
            : "LLM answers: **approximate**. Run 3 ran before LLM answers were recorded: a stand-in answers each page with the entries the run saved from it (ReplayOracle), every row passes the gate and the evaluator adds no query. Its numbers are not the run's.\n\n";
        $md .= "| | rows | with a phone | hosts | rows merged across hosts |\n|---|---|---|---|---|\n";
        foreach (['replay' => 'this replay', 'run3' => 'run 3 as saved'] as $k => $label) {
            $s = $d[$k];
            $md .= sprintf("| %s | %d | %s | %d | %d |\n", $label, $s['rows'], $pct($s['phone_share']), $s['hosts'], $s['multi_host_rows']);
        }
        $l = $d['labelled'];
        $md .= sprintf("\nLabelled pairs (same or different) found again with both sides: %d of %d. Labelled same and merged: %d (apart: %d). Labelled different and merged (wrong merges): %d%s (apart: %d).\n\n",
            $l['found'], $l['pairs'], $l['same_merged'], $l['same_apart'], $l['wrong_merges'],
            $l['wrong_merge_pairs'] !== [] ? ' (' . implode(', ', $l['wrong_merge_pairs']) . ')' : '', $l['different_apart']);
        $md .= sprintf("Search: %s, stop %s, %s passes. Saved pages: %d. Search answers served: %d. Calls refused (pages the run never saved): %d, %d distinct. Reading oracle: %s. LLM calls: %s. %s s.\n\n",
            $d['search']['status'] ?? '?', $d['search']['stop'] ?? '?', $d['search']['passes'] ?? '?', $d['saved_pages'], $d['searches_answered'], $d['calls_refused'], count($d['refused']),
            json_encode($d['oracle']), json_encode($d['llm_calls']), $d['seconds']);
        $md .= "| pass | status | halt | new rows | merged | filled | pages | detail pages | stop |\n|---|---|---|---|---|---|---|---|---|\n";
        foreach ($d['passes'] as $i => $p) {
            $md .= sprintf("| %d | %s | %s | %s | %s | %s | %s | %s | %s |\n", $i + 1, $p['status'], $p['halt'] ?? '', $p['rows'] ?? '', $p['merged'] ?? '', $p['filled'] ?? '', $p['pages'] ?? '', $p['detail_pages'] ?? '', $p['stop'] ?? '');
        }
        $md .= "\nRows merged across hosts: " . implode('; ', $d['replay']['merged_across_hosts'] ?? []) . "\n";
        $md .= "\nDocuments not read (informational, not gated): " . self::unreadLine((array) ($d['unread_documents'] ?? [])) . "\n";
        if (($d['refused_not_allowed'] ?? []) !== []) {
            $md .= "\n**Refused calls not on the reviewed list** (" . count($d['refused_not_allowed']) . '): '
                . implode('; ', array_map(static fn($r) => "`$r`", array_slice($d['refused_not_allowed'], 0, 20))) . "\n";
        }
        if ($d['refused_examples'] !== []) { $md .= "\nFirst calls refused: " . implode('; ', array_map(static fn($r) => "`$r`", $d['refused_examples'])) . "\n"; }
        return $md . "\n";
    }
}
