<?php
namespace App\Lib\Harvester\Timing;

use App\Lib\Harvester\Llm\LlmReplay;

/**
 * Where a pass's time went, from what a storage keeps (bin/pass-timings.php): its passes (runs/), their recordings
 * (llm-log/) and their saved pages (cache/). Observation only.
 *
 * - measured: a recording made since its calls are timed (Llm\LlmRecorder: each line's `t`, a `read` line for each saved
 *   page read) gives each call its start, its duration and its wait for a turn (by why: pace, target, slot, retry,
 *   cooldown, queue).
 * - estimated: an older recording holds whole-second stamps only: an AI line is stamped when the call ended, a provider
 *   line and a failed read's when it started, a saved page when it was saved (its end). The calls ran one after another,
 *   so each interval between two stamps is given to the call it covers: one that ends at an end stamp is that call's; one
 *   between two start stamps is the first call's; one from an end stamp to a start stamp is no call's (PHP's own work, or
 *   what nothing recorded). An interval from a start stamp to an end stamp covers two calls: an AI call takes what its model
 *   says it takes (MODEL: a fixed part and its output tokens at a measured rate), a saved page shares it with the call
 *   before by their kinds' typical times (the medians of the storage's clean intervals). Estimates, said as such.
 *
 * Each pass: its wall time (its start to its finish, or to its last call: its end checks run after its finish stamp), the
 * time in each kind of call (service time: its waits for a turn apart), the waits, the time
 * some call was out (busy), the calls side by side (overlap: their sum less busy), the rest (other: PHP and what no call
 * recorded) and its longest calls. Each call is kept too (calls), and book() turns them into the latencies a replay takes
 * (the battery replay's latency fake).
 */
final class PassTimings
{
    /** The kinds of call, in the order they are reported. */
    public const KINDS = ['read', 'read_failed', 'ai', 'serp', 'resolve', 'crawl', 'provider'];

    /** An AI call's estimated seconds: FIXED, plus its output tokens at TOKENS_PER_SECOND (fitted on battery run 3's clean intervals). */
    public const MODEL_FIXED = 1.1;
    public const MODEL_TOKENS_PER_SECOND = 384.0;

    /** Typical seconds of a kind when a storage gives no clean interval of it (battery run 3's medians). */
    private const FALLBACK = ['read' => 5.0, 'read_failed' => 7.0, 'serp' => 3.5, 'resolve' => 3.2, 'crawl' => 0.8, 'provider' => 2.0, 'ai' => 2.0];

    /** Calls listed as a pass's longest. */
    public const LONGEST = 5;

    /**
     * Every finished pass of a storage ($only: a pass id or a dataset id) and every call of theirs.
     *
     * @return array{passes: list<array<string, mixed>>, calls: list<array<string, mixed>>}
     */
    public static function ofStorage(string $storage, ?string $only = null): array
    {
        $s = rtrim($storage, '/');
        $runs = [];
        foreach (glob("$s/runs/*.json") ?: [] as $f) {
            $r = json_decode((string) file_get_contents($f), true);
            if (!is_array($r) || !is_string($r['startedAt'] ?? null) || !is_string($r['finishedAt'] ?? null)) { continue; }
            if ($only !== null && ($r['id'] ?? null) !== $only && ($r['datasetId'] ?? null) !== $only) { continue; }
            $runs[] = $r;
        }
        usort($runs, static fn(array $a, array $b): int => [$a['startedAt'], $a['id']] <=> [$b['startedAt'], $b['id']]);
        $raw = [];
        $pages = [];
        foreach ($runs as $r) {
            $ds = (string) ($r['datasetId'] ?? '');
            $file = "$s/llm-log/$ds/{$r['id']}.jsonl.gz";
            $lines = is_file($file) ? LlmReplay::read($file) : [];
            $measured = false;
            foreach ($lines as $l) { if (is_array($l['t'] ?? null)) { $measured = true; break; } }
            if (!$measured && !isset($pages[$ds])) { $pages[$ds] = self::savedPages("$s/cache/$ds"); }
            $raw[] = ['run' => $r, 'lines' => $lines, 'measured' => $measured];
        }
        // The typical time of each kind, from the clean intervals of the estimated passes (a kind with none: FALLBACK).
        $typical = self::typical(array_map(static fn(array $x): array => self::events($x['run'], $x['lines'], $pages[(string) ($x['run']['datasetId'] ?? '')] ?? []),
            array_values(array_filter($raw, static fn(array $x): bool => !$x['measured']))));
        $passes = [];
        $calls = [];
        foreach ($raw as $x) {
            $r = $x['run'];
            $t0 = self::ts((string) $r['startedAt']);
            $t1 = self::ts((string) $r['finishedAt']);
            $own = $x['measured'] ? self::measuredCalls($x['lines']) : self::estimatedCalls(self::events($r, $x['lines'], $pages[(string) ($r['datasetId'] ?? '')] ?? []), $t0, $t1, $typical);
            foreach ($own as $i => $c) { $own[$i] = ['pass' => (string) $r['id']] + $c; }
            $passes[] = self::report($r, $own, $t0, $t1, $x['measured'] ? 'measured' : 'estimated');
            array_push($calls, ...$own);
        }
        return ['passes' => $passes, 'calls' => $calls];
    }

    /**
     * The latencies a replay takes from these calls (the battery replay's latency fake): each call's service time (what it
     * took less its wait for a turn: the replay waits its own turns) by its request's key, in order; each saved page read's
     * by its path and page as well ("<path> <url>"); and each kind's median, for a call the book does not hold.
     *
     * @param list<array<string, mixed>> $calls
     * @return array{version: int, calls: array<string, list<float>>, reads: array<string, list<float>>, typical: array<string, float>}
     */
    public static function book(array $calls): array
    {
        $byKey = [];
        $reads = [];
        $kinds = [];
        foreach ($calls as $c) {
            $s = round(max(0.0, (float) $c['end'] - (float) $c['start'] - (float) ($c['wait'] ?? 0.0)), 3);
            if (is_string($c['key'] ?? null) && $c['key'] !== '') { $byKey[$c['key']][] = $s; }
            if (in_array($c['kind'], ['read', 'read_failed'], true) && ($c['url'] ?? '') !== '') { $reads[$c['path'] . ' ' . $c['url']][] = $s; }
            $kinds[$c['kind']][] = $s;
        }
        $typical = [];
        foreach (self::KINDS as $k) { $typical[$k] = isset($kinds[$k]) ? self::median($kinds[$k]) : self::FALLBACK[$k]; }
        return ['version' => 1, 'calls' => $byKey, 'reads' => $reads, 'typical' => $typical];
    }

    /** A plain-text report of ofStorage()'s passes, and their totals. @param array{passes: list<array<string, mixed>>} $result */
    public static function text(array $result): string
    {
        $out = [];
        $tot = ['wall' => 0.0, 'busy' => 0.0, 'overlap' => 0.0, 'other' => 0.0, 'kinds' => [], 'waits' => [], 'how' => []];
        $label = ['read' => 'page reads', 'read_failed' => 'failed reads', 'ai' => 'AI', 'serp' => 'SERP', 'resolve' => 'SERP resolve', 'crawl' => 'crawl API', 'provider' => 'other providers'];
        $lines = static function (array $p) use ($label): array {
            $wall = max(1e-9, (float) $p['wall']);
            $l = [];
            foreach (self::KINDS as $k) {
                $x = $p['kinds'][$k] ?? null;
                if ($x === null || $x['calls'] === 0) { continue; }
                $l[] = sprintf('    %-16s %8.1f s %5.1f%%  %4d calls', $label[$k], $x['seconds'], 100 * $x['seconds'] / $wall, $x['calls']);
            }
            $w = array_sum($p['waits']);
            if ($w > 0) {
                $l[] = sprintf('    %-16s %8.1f s %5.1f%%  %s', 'waiting a turn', $w, 100 * $w / $wall,
                    implode(', ', array_map(static fn(string $k, float $v): string => sprintf('%s %.1f s', $k, $v), array_keys($p['waits']), $p['waits'])));
            }
            $l[] = sprintf('    %-16s %8.1f s %5.1f%%', 'side by side', $p['overlap'], 100 * $p['overlap'] / $wall);
            $l[] = sprintf('    %-16s %8.1f s %5.1f%%  (PHP and what no call recorded)', 'other', $p['other'], 100 * $p['other'] / $wall);
            return $l;
        };
        foreach ($result['passes'] as $p) {
            $out[] = sprintf('pass %s (search %s, pass %d) %.0f s, stopped %s, %s', $p['pass'], $p['dataset'], $p['cycle'], $p['wall'], $p['stop'] ?? '?',
                $p['how'] === 'measured' ? 'measured' : 'estimated from whole-second stamps');
            array_push($out, ...$lines($p));
            if ($p['longest'] !== []) {
                $out[] = '    longest: ' . implode('; ', array_map(static fn(array $c): string => sprintf('%.1f s %s %s%s%s', $c['seconds'], $label[$c['kind']] ?? $c['kind'], $c['path'],
                    $c['host'] !== '' ? ' ' . $c['host'] : '', isset($c['outcome']) ? ' (' . $c['outcome'] . ')' : ''), $p['longest']));
            }
            foreach (['wall', 'busy', 'overlap', 'other'] as $k) { $tot[$k] += $p[$k]; }
            foreach ($p['kinds'] as $k => $x) {
                $tot['kinds'][$k]['seconds'] = ($tot['kinds'][$k]['seconds'] ?? 0.0) + $x['seconds'];
                $tot['kinds'][$k]['calls'] = ($tot['kinds'][$k]['calls'] ?? 0) + $x['calls'];
            }
            foreach ($p['waits'] as $k => $v) { $tot['waits'][$k] = ($tot['waits'][$k] ?? 0.0) + $v; }
            $tot['how'][$p['how']] = ($tot['how'][$p['how']] ?? 0) + 1;
        }
        if (count($result['passes']) > 1) {
            $out[] = sprintf('all %d passes: %.0f s (%.1f min), %s', count($result['passes']), $tot['wall'], $tot['wall'] / 60,
                implode(', ', array_map(static fn(string $k, int $n): string => "$n $k", array_keys($tot['how']), $tot['how'])));
            array_push($out, ...$lines($tot));
        }
        return implode("\n", $out) . "\n";
    }

    /**
     * One pass's report from its calls.
     *
     * @param array<string, mixed> $run
     * @param list<array<string, mixed>> $calls
     * @return array<string, mixed>
     */
    private static function report(array $run, array $calls, float $t0, float $t1, string $how): array
    {
        $kinds = [];
        $waits = [];
        $sum = 0.0;
        $spans = [];
        foreach ($calls as $c) {
            $d = max(0.0, $c['end'] - $c['start']);
            $kinds[$c['kind']]['calls'] = ($kinds[$c['kind']]['calls'] ?? 0) + 1;
            $kinds[$c['kind']]['seconds'] = ($kinds[$c['kind']]['seconds'] ?? 0.0) + max(0.0, $d - (float) ($c['wait'] ?? 0.0));
            foreach ((array) ($c['waits'] ?? []) as $k => $v) { $waits[$k] = ($waits[$k] ?? 0.0) + (float) $v; }
            $sum += $d;
            $spans[] = [$c['start'], $c['end']];
        }
        $ordered = [];
        foreach (self::KINDS as $k) { if (isset($kinds[$k])) { $ordered[$k] = $kinds[$k]; } }
        $busy = self::union($spans);
        // The pass's end checks (the row-kind net, its summary) run after its finish stamp: its time runs to its last call.
        $wall = max(0.0, max($t1, ...array_column($spans, 1), ...[$t1]) - $t0);
        usort($calls, static fn(array $a, array $b): int => ($b['end'] - $b['start']) <=> ($a['end'] - $a['start']));
        $longest = array_map(static fn(array $c): array => ['kind' => $c['kind'], 'seconds' => round($c['end'] - $c['start'], 3), 'wait' => round((float) ($c['wait'] ?? 0.0), 3),
            'path' => (string) ($c['path'] ?? ''), 'host' => self::host((string) ($c['url'] ?? ''))] + (isset($c['outcome']) ? ['outcome' => $c['outcome']] : []), array_slice($calls, 0, self::LONGEST));
        return ['pass' => (string) $run['id'], 'dataset' => (string) ($run['datasetId'] ?? ''), 'cycle' => (int) ($run['cycle'] ?? 0), 'stop' => $run['summary']['stopReason'] ?? null,
            'how' => $how, 'wall' => $wall, 'kinds' => $ordered, 'waits' => $waits, 'busy' => $busy, 'overlap' => max(0.0, $sum - $busy), 'other' => max(0.0, $wall - $busy),
            'longest' => $longest];
    }

    /**
     * A measured recording's calls: each line with a timing.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private static function measuredCalls(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $t = $l['t'] ?? null;
            $kind = self::kind($l);
            if (!is_array($t) || $kind === null) { continue; }
            $start = (float) ($t['start'] ?? 0.0);
            $c = ['kind' => $kind, 'key' => (string) ($l['key'] ?? $l['call'] ?? ''), 'path' => (string) ($l['path'] ?? ''), 'url' => self::urlOf($l),
                'start' => $start, 'end' => $start + (float) ($t['ms'] ?? 0.0) / 1000, 'wait' => (float) ($t['wait_ms'] ?? 0.0) / 1000,
                'waits' => array_map(static fn($v): float => (float) $v / 1000, (array) ($t['waits'] ?? [])), 'outcome' => (string) ($t['outcome'] ?? '')];
            if ($kind === 'ai') { $c['tokens_out'] = (int) ($l['answer']['usage']['out'] ?? 0); }
            $out[] = $c;
        }
        return $out;
    }

    /**
     * An older recording's stamps, and its search's pages saved during the pass, as one time-ordered list: [t, order, kind,
     * anchored at its end?, the call].
     *
     * @param array<string, mixed> $run
     * @param list<array<string, mixed>> $lines
     * @param list<array{url: string, mode: string, at: int}> $pages
     * @return list<array{0: float, 1: int, 2: string, 3: bool, 4: array<string, mixed>}>
     */
    private static function events(array $run, array $lines, array $pages): array
    {
        $t0 = self::ts((string) $run['startedAt']);
        $t1 = self::ts((string) $run['finishedAt']);
        $ev = [];
        foreach ($lines as $l) {
            $kind = self::kind($l);
            if ($kind === null || $kind === 'read' || !is_string($l['at'] ?? null)) { continue; }
            $c = ['kind' => $kind, 'key' => (string) ($l['key'] ?? ''), 'path' => (string) ($l['path'] ?? ''), 'url' => self::urlOf($l)];
            if (isset($l['response']['status'])) { $c['outcome'] = (string) $l['response']['status']; }
            elseif (is_array($l['error'] ?? null)) { $c['outcome'] = 'error:' . substr((string) ($l['error']['class'] ?? ''), (int) strrpos('\\' . (string) ($l['error']['class'] ?? ''), '\\')); }
            if ($kind === 'ai') { $c['tokens_out'] = (int) ($l['answer']['usage']['out'] ?? 0); $c['outcome'] = is_array($l['answer']['error'] ?? null) ? 'error' : 'ok'; }
            $ev[] = [self::ts($l['at']), (int) ($l['seq'] ?? 0), $kind, $kind === 'ai', $c];
        }
        foreach ($pages as $p) {
            if ($p['at'] < $t0 || $p['at'] > $t1 + 1) { continue; }
            $ev[] = [(float) $p['at'], PHP_INT_MAX, 'read', true, ['kind' => 'read', 'key' => '', 'path' => str_starts_with($p['mode'], 'markdown') ? '/markdown' : '/scrape', 'url' => $p['url'], 'outcome' => 'saved']];
        }
        usort($ev, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return $ev;
    }

    /**
     * Each kind's typical seconds from clean intervals: a call stamped at its start followed by another stamped at its start
     * (the first's duration), and a saved page whose interval began at another call's end.
     *
     * @param list<list<array{0: float, 1: int, 2: string, 3: bool, 4: array<string, mixed>}>> $passes
     * @return array<string, float>
     */
    private static function typical(array $passes): array
    {
        $seen = [];
        foreach ($passes as $ev) {
            for ($i = 1, $n = count($ev); $i < $n; $i++) {
                [$ta, , $ka, $endA] = $ev[$i - 1];
                [$tb, , $kb, $endB] = $ev[$i];
                if (!$endA && !$endB) { $seen[$ka][] = $tb - $ta; }
                if ($endA && $endB && $kb === 'read') { $seen['read'][] = $tb - $ta; }
            }
        }
        $out = self::FALLBACK;
        foreach ($seen as $k => $xs) {
            $xs = array_values(array_filter($xs, static fn(float $x): bool => $x > 0));
            if ($xs !== []) { $out[$k] = self::median($xs); }
        }
        return $out;
    }

    /**
     * The calls of an older recording, each given its interval (see the class).
     *
     * @param list<array{0: float, 1: int, 2: string, 3: bool, 4: array<string, mixed>}> $ev
     * @param array<string, float> $typical
     * @return list<array<string, mixed>>
     */
    private static function estimatedCalls(array $ev, float $t0, float $t1, array $typical): array
    {
        $out = [];
        $prevT = $t0;
        $prev = null;   // the call stamped at its start, still out (an index into $out), or null
        foreach ($ev as [$t, , $kind, $isEnd, $c]) {
            $t = max($t, $prevT);
            $gap = $t - $prevT;
            if ($isEnd) {
                if ($prev !== null) {
                    // From a start stamp to an end stamp: the call still out and this one share the interval.
                    $mine = $kind === 'ai' ? min(self::model((int) ($c['tokens_out'] ?? 0)), $gap)
                        : $gap * $typical[$kind] / max(1e-9, $typical[$kind] + $typical[$out[$prev]['kind']]);
                    $out[$prev]['end'] = $t - $mine;
                    $out[] = $c + ['start' => $t - $mine, 'end' => $t, 'wait' => 0.0];
                } else {
                    $out[] = $c + ['start' => $prevT, 'end' => $t, 'wait' => 0.0];
                }
                $prev = null;
            } else {
                if ($prev !== null) { $out[$prev]['end'] = $t; }
                $out[] = $c + ['start' => $t, 'end' => $t, 'wait' => 0.0];
                $prev = count($out) - 1;
            }
            $prevT = $t;
        }
        if ($prev !== null) { $out[$prev]['end'] = max($out[$prev]['start'], $t1); }
        return $out;
    }

    /** An AI call's estimated seconds (MODEL_FIXED and its output tokens). */
    public static function model(int $tokensOut): float
    {
        return self::MODEL_FIXED + max(0, $tokensOut) / self::MODEL_TOKENS_PER_SECOND;
    }

    /** A recording line's kind of call, or null for none (a state, a mark). @param array<string, mixed> $l */
    private static function kind(array $l): ?string
    {
        $path = (string) ($l['path'] ?? '');
        return match ((string) ($l['type'] ?? 'llm')) {
            'llm' => is_string($l['key'] ?? null) ? 'ai' : null,
            'read' => 'read',
            'page' => 'read_failed',
            'search' => match (true) {
                ($l['provider'] ?? '') === 'crawl' => 'crawl',
                str_starts_with($path, '/serp/resolve') => 'resolve',
                str_starts_with($path, '/serp') => 'serp',
                default => 'provider',
            },
            default => null,
        };
    }

    /** @param array<string, mixed> $l */
    private static function urlOf(array $l): string
    {
        if (is_string($l['url'] ?? null)) { return $l['url']; }
        $u = $l['params']['url'] ?? ($l['body']['url'] ?? null);
        return is_string($u) ? $u : '';
    }

    private static function host(string $url): string
    {
        $h = strtolower((string) parse_url($url, PHP_URL_HOST));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** @return list<array{url: string, mode: string, at: int}> a search's saved pages, when each was saved */
    private static function savedPages(string $dir): array
    {
        $out = [];
        foreach (glob("$dir/*.json.gz") ?: [] as $f) {
            $e = json_decode((string) @gzdecode((string) file_get_contents($f)), true);
            if (is_array($e) && is_string($e['url'] ?? null) && is_numeric($e['fetched_at'] ?? null)) {
                $out[] = ['url' => $e['url'], 'mode' => (string) ($e['mode'] ?? ''), 'at' => (int) $e['fetched_at']];
            }
        }
        return $out;
    }

    /** Seconds covered by at least one of the intervals. @param list<array{0: float, 1: float}> $spans */
    private static function union(array $spans): float
    {
        usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $total = 0.0;
        $end = -INF;
        foreach ($spans as [$a, $b]) {
            if ($b <= $end) { continue; }
            $total += $b - max($a, $end);
            $end = $b;
        }
        return $total;
    }

    /** @param list<float> $xs */
    private static function median(array $xs): float
    {
        sort($xs);
        $n = count($xs);
        return $n === 0 ? 0.0 : ($n % 2 === 1 ? (float) $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2);
    }

    private static function ts(string $iso): float
    {
        return (float) (new \DateTimeImmutable($iso))->getTimestamp();
    }
}
