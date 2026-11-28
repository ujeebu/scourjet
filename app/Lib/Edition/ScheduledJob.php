<?php
namespace App\Lib\Edition;

use App\Lib\Harvester\Service\RunService;

/**
 * A job of the edition's that the scheduler runs on each tick (bin/scourjet-scheduler.php), after its own work: billing
 * retries, ledger sweeps. Self-hosted there are none. A job that throws is said in the scheduler's output and the
 * next job still runs.
 */
interface ScheduledJob
{
    /** A short name, said in the scheduler's lines. */
    public function name(): string;

    /** One tick's work on the storage's searches ($svc); each outcome said in a line ($say: the line, and whether it is a failure). @param \Closure(string, bool): void $say */
    public function run(RunService $svc, \Closure $say): void;
}
