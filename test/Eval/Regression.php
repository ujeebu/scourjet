<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Service\RunQueries;

/**
 * The regression suite's checks, run each in its own process and in parallel (bin/regression.php),
 * their metrics, the markdown report and the mutation proof.
 *
 * A metric is named `<check>.<what>` and carries its direction and default tolerance
 * (Baselines). Every tolerance is 0: each check is deterministic (same code, same data, same
 * numbers), so any move is a real change, and a wanted one is recorded with --update-baselines.
 */
final class Regression
{
    public const BASELINES = 'test/regression/baselines.json';

    /**
     * The calls the replay may have refused (pages run 3 never saved), reviewed: a refused call not
     * on it is a new reach-out for an unsaved page and fails the run. Rewritten by --update-baselines.
     */
    public const REFUSED_ALLOWLIST = 'test/regression/replay-refused.json';

    /** The checks of each tier, longest first (they start in this order). */
    public const CHECKS = [
        'fast' => ['phpunit', 'engine', 'public_sample', 'run3_pairs', 'golden', 'tool_choice'],
        'full' => ['public', 'replay', 'frozen', 'phpunit', 'engine', 'public_sample', 'run3_pairs', 'golden', 'tool_choice', 'audit', 'audit_judged', 'attribution', 'marks', 'recipes'],
    ];

    /** The checks that measure a matcher, which --code can point at another tree. */
    public const CODE_CHECKS = ['run3_pairs', 'public_sample', 'public'];

    /** The public benchmarks' sample in the fast tier: 1 in this many. */
    public const SAMPLE_EVERY = 5;

    /** A check still running after this many seconds is stopped and fails the run. */
    private const CHECK_TIMEOUT = 1800;

    /** What each tier should take, in seconds (reported, not gated: it depends on the machine). */
    public const BUDGET = ['fast' => 120, 'full' => 600];

    /**
     * Mutants for the proof (mutation()): one merge rule broken in a copy of the checkout, which
     * the fast tier must fail on. [file under app/, the code, its broken form, what breaks].
     */
    public const MUTANTS = [
        'shared-key-ignores-names' => ['Lib/Harvester/Entity/EntityResolver.php',
            'if ($this->onlySharedLines($byKind) && !$cand->namesNested($row)) {',
            "return true;\n        if (\$this->onlySharedLines(\$byKind) && !\$cand->namesNested(\$row)) {",
            'a shared phone, email or website merges two rows whatever their names'],
        'name-or-code-merge-needs-no-backing' => ['Lib/Harvester/Entity/EntityResolver.php',
            ' || (!$bare && !$cand->corroborates($row))) {',
            ') {',
            'a name or a code merges two rows with no other attribute agreeing'],
        'variant-words-and-codes-ignored' => ['Lib/Harvester/Entity/EntityResolver.php',
            'if ($cand->strongConflict($row) || $cand->markersDiffer($row) || $cand->codesDiffer($row) ||',
            'if ($cand->strongConflict($row) ||',
            'a name or a code merges two rows whose variant words ("refurbished") or codes differ'],
    ];

    // ── Running the checks ───────────────────────────────────────────────────────

    /**
     * Runs $checks in parallel child processes; their metrics, details, seconds and errors.
     *
     * @param list<string> $checks
     * @return array{metrics: array<string, array>, details: array<string, mixed>, seconds: array<string, float>,
     *     errors: array<string, string>, total_seconds: float}
     */
    public static function run(string $root, string $tier, array $checks, ?string $code): array
    {
        $work = sys_get_temp_dir() . '/sj_regression_' . getmypid();
        PublicSets::removeTree($work);
        mkdir($work, 0777, true);
        $jobs = [];
        foreach (self::CHECKS['full'] as $check) {
            if (!in_array($check, $checks, true)) { continue; }
            if ($check === 'frozen') {
                // One process per frozen search of the wins registry (run 3 is the replay check's).
                foreach (array_keys(Wins\WinsRegistry::load("$root/" . Wins\WinsRegistry::FILE)->frozen()) as $alias) {
                    if ($alias !== 'run3') { $jobs["frozen:$alias"] = [$check, (string) $alias]; }
                }
            } elseif ($check === 'public' || $check === 'public_sample') {
                // One process per benchmark: they are independent, and the largest sets dominate.
                foreach (['dblp-scholar', 'walmart-amazon', 'dblp-acm', 'amazon-google', 'abt-buy', 'fodors-zagat'] as $set) {
                    $jobs["$check:$set"] = [$check, $set];
                }
            } else {
                $jobs[$check] = [$check, null];
            }
        }
        $t0 = microtime(true);
        $results = self::parallel($root, $work, $jobs, $code, max(2, (int) trim((string) shell_exec('nproc 2>/dev/null')) ?: 4));
        $out = ['metrics' => [], 'details' => [], 'seconds' => [], 'errors' => [], 'total_seconds' => round(microtime(true) - $t0, 1)];
        foreach ($results as $job => $r) {
            [$check, $set] = $jobs[$job];
            $out['seconds'][$job] = $r['seconds'];
            if ($r['error'] !== null) { $out['errors'][$job] = $r['error']; continue; }
            $out['metrics'] += $r['metrics'];
            if ($set !== null) { $out['details'][$check][$set] = $r['details']; } else { $out['details'][$check] = $r['details']; }
        }
        ksort($out['metrics']);
        PublicSets::removeTree($work);
        return $out;
    }

    /**
     * @param array<string, array{0: string, 1: ?string}> $jobs
     * @return array<string, array{metrics: array, details: mixed, seconds: float, error: ?string}>
     */
    private static function parallel(string $root, string $work, array $jobs, ?string $code, int $slots): array
    {
        $queue = $jobs;
        $running = [];
        $done = [];
        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < $slots) {
                $job = (string) array_key_first($queue);
                [$check, $set] = array_shift($queue);
                $file = $work . '/' . preg_replace('/[^a-z0-9_-]/i', '_', $job);
                // The replay's process has no network at all (NetworkGuard): PHP's network functions are disabled.
                $cmd = [PHP_BINARY, '-d', 'memory_limit=6G', ...(in_array($check, ['replay', 'frozen', 'golden', 'tool_choice'], true) ? Replay\NetworkGuard::phpArgs() : []),
                    "$root/bin/regression.php", "--child=$check", "--out=$file.json"];
                if ($set !== null) { $cmd[] = "--set=$set"; }
                if ($code !== null && in_array($check, self::CODE_CHECKS, true)) { $cmd[] = "--code=$code"; }
                $proc = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$file.log", 'w'], 2 => ['file', "$file.log", 'a']], $pipes, $root);
                if (!is_resource($proc)) {
                    $done[$job] = ['metrics' => [], 'details' => null, 'seconds' => 0.0, 'error' => 'could not start'];
                    continue;
                }
                fwrite(STDERR, "  started $job\n");
                $running[$job] = [$proc, $file, microtime(true)];
            }
            foreach ($running as $job => [$proc, $file, $t]) {
                $st = proc_get_status($proc);
                if ($st['running'] && microtime(true) - $t > self::CHECK_TIMEOUT) {
                    proc_terminate($proc, 9);
                    file_put_contents("$file.log", "\ntimed out after " . self::CHECK_TIMEOUT . " s\n", FILE_APPEND);
                    $st = ['running' => false, 'exitcode' => -1];
                }
                if ($st['running']) { continue; }
                proc_close($proc);
                unset($running[$job]);
                $seconds = round(microtime(true) - $t, 1);
                $data = is_file("$file.json") ? json_decode((string) file_get_contents("$file.json"), true) : null;
                $error = null;
                if (!is_array($data) || !isset($data['metrics'])) {
                    $log = trim(implode("\n", array_slice(array_filter(explode("\n", (string) @file_get_contents("$file.log")),
                        static fn(string $l): bool => !str_contains($l, 'Deprecated:') && trim($l) !== ''), -8)));
                    $error = "exit {$st['exitcode']}: " . ($log !== '' ? $log : 'no output');
                }
                $done[$job] = ['metrics' => (array) ($data['metrics'] ?? []), 'details' => $data['details'] ?? null, 'seconds' => $seconds, 'error' => $error];
                fwrite(STDERR, "  done $job ({$seconds}s)" . ($error !== null ? ' ERROR' : '') . "\n");
            }
            if ($running !== []) { usleep(200000); }
        }
        return $done;
    }

    /** One check, in a child process: writes {metrics, details} to $out. */
    public static function child(string $root, string $check, string $out, ?string $code, ?string $set): int
    {
        $code = $code !== null ? (realpath($code) ?: $code) : $root;
        CodeTree::use($code, $root);
        $result = match ($check) {
            'phpunit' => self::phpunit($root),
            // The engine v2 foundations: database reachable, their tests, every rule keeping a test.
            'engine' => EngineCheck::measure($root),
            'run3_pairs' => self::run3Pairs($root),
            'public_sample' => self::publicSet($root, $code, (string) $set, self::SAMPLE_EVERY),
            'public' => self::publicSet($root, $code, (string) $set, 1),
            'replay' => self::replay($root),
            'frozen' => self::frozen($root, (string) $set),
            'golden' => Golden\GoldenCases::measure($root),
            // The tool-choice reference set: each recorded draft drafted again offline, its first round run dry.
            'tool_choice' => ToolChoice\ToolChoice::measure($root),
            'audit' => self::audit($root),
            'audit_judged' => self::auditJudged($root),
            'attribution' => AttributionCheck::run($root),
            'marks' => self::marks($root),
            'recipes' => RecipeCheck::run($root),
            default => throw new \InvalidArgumentException("unknown check $check"),
        };
        file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION));
        return 0;
    }

    private static function metric(float|int|null $value, string $better): array
    {
        return ['value' => is_float($value) ? round($value, 6) : $value, 'better' => $better, 'tolerance' => 0];
    }

    // ── The checks ───────────────────────────────────────────────────────────────

    /** The unit suite, with the characterization traces and the reveal browser tests counted apart. */
    private static function phpunit(string $root): array
    {
        $junit = sys_get_temp_dir() . '/sj_regression_junit_' . getmypid() . '.xml';
        @unlink($junit);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/vendor/bin/phpunit") . ' --log-junit ' . escapeshellarg($junit) . ' 2>&1', $lines, $exit);
        if (!is_file($junit)) {
            throw new \RuntimeException("phpunit wrote no results (exit $exit): " . implode("\n", array_slice($lines, -5)));
        }
        $summary = self::phpunitCounts(implode("\n", $lines));
        $xml = simplexml_load_file($junit);
        @unlink($junit);
        $count = ['tests' => 0, 'failed' => 0, 'skipped' => 0, 'traces_passed' => 0, 'traces_failed' => 0, 'browser_passed' => 0, 'browser_skipped' => 0];
        $failures = [];
        foreach ($xml->xpath('//testcase') ?: [] as $tc) {
            $class = (string) $tc['class'];
            $name = (string) $tc['name'];
            $bad = isset($tc->failure) || isset($tc->error);
            $skipped = isset($tc->skipped);
            $count['tests']++;
            if ($bad) {
                $count['failed']++;
                // The message's first line repeats the test's name: the reason is the next one.
                $lines = array_values(array_filter(array_map('trim', explode("\n", (string) ($tc->failure ?? $tc->error))),
                    static fn(string $l): bool => $l !== '' && !str_starts_with($l, $class)));
                $failures[] = "$class::$name: " . mb_substr($lines[0] ?? '', 0, 300);
            }
            if ($skipped) { $count['skipped']++; }
            if (str_ends_with($class, 'Characterization\\OrchestratorTraceTest')) {
                $count[$bad ? 'traces_failed' : 'traces_passed'] += $skipped ? 0 : 1;
            }
            if (str_ends_with($class, 'Reveal\\RevealScriptBrowserTest')) {
                if ($skipped) { $count['browser_skipped']++; } elseif (!$bad) { $count['browser_passed']++; }
            }
        }
        return [
            'metrics' => [
                'phpunit.tests' => self::metric($count['tests'], 'higher'),
                'phpunit.failed' => self::metric($count['failed'], 'lower'),
                'phpunit.traces_passed' => self::metric($count['traces_passed'], 'higher'),
                'phpunit.browser_passed' => self::metric($count['browser_passed'], 'higher'),
                'phpunit.browser_skipped' => self::metric($count['browser_skipped'], 'lower'),
                'phpunit.skipped' => self::metric($summary['skipped'], 'lower'),
                'phpunit.incomplete' => self::metric($summary['incomplete'], 'lower'),
                'phpunit.risky' => self::metric($summary['risky'], 'lower'),
            ],
            'details' => $count + ['summary' => $summary, 'failures' => $failures, 'exit' => $exit],
        ];
    }

    /** The labelled run-3 pairs, decided again by the matcher measured. */
    private static function run3Pairs(string $root): array
    {
        $bench = "$root/storage/benchmarks/scourjet-run3";
        foreach (['pairs.json', 'labels.json'] as $f) {
            if (!is_file("$bench/$f")) { throw new \RuntimeException("no $bench/$f (bin/match-eval-run3-sample.php draws the pairs; the operator labels them)"); }
        }
        $tmp = sys_get_temp_dir() . '/sj_regression_run3_' . getmypid();
        try {
            $storage = Run3Snapshot::ensure($bench, "$root/storage/scourjet")->copyTo($tmp);
            // The operator's labels with labels-overrides.json applied (Run3Pairs::labels); the
            // labels as written are measured too, as run3_pairs.raw_*.
            $labels = Run3Pairs::labels($bench);
            $pairs = json_decode((string) file_get_contents("$bench/pairs.json"), true);
            $ds = Run3Snapshot::dataset($storage);
            $rows = Run3Snapshot::rows($storage);
            $r = Run3Pairs::measure($ds, $rows, $pairs, $labels['labels'], self::genericTokens());
            $raw = Run3Pairs::measure($ds, $rows, $pairs, $labels['raw'], self::genericTokens());
        } finally {
            PublicSets::removeTree($tmp);
        }
        return [
            'metrics' => [
                'run3_pairs.precision' => self::metric($r['precision'], 'higher'),
                'run3_pairs.recall' => self::metric($r['recall'], 'higher'),
                'run3_pairs.wrong_merges' => self::metric($r['fp'], 'lower'),
                // Fewer labelled pairs (a truncated labels.json) would quietly measure less.
                'run3_pairs.labelled' => self::metric($r['labelled'], 'higher'),
                'run3_pairs.raw_precision' => self::metric($raw['precision'], 'higher'),
                'run3_pairs.raw_recall' => self::metric($raw['recall'], 'higher'),
            ],
            'details' => $r + ['overridden' => $labels['overridden'], 'raw' => array_diff_key($raw, ['wrong' => 1])],
        ];
    }

    /** One public benchmark, whole or sampled. */
    private static function publicSet(string $root, string $code, string $set, int $every): array
    {
        if (!isset(PublicSets::SPECS[$set])) { throw new \InvalidArgumentException("unknown benchmark $set"); }
        $dir = "$root/storage/benchmarks/deepmatcher/$set";
        if (!is_file("$dir/tableA.csv")) { throw new \RuntimeException("$set: no data in $dir (run bin/fetch-match-benchmarks.sh)"); }
        $mode = is_file("$code/app/Lib/Harvester/Service/Rematch.php") ? 'rematch' : 'ingest';
        $d = PublicSets::evaluate($set, $dir, $mode, self::genericTokens(), 5, $every);
        unset($d['gates'], $d['missed_examples'], $d['unlabelled_examples']);
        $p = $every > 1 ? "public_sample.$set" : "public.$set";
        $metrics = $every > 1 ? [
            "$p.precision" => self::metric($d['all_splits']['precision'], 'higher'),
            "$p.recall" => self::metric($d['all_splits']['recall'], 'higher'),
            "$p.wrong_merges" => self::metric($d['wrong_merges'], 'lower'),
        ] : [
            "$p.precision_test" => self::metric($d['test']['precision'], 'higher'),
            "$p.recall_test" => self::metric($d['test']['recall'], 'higher'),
            "$p.precision_all" => self::metric($d['all_splits']['precision'], 'higher'),
            "$p.recall_all" => self::metric($d['all_splits']['recall'], 'higher'),
            "$p.wrong_merges" => self::metric($d['wrong_merges'], 'lower'),
        ];
        return ['metrics' => $metrics, 'details' => $d + ['mode' => $mode]];
    }

    /** The matcher's generic-token settings (harvester.yml), when the measured code has them (--code). */
    private static function genericTokens(): array
    {
        $config = RunQueries::loadConfig();
        return method_exists($config, 'entityGenericTokens') ? $config->entityGenericTokens() : [];
    }

    /** One frozen search of the wins registry, replayed and measured (Wins\FrozenSearches). */
    private static function frozen(string $root, string $alias): array
    {
        $registry = Wins\WinsRegistry::load("$root/" . Wins\WinsRegistry::FILE);
        $spec = $registry->frozen()[$alias] ?? throw new \InvalidArgumentException("no frozen search $alias in the wins registry");
        return Wins\FrozenSearches::measure($root, $alias, $spec, Wins\FrozenSearches::canaries($root), (float) $registry->policy('max_content_share', 0.25));
    }

    /**
     * Run 3 replayed through the engine from its saved pages (Run3Replay), in a process with no
     * network (NetworkGuard: any attempt fails the check). Every call it refused must be on the
     * reviewed list (REFUSED_ALLOWLIST).
     */
    private static function replay(string $root): array
    {
        Replay\NetworkGuard::install();
        $bench = "$root/storage/benchmarks/scourjet-run3";
        $spec = Wins\WinsRegistry::load("$root/" . Wins\WinsRegistry::FILE)->frozen()['run3'] ?? [];
        $r = Run3Replay::measure($root, Run3Snapshot::ensure($bench, "$root/storage/scourjet"), $bench, $spec);
        $attempts = Replay\NetworkGuard::attempts();
        if ($attempts !== []) {
            throw new \RuntimeException(count($attempts) . ' network attempts in the replay: '
                . implode('; ', array_map(static fn(array $a): string => "{$a[0]} {$a[1]}", array_slice($attempts, 0, 5))));
        }
        $allow = is_file("$root/" . self::REFUSED_ALLOWLIST)
            ? (array) (json_decode((string) file_get_contents("$root/" . self::REFUSED_ALLOWLIST), true)['refused'] ?? []) : [];
        $notAllowed = self::notAllowed($r['details']['refused'], $allow);
        $r['metrics']['replay.refused_not_allowed'] = self::metric(count($notAllowed), 'lower');
        $r['metrics']['replay.network_attempts'] = self::metric(0, 'lower');
        return ['metrics' => $r['metrics'], 'details' => $r['details'] + ['refused_not_allowed' => $notAllowed]];
    }

    /**
     * The operator-labelled cells of run 3's accuracy audit (storage/benchmarks/audit/<run 3>/,
     * bin/audit-sample.php), scored against the values the stored rows keep (Audit\AuditScore::
     * values): the precision of the labelled values kept, overall and per column. The stored
     * values do not move offline, so this holds the baselines a replay's values are scored
     * against. No labels.json yet: no metric (nothing to gate).
     */
    private static function audit(string $root): array
    {
        $dir = Audit\AuditFile::dir($root, Run3Snapshot::DATASET);
        $labels = Audit\AuditFile::labels("$dir/labels.json");
        if ($labels === []) {
            return ['metrics' => [], 'details' => ['labelled' => 0, 'note' => "no labels in $dir/labels.json yet"]];
        }
        return self::auditKept($root, "$dir/audit.json", $labels, 'audit');
    }

    /**
     * Run 3's audit cells the judge settled with confidence (bin/audit-judge.php; judged-labels.json,
     * written by bin/audit-report.php), scored like the operator's labels: the judged baseline a
     * replay's values are measured against, per column. No judged-labels.json: no metric.
     */
    private static function auditJudged(string $root): array
    {
        $dir = Audit\AuditFile::dir($root, Run3Snapshot::DATASET);
        $labels = Audit\AuditFile::labels("$dir/judged-labels.json");
        if ($labels === []) {
            return ['metrics' => [], 'details' => ['labelled' => 0, 'note' => "no judged labels in $dir/judged-labels.json yet"]];
        }
        return self::auditKept($root, "$dir/audit.json", $labels, 'audit_judged');
    }

    /**
     * The user's marks on run 3 as ground truth (MarksTruth: cells marked wrong, the values of rows
     * kept as verified), frozen in storage/benchmarks/marks/<run 3>.jsonl by bin/marks-snapshot.php,
     * scored like the audit's labels against the values the frozen snapshot's rows keep: per-column
     * precision on the marked cells. Those values never move offline, so this is the bar a replay's
     * values are scored against (AuditScore::values with the replay's rows). No marks yet: no metric.
     */
    private static function marks(string $root): array
    {
        $file = MarksTruth::file($root, Run3Snapshot::DATASET);
        $t = MarksTruth::cells(MarksTruth::load($file));
        if ($t['labels'] === []) {
            return ['metrics' => [], 'details' => ['labelled' => 0, 'note' => "no marks in $file yet (bin/marks-snapshot.php " . Run3Snapshot::DATASET . ')']];
        }
        return self::keptScore($root, $t['items'], $t['labels'], 'marks');
    }

    /** The labelled audit cells scored against the values run 3's stored rows keep, as metrics named $prefix.*. */
    private static function auditKept(string $root, string $auditFile, array $labels, string $prefix): array
    {
        return self::keptScore($root, Audit\AuditFile::read($auditFile)['items'], $labels, $prefix);
    }

    /** Labelled cells ($items in audit.json's shape) scored against the values run 3's stored rows keep, as metrics named $prefix.*. */
    private static function keptScore(string $root, array $items, array $labels, string $prefix): array
    {
        $tmp = sys_get_temp_dir() . "/sj_regression_{$prefix}_" . getmypid();
        try {
            $storage = Run3Snapshot::ensure("$root/storage/benchmarks/scourjet-run3", "$root/storage/scourjet")->copyTo($tmp);
            $byId = [];
            foreach (Run3Snapshot::rows($storage) as $row) { $byId[$row->id] = $row; }
        } finally {
            PublicSets::removeTree($tmp);
        }
        $r = Audit\AuditScore::values($items, $labels, static function (array $cell) use ($byId): ?string {
            $v = $byId[$cell['row']]->fields[$cell['column']] ?? null;
            return is_scalar($v) ? (string) $v : null;
        });
        $metrics = [
            "$prefix.precision" => self::metric($r['overall']['precision'], 'higher'),
            "$prefix.wrong_kept" => self::metric($r['overall']['wrong'], 'lower'),
            // Fewer labelled values still kept would quietly measure less.
            "$prefix.labelled_kept" => self::metric($r['overall']['n'], 'higher'),
        ];
        foreach ($r['by_column'] as $col => $c) { $metrics["$prefix.precision.$col"] = self::metric($c['precision'], 'higher'); }
        return ['metrics' => $metrics, 'details' => $r + ['labelled' => count($labels)]];
    }

    /**
     * The refused calls not on the reviewed list, each once, in order.
     *
     * @param list<string> $refused
     * @param list<string> $allowed
     * @return list<string>
     */
    public static function notAllowed(array $refused, array $allowed): array
    {
        return array_values(array_unique(array_diff($refused, $allowed)));
    }

    /**
     * phpunit's skipped, incomplete and risky counts, from its closing summary.
     *
     * @return array{skipped: int, risky: int, incomplete: int}
     */
    public static function phpunitCounts(string $output): array
    {
        $out = ['skipped' => 0, 'risky' => 0, 'incomplete' => 0];
        $lines = array_values(array_filter(explode("\n", $output), static fn(string $l): bool => str_starts_with(trim($l), 'Tests:')));
        $summary = (string) end($lines);
        foreach (array_keys($out) as $k) {
            if (preg_match('/\b' . ucfirst($k) . ': (\d+)/', $summary, $m)) { $out[$k] = (int) $m[1]; }
        }
        return $out;
    }

    // ── The wins registry ─────────────────────────────────────────────────────────

    /** The metrics the baselines gate: all but the frozen searches' and golden cases' (the wins registry gates those). */
    public static function baselineMetrics(array $metrics): array
    {
        return array_filter($metrics, static fn(string $k): bool => preg_match('/^(frozen|golden|tool_choice)\./', $k) !== 1, ARRAY_FILTER_USE_KEY);
    }

    /**
     * The run's wins (Wins\WinsRegistry::evaluate) on what its jobs measured, the frozen searches
     * that gave no rows (always a failure, whatever the registry says), and each job's details
     * (a stale win reads its uncovered prompts there).
     *
     * @return array{results: list<array<string, mixed>>, empty: list<string>, details: array<string, mixed>}
     */
    public static function wins(Wins\WinsRegistry $registry, array $run): array
    {
        $details = [];
        foreach ((array) ($run['details']['frozen'] ?? []) as $alias => $d) { $details["frozen:$alias"] = $d; }
        $empty = [];
        foreach ($run['metrics'] as $name => $m) {
            if (preg_match('/^frozen\.([^.]+)\.rows$/', $name, $x) && ($m['value'] ?? null) === 0 && !in_array($x[1], $registry->retired(), true)) { $empty[] = $x[1]; }
        }
        sort($empty);
        return ['results' => $registry->evaluate($run['metrics'], array_keys($run['seconds']), $run['errors'], $details), 'empty' => $empty, 'details' => $details];
    }

    // ── Baselines in scope, report, summary ───────────────────────────────────────

    /** The baselines of the checks that ran (a metric's check is its name up to the first dot). */
    public static function scope(array $baselines, array $checks): array
    {
        return array_filter($baselines, static fn(string $name): bool => in_array(strstr($name, '.', true) ?: $name, $checks, true), ARRAY_FILTER_USE_KEY);
    }

    /** The commit measured: git's, or for a `git archive` export the one named in its .regression-commit. */
    public static function commit(string $root): string
    {
        if (!is_dir("$root/.git") && is_file("$root/.regression-commit")) {
            return trim((string) file_get_contents("$root/.regression-commit")) . ' (clean export)';
        }
        $sha = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --short HEAD 2>/dev/null'));
        $dirty = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain --untracked-files=no 2>/dev/null'));
        return $sha . ($dirty !== '' ? ' (with uncommitted changes)' : '');
    }

    private static function fmt(mixed $v): string
    {
        return match (true) {
            $v === null => 'n/a',
            is_float($v) && $v <= 1.0 && $v >= 0.0 => sprintf('%.1f%%', 100 * $v),
            is_float($v) => sprintf('%.2f', $v),
            default => (string) $v,
        };
    }

    /** The console lines: the verdict, what moved, how long. */
    public static function summary(array $comparison, array $run, bool $failed): string
    {
        $out = ($failed ? 'FAIL' : 'PASS') . sprintf(" (%.0fs)\n", $run['total_seconds']);
        foreach ($comparison as $c) {
            if ($c['status'] === Baselines::OK) { continue; }
            $out .= sprintf("  %-7s %s: %s -> %s\n", strtoupper($c['status']), $c['metric'], self::fmt($c['baseline']), self::fmt($c['now']));
        }
        foreach ($run['errors'] as $job => $e) { $out .= "  ERROR   $job: $e\n"; }
        if (($pinned = self::pinnedCalls($run)) !== null) { $out .= '  ' . $pinned . "\n"; }
        return $out;
    }

    /**
     * What the frozen replays asked on the recorded models while the engine names others (LlmReplay::recordedModel): a
     * replay keeps each call's recorded model, so the gate holds what the engine does with the recorded answers, never
     * how the models the engine names now answer (that is the live canary's). Null when no frozen search ran.
     */
    public static function pinnedCalls(array $run): ?string
    {
        $frozen = (array) ($run['details']['frozen'] ?? []);
        if ($frozen === []) { return null; }
        $n = 0;
        $by = [];
        foreach ($frozen as $d) {
            $n += (int) ($d['llm']['pinned_model'] ?? 0);
            foreach ((array) ($d['llm']['pinned_by_purpose'] ?? []) as $p => $c) { $by[$p] = ($by[$p] ?? 0) + (int) $c; }
        }
        ksort($by);
        return sprintf('replayed on the recorded models: %d calls across %d frozen searches%s', $n, count($frozen),
            $by === [] ? '' : ' (' . implode(', ', array_map(static fn(string $p, int $c): string => "$p $c", array_keys($by), $by)) . ')');
    }

    public static function report(string $root, string $tier, array $checks, ?string $code, array $run, array $comparison, bool $failed, array $wins = ['results' => [], 'empty' => []]): string
    {
        $snap = Run3Snapshot::ensure("$root/storage/benchmarks/scourjet-run3", "$root/storage/scourjet");
        $md = "# Regression suite: $tier tier\n\n";
        $md .= '- **Result:** ' . ($failed ? 'FAIL' : 'PASS') . "\n";
        $md .= '- **When:** ' . gmdate('Y-m-d H:i') . " UTC\n";
        $md .= '- **Commit:** ' . self::commit($root) . "\n";
        $md .= '- **Matcher measured:** ' . ($code ?? 'this checkout') . "\n";
        $md .= '- **Checks:** ' . implode(', ', $checks) . "\n";
        $md .= '- **Run 3 snapshot:** taken ' . $snap->taken() . "\n";
        $budget = self::BUDGET[$tier];
        $md .= sprintf("- **Runtime:** %.0f s (the %s tier aims at %d s or less)%s\n\n", $run['total_seconds'], $tier, $budget,
            $run['total_seconds'] > $budget ? ' **over its budget**' : '');

        $md .= "## Wins\n\n" . strtok(Wins\WinsRegistry::table($wins['results']), "\n") . ".\n\n";
        if (($pinned = self::pinnedCalls($run)) !== null) { $md .= ucfirst($pinned) . ".\n\n"; }
        foreach ($wins['empty'] as $alias) { $md .= "**Frozen search $alias gave no rows** (always a failure).\n\n"; }
        $md .= Wins\WinsRegistry::markdown($wins['results']);
        $md .= "## Gate\n\n";
        $moved = array_values(array_filter($comparison, static fn(array $c): bool => $c['status'] !== Baselines::OK));
        if ($moved === [] && $run['errors'] === []) {
            $md .= "Every metric is at its baseline.\n\n";
        } else {
            $md .= "| metric | baseline | now | tolerance | status |\n|---|---|---|---|---|\n";
            $rank = [Baselines::WORSE => 0, Baselines::MISSING => 1, Baselines::BETTER => 2, Baselines::NEW => 3];
            usort($moved, static fn($a, $b) => [$rank[$a['status']], $a['metric']] <=> [$rank[$b['status']], $b['metric']]);
            foreach ($moved as $c) {
                $md .= sprintf("| %s | %s | %s | %s | %s |\n", $c['metric'], self::fmt($c['baseline']), self::fmt($c['now']), $c['tolerance'],
                    in_array($c['status'], [Baselines::WORSE, Baselines::MISSING], true) ? '**' . $c['status'] . '**' : $c['status']);
            }
            foreach ($run['errors'] as $job => $e) { $md .= "\n**$job did not finish:** " . str_replace("\n", ' / ', $e) . "\n"; }
            $md .= "\nBetter or new metrics become baselines only with `php bin/regression.php --$tier --update-baselines`, in a reviewed commit.\n\n";
        }
        $md .= "<details><summary>All metrics</summary>\n\n| metric | baseline | now | status |\n|---|---|---|---|\n";
        foreach ($comparison as $c) { $md .= sprintf("| %s | %s | %s | %s |\n", $c['metric'], self::fmt($c['baseline']), self::fmt($c['now']), $c['status']); }
        $md .= "\n</details>\n\n";

        $md .= "## Runtime per check\n\n| check | seconds |\n|---|---|\n";
        foreach ($run['seconds'] as $job => $s) { $md .= "| $job | $s |\n"; }
        $md .= "\n";

        if (isset($run['details']['run3_pairs'])) { $md .= self::run3Section($run['details']['run3_pairs']); }
        foreach (['public_sample' => 'Public benchmarks, 1 in ' . self::SAMPLE_EVERY . ' sample', 'public' => 'Public benchmarks, whole'] as $check => $title) {
            if (isset($run['details'][$check])) { $md .= self::publicSection($title, $run['details'][$check]); }
        }
        if (isset($run['details']['replay'])) { $md .= Run3Replay::section($run['details']['replay']); }
        if (isset($run['details']['frozen'])) { $md .= Wins\FrozenSearches::section($run['details']['frozen']); }
        if (isset($run['details']['golden'])) { $md .= Golden\GoldenCases::section($run['details']['golden']); }
        if (isset($run['details']['tool_choice'])) { $md .= ToolChoice\ToolChoice::section((array) $run['details']['tool_choice']); }
        if (isset($run['details']['audit'])) { $md .= self::auditSection($run['details']['audit']); }
        if (isset($run['details']['audit_judged'])) { $md .= self::auditSection($run['details']['audit_judged'], 'Run 3, cells the audit judge settled'); }
        if (isset($run['details']['attribution'])) { $md .= AttributionCheck::section($run['details']['attribution']); }
        if (isset($run['details']['recipes'])) { $md .= RecipeCheck::section($run['details']['recipes']); }
        if (isset($run['details']['marks'])) { $md .= self::auditSection($run['details']['marks'], "Run 3, the user's marks"); }
        if (isset($run['details']['phpunit'])) {
            $p = $run['details']['phpunit'];
            $md .= "## phpunit\n\n";
            $md .= sprintf("%d tests, %d failed, %d skipped. Characterization traces: %d passed, %d failed. Reveal browser tests: %d passed, %d skipped.\n\n",
                $p['tests'], $p['failed'], $p['skipped'], $p['traces_passed'], $p['traces_failed'], $p['browser_passed'], $p['browser_skipped']);
            foreach (array_slice($p['failures'], 0, 30) as $f) { $md .= "- $f\n"; }
            $md .= "\n";
        }
        return $md;
    }

    private static function run3Section(array $r): string
    {
        $md = "## Run 3, operator-labelled pairs\n\n";
        $md .= sprintf("%d pairs labelled (%d unsure, left out). Decided again by the matcher measured: precision %s, recall %s, %d wrong merges, %d missed (tp %d, tn %d). Recall is over the stratified sample, not the run.\n\n",
            $r['labelled'], $r['unsure'], self::fmt($r['precision']), self::fmt($r['recall']), $r['fp'], $r['fn'], $r['tp'], $r['tn']);
        $s = $r['stored_decision'];
        $md .= sprintf("The decisions recorded when the sample was drawn (commit %s) scored precision %s, recall %s. Pairs decided differently now: %s.\n\n",
            $r['drawn_at_commit'] ?? '?', self::fmt($s['precision']), self::fmt($s['recall']), $r['changed_since_drawn'] === [] ? 'none' : implode(', ', $r['changed_since_drawn']));
        if ($r['wrong'] === []) { return $md . "The matcher gets every labelled pair right.\n\n"; }
        $md .= "### What the wrong pairs have in common\n\n| pattern | pairs |\n|---|---|\n";
        foreach ($r['patterns'] as $p => $n) { $md .= "| $p | $n |\n"; }
        $md .= "\n### Every pair the matcher gets wrong\n\n";
        $md .= "| pair | labelled / decided | pattern | A | B | why |\n|---|---|---|---|---|---|\n";
        $cell = static fn(array $side): string => str_replace('|', '\\|', implode(' · ', array_map(static fn($v): string => is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE),
            array_filter($side['fields'], static fn($v): bool => $v !== '' && $v !== null)))) . ' (' . implode(', ', $side['hosts']) . ')';
        foreach ($r['wrong'] as $w) {
            $md .= sprintf("| %s | %s, %s | %s | %s | %s | %s |\n", $w['id'], $w['kind'] === 'missed' ? 'same' : 'different', $w['decision'],
                $w['pattern'], $cell($w['a']), $cell($w['b']), str_replace('|', '\\|', $w['why']));
        }
        return $md . "\n";
    }

    private static function auditSection(array $r, string $title = 'Run 3, operator-labelled cells'): string
    {
        $md = "## $title\n\n";
        if (($r['labelled'] ?? 0) === 0 || !isset($r['overall'])) { return $md . ($r['note'] ?? 'No labels yet.') . "\n\n"; }
        $md .= sprintf("%d cells labelled. Values kept now: precision %s (%d right, %d wrong; %d dropped, %d changed since labelled).\n\n",
            $r['labelled'], self::fmt($r['overall']['precision']), $r['overall']['correct'], $r['overall']['wrong'], $r['overall']['dropped'], $r['overall']['changed']);
        $md .= "| column | precision | Wilson 95% | right | wrong | dropped | changed |\n|---|---|---|---|---|---|---|\n";
        foreach ($r['by_column'] as $col => $c) {
            $md .= sprintf("| %s | %s | %s to %s | %d | %d | %d | %d |\n", $col, self::fmt($c['precision']), self::fmt($c['low']), self::fmt($c['high']),
                $c['correct'], $c['wrong'], $c['dropped'], $c['changed']);
        }
        return $md . "\n";
    }

    private static function publicSection(string $title, array $sets): string
    {
        $md = "## $title\n\n| benchmark | records A/B | mode | P test | R test | P all | R all | wrong merges | seconds |\n|---|---|---|---|---|---|---|---|---|\n";
        ksort($sets);
        foreach ($sets as $name => $d) {
            $md .= sprintf("| %s | %d/%d | %s | %s | %s | %s | %s | %d | %s |\n", $name, $d['records']['A'], $d['records']['B'], $d['mode'],
                self::fmt($d['test']['precision']), self::fmt($d['test']['recall']), self::fmt($d['all_splits']['precision']), self::fmt($d['all_splits']['recall']),
                $d['wrong_merges'], $d['seconds']);
        }
        foreach ($sets as $name => $d) {
            foreach ($d['wrong_merge_examples'] as $e) {
                $md .= "- $name wrong merge {$e['pair']}: " . json_encode($e['a'], JSON_UNESCAPED_UNICODE) . ' / ' . json_encode($e['b'], JSON_UNESCAPED_UNICODE) . "\n";
            }
        }
        return $md . "\n";
    }

    // ── The mutation proof ────────────────────────────────────────────────────────

    /**
     * Each mutant: the checkout copied to /tmp (its app, bin, test and vendor; the benchmarks
     * linked, read only) with one merge rule broken, then its fast tier run, gated on this
     * checkout's baselines. The suite must fail on every mutant: exit 0 when it does. What caught
     * each one is printed (unit tests, labelled pairs, public benchmarks).
     */
    public static function mutation(string $root): int
    {
        $caught = 0;
        foreach (self::MUTANTS as $name => [$file, $from, $to, $what]) {
            $dir = sys_get_temp_dir() . "/sj_mutant_{$name}_" . getmypid();
            PublicSets::removeTree($dir);
            mkdir("$dir/storage", 0777, true);
            foreach (['app', 'bin', 'test', 'vendor', 'phpunit.xml', 'composer.json'] as $p) {
                exec('cp -a ' . escapeshellarg("$root/$p") . ' ' . escapeshellarg("$dir/$p"), $o, $c);
                if ($c !== 0) { fwrite(STDERR, "mutant $name: could not copy $p\n"); return 2; }
            }
            symlink("$root/storage/benchmarks", "$dir/storage/benchmarks");
            $src = (string) file_get_contents("$dir/app/$file");
            if (substr_count($src, $from) !== 1) {
                fwrite(STDERR, "mutant $name: the code to break is not in app/$file exactly once; update Regression::MUTANTS\n");
                PublicSets::removeTree($dir);
                return 2;
            }
            file_put_contents("$dir/app/$file", str_replace($from, $to, $src));
            echo "Mutant $name: $what\n";
            $proc = proc_open([PHP_BINARY, "$dir/bin/regression.php", '--fast', "--report=$dir/report.md"],
                [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir);
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($proc);
            $worse = array_values(array_filter(explode("\n", $output), static fn(string $l): bool => str_contains($l, 'WORSE') || str_contains($l, 'MISSING') || str_contains($l, 'ERROR')));
            if ($exit === 1 && $worse !== []) {
                $caught++;
                echo "  caught: the fast tier fails on\n" . implode("\n", array_map(static fn(string $l): string => '    ' . trim($l), $worse)) . "\n";
            } else {
                echo "  NOT caught (exit $exit)\n" . $output;
            }
            PublicSets::removeTree($dir);
        }
        printf("%d of %d mutants caught\n", $caught, count(self::MUTANTS));
        return $caught === count(self::MUTANTS) ? 0 : 1;
    }
}
