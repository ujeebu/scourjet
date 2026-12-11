<?php
namespace App\Lib\Harvester\Service;

/**
 * Runs a pass's end-of-pass filters (RunService::runPassEndJob) in a process of its own: for a pass a Stop or a Pause
 * folded (the request bills, debits and folds, then returns), and for a pass whose own process died in its pass end (its
 * orphan fold). The process owns the pass's pass-end mark while it runs; one that dies is run again once it is gone.
 * dispatchFold: the fold alone of a pass whose pass end is done (RunService::foldHandedOff), handed off by a web request,
 * which never folds a pass itself (RunCoordinator::inWebRequest).
 */
interface PassEndDispatcher
{
    public function dispatch(string $runId): void;

    /** The fold's process id, or null when it could not be started. */
    public function dispatchFold(string $runId): ?int;
}
