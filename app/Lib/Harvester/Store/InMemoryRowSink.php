<?php
namespace App\Lib\Harvester\Store;

use App\Lib\Harvester\Row;

final class InMemoryRowSink implements RowSink
{
    /** @var array<string,Row> keyed by dedupKey */ public array $rows = [];
    /** @var array<string,bool> */ private array $excluded = [];
    /** @var array<string,int> */ private array $runOf = [];

    public function upsert(Row $row, ?int $runId): string
    {
        if (isset($this->excluded[$row->dedupKey])) {
            return 'excluded';
        }
        if ($row->status === 'excluded') {
            $this->excluded[$row->dedupKey] = true;
            return 'excluded';
        }
        if (isset($this->rows[$row->dedupKey])) {
            return 'duplicate';
        }
        $this->rows[$row->dedupKey] = $row;
        $this->runOf[$row->dedupKey] = (int) $runId;
        return 'inserted';
    }

    public function isExcluded(string $dedupKey): bool
    {
        return isset($this->excluded[$dedupKey]);
    }

    public function exists(string $dedupKey): bool
    {
        return isset($this->rows[$dedupKey]);
    }

    public function countForRun(int $runId): int
    {
        return count(array_filter($this->runOf, static fn($r) => $r === $runId));
    }
}
