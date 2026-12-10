<?php
namespace App\Lib\Harvester\Service;

/**
 * Start over was refused before anything was deleted: a pass is running or the search is being
 * planned (`running`), the search has no approved plan to run again (`no_plan`), or the copy of
 * what it deletes could not be kept (`no_copy`: a wrong click must stay recoverable, so no copy,
 * no wipe).
 */
final class StartOverRefused extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Start over refused: ' . $reason);
    }

    /** The error code the workbook says it with (DatasetErrors). */
    public function code(): string
    {
        return match ($this->reason) {
            'running' => 'start_over_running',
            'no_copy' => 'start_over_copy',
            default => 'start_over_plan',
        };
    }
}
