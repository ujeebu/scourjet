<?php
namespace App\Test\Eval\Wins;

use App\Lib\Harvester\Llm\LlmReplay;
use App\Test\Eval\PublicSets;
use App\Test\Eval\Replay\{NetworkGuard, RunReplay};

/**
 * The recorded searches frozen for the suite (the `frozen` section of the wins registry), each
 * replayed offline through this checkout's engine and measured (Invariants) against its wins.
 *
 * A frozen search is a dataset's record, rows, plan, frontier, saved pages, its run with its events
 * and LLM recording, and the synced site knowledge, copied once from storage/scourjet (read only)
 * into the git-ignored storage/benchmarks/<bench>/<dataset>/snapshot (take()). Its pages and values
 * stay on this server; nothing of them is committed. The suite never takes one: a frozen search
 * whose snapshot is missing fails the run (a check that silently stopped measuring is a regression).
 *
 * The replay answers LLM calls by exact key, then by content (LlmReplay::CONTENT): the share of
 * calls answered by content, and the prompts they were asked under that no passing canary has run
 * (canary.json), are measured too (`content_share`, `stale`).
 */
final class FrozenSearches
{
    /** The snapshot folder of a frozen search (its own `snapshot` path when it names one: run 3's). */
    public static function dir(string $root, array $spec): string
    {
        return isset($spec['snapshot']) ? "$root/{$spec['snapshot']}" : "$root/storage/benchmarks/{$spec['bench']}/{$spec['dataset']}/snapshot";
    }

    /** The snapshot of a frozen search; fails when it was never taken (bin/regression.php --freeze). */
    public static function ensure(string $root, string $alias, array $spec): string
    {
        $dir = self::dir($root, $spec);
        if (!is_file("$dir/scourjet/datasets/{$spec['dataset']}.json")) {
            throw new \RuntimeException("frozen search $alias is missing: no snapshot in $dir (take it once with php bin/regression.php --freeze=$alias)");
        }
        return $dir;
    }

    /**
     * Copies a dataset's recorded run from the live storage (read only) into its snapshot folder,
     * once. Refuses when a snapshot is already there (a frozen search never moves).
     */
    public static function take(string $root, string $alias, array $spec, string $liveStorage): string
    {
        $id = (string) $spec['dataset'];
        $run = (string) ($spec['run'] ?? '');
        $dir = self::dir($root, $spec);
        if (is_file("$dir/scourjet/datasets/$id.json")) { throw new \RuntimeException("frozen search $alias is already in $dir: a frozen search never moves"); }
        if ($run === '' || !is_file("$liveStorage/datasets/$id.json") || !is_file("$liveStorage/llm-log/$id/$run.jsonl.gz")) {
            throw new \RuntimeException("$liveStorage has no dataset $id with the recording of run $run to freeze");
        }
        $tmp = "$dir.tmp-" . getmypid();
        PublicSets::removeTree($tmp);
        $paths = ["datasets/$id.json", "rows/$id", "plans/$id", "frontier/$id.json", "cache/$id", 'knowledge/ujeebu',
            "runs/$run.json", "events/$run.events.jsonl", "llm-log/$id/$run.jsonl.gz"];
        // Every pass of the run's search before it, with its recording (a replay plays them all).
        $searchId = (string) ((json_decode((string) @file_get_contents("$liveStorage/runs/$run.json"), true)['summary']['search_id'] ?? ''));
        if ($searchId !== '') {
            foreach (glob("$liveStorage/runs/*.json") ?: [] as $f) {
                $r = json_decode((string) file_get_contents($f), true);
                if (($r['datasetId'] ?? '') === $id && ($r['summary']['search_id'] ?? '') === $searchId) {
                    $rid = basename($f, '.json');
                    array_push($paths, "runs/$rid.json", "events/$rid.events.jsonl", "llm-log/$id/$rid.jsonl.gz");
                }
            }
        }
        foreach (array_unique($paths) as $p) {
            if (!file_exists("$liveStorage/$p")) { continue; }
            @mkdir(dirname("$tmp/scourjet/$p"), 0777, true);
            exec('cp -a ' . escapeshellarg("$liveStorage/$p") . ' ' . escapeshellarg("$tmp/scourjet/$p"), $out, $code);
            if ($code !== 0) { throw new \RuntimeException("could not copy $p"); }
        }
        file_put_contents("$tmp/TAKEN", gmdate('Y-m-d\TH:i:s\Z') . " from $liveStorage\n");
        @mkdir(dirname($dir), 0777, true);
        rename($tmp, $dir);
        return $dir;
    }

    /**
     * One frozen search replayed offline from a /tmp copy of its snapshot, measured.
     *
     * @param array<string, mixed> $spec the registry's spec of the frozen search
     * @param list<array<string, mixed>> $canaries the passing canary records (canary.json)
     * @return array{metrics: array, details: array}
     */
    public static function measure(string $root, string $alias, array $spec, array $canaries, float $maxContentShare, array $env = []): array
    {
        return self::measured($alias, $spec, self::replay($root, $alias, $spec, $env), $canaries, $maxContentShare);
    }

    /**
     * One frozen search replayed offline (LlmReplay::CONTENT) from a fresh /tmp copy of its snapshot,
     * in a process with no network (NetworkGuard): RunReplay's result, its rows included.
     *
     * @param array<string, string> $env what the engine is run with (a strictness switch turned off)
     * @param ?\App\Test\Eval\Replay\LiveCalls $live the calls of some purposes asked live (bin/replay-record.php); the process still opens no connection
     * @return array<string, mixed>
     */
    public static function replay(string $root, string $alias, array $spec, array $env = [], ?\App\Test\Eval\Replay\LiveCalls $live = null): array
    {
        NetworkGuard::install();
        $id = (string) $spec['dataset'];
        $snap = self::ensure($root, $alias, $spec);
        $tmp = sys_get_temp_dir() . '/sj_frozen_' . $id . '_' . getmypid() . '_' . bin2hex(random_bytes(3));
        PublicSets::removeTree($tmp);
        mkdir($tmp, 0777, true);
        exec('cp -a ' . escapeshellarg("$snap/scourjet") . ' ' . escapeshellarg("$tmp/scourjet"));
        $logged = ini_set('error_log', '/dev/null');
        try {
            $r = RunReplay::replay("$tmp/scourjet", $id, (string) $spec['run'], LlmReplay::CONTENT, $env, $live);
        } finally {
            ini_set('error_log', (string) $logged);
            PublicSets::removeTree($tmp);
        }
        $attempts = NetworkGuard::attempts();
        if ($attempts !== []) { throw new \RuntimeException(count($attempts) . " network attempts in the replay of frozen search $alias"); }
        return $r;
    }

    /** A replay's result as the frozen search's metrics and details. */
    public static function measured(string $alias, array $spec, array $r, array $canaries, float $maxContentShare): array
    {
        $inv = Invariants::measure($r['rows_final'], $r['schema'], (int) $r['leads']['open'], (array) ($spec['spec'] ?? []));
        $l = $r['llm'];
        $uncovered = self::uncovered((array) ($l['content_prompts'] ?? []), $canaries, (string) $spec['use_case']);
        $share = (float) ($l['content_share'] ?? 0.0);
        $metrics = [];
        $metric = static fn(int|float $v, string $better): array => ['value' => is_float($v) ? round($v, 4) : $v, 'better' => $better, 'tolerance' => 0];
        foreach ($inv as $k => $v) {
            $metrics["frozen.$alias.$k"] = $metric($v, in_array($k, ['outside_range', 'outside_range_flagged', 'other_kind', 'identity_copied', 'unverified', 'cut'], true) ? 'lower' : 'higher');
        }
        $metrics["frozen.$alias.content_share"] = $metric($share, 'lower');
        $metrics["frozen.$alias.llm_misses"] = $metric((int) $l['misses'], 'lower');
        // The replay leans on answers to prompts no canary has run: it cannot vouch for them.
        $metrics["frozen.$alias.stale"] = $metric($share > $maxContentShare && $uncovered !== [] ? 1 : 0, 'lower');
        return ['metrics' => $metrics, 'details' => [
            'what' => $spec['what'], 'dataset' => $spec['dataset'], 'run' => $spec['run'], 'use_case' => $spec['use_case'],
            'original' => $r['original'], 'replay' => $r['replay'], 'invariants' => $inv,
            'llm' => array_intersect_key($l, array_flip(['calls', 'answered', 'answered_exact', 'answered_content', 'answered_similar', 'misses', 'reused',
                'missed_by_purpose', 'content_by_purpose', 'content_share', 'order', 'missed_closest', 'pinned_model', 'pinned_by_purpose'])),
            'searches' => array_intersect_key($l['search'], array_flip(['calls', 'answered', 'answered_exact', 'answered_query', 'misses', 'reused'])),
            'uncovered_prompts' => $uncovered, 'content_prompts' => array_values((array) ($l['content_prompts'] ?? [])), 'max_content_share' => $maxContentShare,
            'calls_refused' => $r['calls_refused'] ?? 0, 'seconds' => $r['seconds'] ?? null,
        ]];
    }

    /**
     * The prompts content-keyed answers were served under that no passing canary of the use case
     * asked with. @param list<string> $prompts "purpose:promptKey" @return list<string>
     */
    public static function uncovered(array $prompts, array $canaries, string $useCase): array
    {
        $covered = [];
        foreach ($canaries as $c) {
            if (($c['use_case'] ?? '') !== $useCase || ($c['result'] ?? '') !== 'pass') { continue; }
            foreach ((array) ($c['prompts'] ?? []) as $p) { $covered[(string) $p] = true; }
        }
        return array_values(array_filter($prompts, static fn(string $p): bool => !isset($covered[$p])));
    }

    /** The passing and failing canary records (canary.json), [] when none was run. @return list<array<string, mixed>> */
    public static function canaries(string $root): array
    {
        $file = "$root/" . WinsRegistry::CANARY;
        return is_file($file) ? array_values((array) (json_decode((string) file_get_contents($file), true)['records'] ?? [])) : [];
    }

    /** The report's section: each frozen search as stored next to this checkout's replay of it. */
    public static function section(array $byAlias): string
    {
        $md = "## Frozen searches replayed offline\n\n"
            . "Each recorded search frozen in `storage/benchmarks`, replayed through this checkout's engine. LLM answers by exact prompt, then by "
            . "content (the same page under an edited prompt: flagged, its answer may not reflect the edit), then by similar content.\n\n";
        foreach ($byAlias as $alias => $d) {
            if (!is_array($d)) { continue; }
            $o = $d['original'];
            $r = $d['replay'];
            $cols = array_keys((array) $o['fill']);
            $md .= "### $alias: {$d['what']} ({$d['dataset']}, run {$d['run']})\n\n| | rows | cut | leads | " . implode(' | ', $cols) . " | unverified |\n|---|---|---|---|"
                . str_repeat('---|', count($cols)) . "---|\n";
            $md .= "| as stored | {$o['rows']} | {$o['cut']} | | " . implode(' | ', array_map(static fn($k) => (string) ($o['fill'][$k] ?? 0), $cols)) . " | {$o['unverified_values']} |\n";
            $md .= "| replay | {$r['rows']} | {$r['cut']} | {$d['invariants']['leads']} | " . implode(' | ', array_map(static fn($k) => (string) ($r['fill'][$k] ?? 0), $cols)) . " | {$r['unverified_values']} |\n";
            $i = $d['invariants'];
            $l = $d['llm'];
            $md .= sprintf("\nInvariants: outside the requested range %d (flagged %d), another kind %d, name copying another value %d.\n",
                $i['outside_range'], $i['outside_range_flagged'], $i['other_kind'], $i['identity_copied']);
            $md .= sprintf("LLM calls %d: by exact prompt %d, **by content %d, by similar content %d** (%.0f%% of calls; over %.0f%% needs a canary under the new prompts), missed %d %s. Searches %d: exact %d, by words %d, missed %d. Calls refused %d.\n",
                $l['calls'], $l['answered_exact'] ?? 0, $l['answered_content'] ?? 0, $l['answered_similar'] ?? 0, 100 * (float) ($l['content_share'] ?? 0),
                100 * (float) $d['max_content_share'], $l['misses'], json_encode($l['missed_by_purpose']), $d['searches']['calls'], $d['searches']['answered_exact'] ?? 0,
                $d['searches']['answered_query'] ?? 0, $d['searches']['misses'], $d['calls_refused']);
            if ((int) ($l['pinned_model'] ?? 0) > 0) {
                $md .= sprintf("Replayed on the recorded models: %d calls (the engine names other models: %s).\n", (int) $l['pinned_model'], json_encode($l['pinned_by_purpose'] ?? []));
            }
            if ($d['uncovered_prompts'] !== []) {
                $md .= sprintf("Prompts no canary has run: %d (%s).\n", count($d['uncovered_prompts']),
                    implode(', ', array_unique(array_map(static fn(string $p): string => strstr($p, ':', true) ?: $p, $d['uncovered_prompts']))));
            }
            $md .= "\n";
        }
        return $md;
    }
}
