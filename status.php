<?php
/**
 * Realtime status for a harvest run.
 *   php status.php [job] [--watch]
 * Reads the JSON status file the run writes after each step.
 */
require __DIR__ . '/vendor/autoload.php';

use App\Lib\Harvester\StatusWriter;

$args = array_slice($argv, 1);
$watch = in_array('--watch', $args, true);
$job = null;
foreach ($args as $a) {
    if ($a !== '--watch') { $job = $a; }
}
if ($job === null) {
    fwrite(STDERR, "Usage: php status.php <job> [--watch]\n");
    exit(1);
}
$path = StatusWriter::pathFor($job, __DIR__ . '/storage/runs');

function bar(int $pct, int $width = 30): string
{
    $pct = max(0, min(100, $pct));
    $filled = (int) round($width * $pct / 100);
    return '[' . str_repeat('#', $filled) . str_repeat('-', $width - $filled) . "] {$pct}%";
}

function usd($v): string { return '$' . number_format((float) $v, 4); }
function n2($v): string { return number_format((float) $v, 2); }

function render(array $s, string $path): void
{
    $age = isset($s['updated_at']) ? (time() - (int) $s['updated_at']) : null;
    $rows = (int) ($s['rows'] ?? 0);
    $listTotal = (int) ($s['list_total'] ?? $rows);
    $target = (int) ($s['target'] ?? 0);
    $pct = (int) ($s['progress_pct'] ?? ($target > 0 ? round(100 * $listTotal / $target) : 0));
    $c = $s['credits'] ?? [];
    $l = $s['llm'] ?? [];
    $cost = $s['cost'] ?? [];
    $pr = $s['per_row'] ?? [];
    $cycle = $s['cycle'] ?? null;

    // Cumulative project = committed ProjectStats file + the in-progress cycle (live status).
    $statsPath = preg_replace('/\.status\.json$/', '.stats.json', $path);
    $st = is_readable($statsPath) ? (json_decode((string) file_get_contents($statsPath), true) ?: []) : [];
    $pRuns = (int) ($st['runs'] ?? 0);
    $pRows = (int) ($st['rows'] ?? 0) + $rows;
    $pCredits = (int) ($st['credits'] ?? 0) + (int) ($c['total'] ?? 0);
    $pCost = (float) ($st['cost_usd'] ?? 0) + (float) ($cost['total_usd'] ?? 0);
    $pLlmIn = (int) ($st['llm_in'] ?? 0) + (int) ($l['in'] ?? 0);
    $pLlmOut = (int) ($st['llm_out'] ?? 0) + (int) ($l['out'] ?? 0);

    echo "Harvester — {$s['job']}\n";
    echo str_repeat('─', 60) . "\n";
    echo "phase     : " . ($s['phase'] ?? '?') . ($cycle !== null ? "  (cycle {$cycle})" : '')
        . (isset($s['stop_reason']) && $s['stop_reason'] ? "  [stop: {$s['stop_reason']}]" : '') . "\n";
    echo "doing now : " . ($s['activity'] ?? '-') . "  [iter " . ($s['iteration'] ?? 0) . "]\n";
    echo "rows      : {$rows} new this cycle   |   list total {$listTotal} / {$target}   " . bar($pct) . "\n";

    echo "─ this cycle ─\n";
    echo "  credits : " . (int) ($c['total'] ?? 0) . " / " . (int) ($c['cap'] ?? 0)
        . "   " . json_encode($c['by_step'] ?? new stdClass()) . "\n";
    echo "  LLM     : " . (int) ($l['calls'] ?? 0) . " calls  ~" . (int) ($l['in'] ?? 0) . " in / ~" . (int) ($l['out'] ?? 0) . " out\n";
    echo "  cost    : " . usd($cost['total_usd'] ?? 0) . "  (ujeebu " . usd($cost['ujeebu_usd'] ?? 0) . " + llm " . usd($cost['llm_usd'] ?? 0) . ")\n";
    echo "  per row : " . n2($pr['credits'] ?? 0) . " credits/row  ~" . usd($pr['usd'] ?? 0) . "/row\n";

    echo "─ project (cumulative: {$pRuns} completed run(s) + current) ─\n";
    echo "  rows    : {$pRows}\n";
    echo "  credits : {$pCredits}   →  " . ($pRows > 0 ? n2($pCredits / $pRows) : '0') . " credits/row\n";
    echo "  cost    : ~" . usd($pCost) . "   →  ~" . ($pRows > 0 ? usd($pCost / $pRows) : '$0') . "/row\n";
    echo "  LLM     : ~{$pLlmIn} in / ~{$pLlmOut} out tokens\n";

    if (!empty($s['coverage'])) {
        $cov = [];
        foreach ($s['coverage'] as $f => $v) { $cov[] = "{$f}=" . (int) round(100 * $v) . '%'; }
        echo "coverage  : " . implode('  ', $cov) . "\n";
    }
    echo "updated   : " . ($age === null ? '?' : "{$age}s ago") . "\n";
}

do {
    if ($watch) { echo "\033[2J\033[H"; }   // clear screen
    $s = StatusWriter::read($path);
    if ($s === null) {
        echo "No status yet for '{$job}'.\n  ({$path})\n  Start a run, then re-check.\n";
    } else {
        render($s, $path);
    }
    if ($watch) { sleep(2); }
} while ($watch);
