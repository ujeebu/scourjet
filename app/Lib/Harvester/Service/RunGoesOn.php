<?php
namespace App\Lib\Harvester\Service;

/**
 * A change to a search's plan was not written: run $run of the search goes on (queued, running, or in its pass end), and
 * nothing it reads changes while it does (PlanChangeWriter, RunService::applyChange). Nothing was saved; the change can be
 * applied once that run has ended.
 */
final class RunGoesOn extends \RuntimeException
{
    public function __construct(public readonly int $run)
    {
        parent::__construct('Run ' . $run . ' goes on: its plan is not changed now');
    }
}
