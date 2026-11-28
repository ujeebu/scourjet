<?php
namespace App\Lib\Harvester\Service;

/**
 * Runs a pass's end-of-pass filters (RunService::runPassEndJob) in a process of its own: for a pass a Stop or a Pause
 * folded (the request bills, debits and folds, then returns), and for a pass whose own process died in its pass end (its
 * orphan fold). The process owns the pass's pass-end mark while it runs; one that dies is run again once it is gone.
 */
interface PassEndDispatcher
{
    public function dispatch(string $runId): void;
}
