<?php
/**
 * Child process of WorkerOutOfMemoryTest: a run worker that runs out of memory while it works on
 * a page. Guarded as bin/scourjet-run.php guards its worker; the recorder it starts is the real
 * worker script (--record-failure).
 *
 *   php -d memory_limit=64M oom_worker.php <autoload> <runId> <storageDir> <worker script> <page url>
 */
require $argv[1];

use App\Lib\Harvester\Read\PageInProgress;
use App\Lib\Harvester\Service\WorkerFailure;

[, , $runId, $storageDir, $bin, $url] = $argv;
WorkerFailure::guard($runId, $storageDir, $bin);
PageInProgress::step($url);
$hold = [];
while (true) { $hold[] = str_repeat('x', 1 << 20); }
