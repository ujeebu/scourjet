<?php

declare(strict_types=1);

namespace App\Lib\Harvester\Read;

/**
 * A page read where every path failed, with what the read said on its way (its notices: a retry after a pause, a read
 * again with a wait), so the run's events show what was tried even when nothing came of it (Discoverer). Thrown by the
 * page reader with the parked read_retries on; a RuntimeException as every failed read is.
 */
final class ReadFailed extends \RuntimeException
{
    /** @param list<string> $notices */
    public function __construct(string $message, public readonly array $notices = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
