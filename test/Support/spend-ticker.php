<?php
/**
 * A pass going on, for a browser test with its page open: appends $count events to run $runId, one every $everyMs
 * milliseconds, each of 5 credits, its running totals going on from the run's last event (credits_total by 5,
 * llm_usd by $0.01), and their cost lines, as a pass's worker writes them (Pass\PassEventLog).
 *
 *   php test/Support/spend-ticker.php <storage> <runId> <count> <everyMs>
 */
[$_, $storage, $runId, $count, $everyMs] = $argv + [null, '', '', '3', '700'];
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Lib\Harvester\Domain\RunStage;
use App\Lib\Harvester\Repository\File\{FileCostRepository, FileRunEventRepository, FileRunRepository};
use App\Lib\Harvester\Service\Pass\PassEventLog;

$runs = new FileRunRepository($storage . '/runs');
$run = $runs->find($runId);
if ($run === null) { fwrite(STDERR, "no run $runId\n"); exit(2); }
$events = new FileRunEventRepository($storage . '/events');
$credits = 0.0;
$ai = 0.0;
foreach ($events->forRun($runId) as $e) {
    $credits = max($credits, (float) ($e->metrics['credits_total'] ?? 0.0));
    $ai = max($ai, (float) ($e->metrics['llm_usd'] ?? 0.0));
}
$pass = new PassEventLog($run, $runs, $events, null, new FileCostRepository($storage . '/cost'));
for ($n = 1; $n <= (int) $count; $n++) {
    usleep(max(0, (int) $everyMs) * 1000);
    $credits += 5.0;
    $ai = round($ai + 0.01, 4);
    $pass->record(RunStage::Discover, 'progress', 'Reading clinics.example page ' . (int) ($credits / 5) . ': 1 new', 5.0, ['credits_total' => $credits, 'llm_usd' => $ai]);
}
