<?php
namespace App\Lib\Harvester\Service\Engine;

use App\Lib\Harvester\Row;
use App\Lib\Harvester\Store\RowSink;

final class CallbackRowSink implements RowSink
{
    /** Provenance flag on a duplicate handed to onRow: merge it or drop it, never insert it. */
    public const SIGHTING = 'sighting';

    public function __construct(
        private readonly RowSink $inner,
        private readonly mixed $onRow,
    ) {}

    public function upsert(Row $row, ?int $runId): string
    {
        $result = $this->inner->upsert($row, $runId);
        if ($result === 'inserted') {
            // The owner may merge the row into one it already stores (it changed that row), or
            // drop it: then it is no new row, and the engine must not count it as one.
            $outcome = ($this->onRow)($row->data, $row->provenance);
            if ($outcome === 'merged' || $outcome === 'halted') {
                return $outcome;   // halted: the owner stopped the run; the engine stops too
            }
            if ($outcome === 'dropped') {
                return 'duplicate';
            }
        } elseif ($result === 'duplicate') {
            // Another sighting of an entity already handed over: onRow may only merge it into
            // that entity's row, never insert it.
            $outcome = ($this->onRow)($row->data, [self::SIGHTING => true] + $row->provenance);
            if ($outcome === 'merged' || $outcome === 'halted') {
                return $outcome;
            }
        }
        return $result;
    }

    public function isExcluded(string $dedupKey): bool
    {
        return $this->inner->isExcluded($dedupKey);
    }

    public function exists(string $dedupKey): bool
    {
        return $this->inner->exists($dedupKey);
    }

    public function countForRun(int $runId): int
    {
        return $this->inner->countForRun($runId);
    }
}
