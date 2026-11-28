<?php
namespace App\Lib\Harvester\Service;

/**
 * Start over was refused before anything was deleted: a pass is running or the search is being
 * planned (`running`), or the search has no approved plan to run again (`no_plan`).
 */
final class StartOverRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Start over refused: ' . $reason);
    }
}
