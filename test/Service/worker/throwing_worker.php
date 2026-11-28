<?php
/**
 * Child process of WorkerCrashTest: a run worker that dies of an exception nothing catches while
 * it works on a page. Guarded as bin/scourjet-run.php guards its worker; the recorder it starts
 * is the real worker script (--record-failure).
 *
 *   php throwing_worker.php <autoload> <runId> <storageDir> <worker script> <page url>
 */
require $argv[1];

use App\Lib\Harvester\Read\PageInProgress;
use App\Lib\Harvester\Service\WorkerFailure;

[, , $runId, $storageDir, $bin, $url] = $argv;
WorkerFailure::guard($runId, $storageDir, $bin);
PageInProgress::step($url);
throw new \LogicException('Call to a method of a class from another commit');
