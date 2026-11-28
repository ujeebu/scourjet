<?php
namespace App\Test\Support;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\Normalizer;

/** Rows kept in memory for GapFiller tests. */
final class ArrayFillStore implements FillStore
{
    /** @var array<string, DatasetRow> */
    public array $rows = [];

    /** @param list<DatasetRow> $rows */
    public function __construct(public array $schema, array $rows, public string $key = 'search-1', public array $listingHosts = [], public string $objective = '', public array $constraints = [])
    {
        foreach ($rows as $r) {
            $this->rows[$r->id] = $r;
        }
    }

    public function schema(): array { return $this->schema; }

    public function objective(): string { return $this->objective; }

    public function constraints(): array { return $this->constraints; }

    public function rows(): array { return array_values($this->rows); }

    public function allRows(): array { return array_values($this->rows); }

    public function normalizer(): Normalizer { return new Normalizer([], $this->listingHosts, false); }

    public function attemptKey(): string { return $this->key; }

    public function update(string $rowId, callable $change): ?DatasetRow
    {
        if (!isset($this->rows[$rowId])) {
            return null;
        }
        $next = $change($this->rows[$rowId]);
        if ($next !== null) {
            $this->rows[$rowId] = $next;
        }
        return $next;
    }
}
