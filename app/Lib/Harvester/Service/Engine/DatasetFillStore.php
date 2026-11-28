<?php
namespace App\Lib\Harvester\Service\Engine;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Service\{DatasetRecords, Rows};

/**
 * A pass's gap fill over the dataset's stored rows. The schema and the rows are read fresh each
 * round (a column added while the search runs joins the next round). Rows change through
 * Rows::updateRow (re-read under the row lock, next row rev), so the workbook stream sends
 * them as row updates and a concurrent user mark is never undone. Once the run is halted
 * nothing is written. With the evidence gate ($evidence, the parked evidence_gate), a value the
 * fill read is stored only where the page it cites (or another of the row's) shows it.
 */
final class DatasetFillStore implements FillStore, \App\Lib\Harvester\Entity\EveryRow, \App\Lib\Harvester\Entity\RowChanges
{
    /**
     * @param callable():list<string> $listingHosts hosts seen acting as listings in this search
     * @param callable():bool $halted the run's owner halted it
     * @param callable(DatasetRow $before, DatasetRow $after):void $saved told of every row the fill changed
     * @param ?callable(DatasetRow):bool $scope the rows this fill may work on (null: every row).
     *        A pass's automatic fill takes only the rows its search inserted or merged into; a
     *        fill-only pass (Fill now) takes them all.
     * @param ?callable(DatasetRow $before, DatasetRow $after): DatasetRow $evidence the evidence gate on the fill's change
     *        (Pass\PassRowWriter::gatedUpdate): the change less the values no page read for the row shows (null: none)
     */
    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Rows $rowStore,
        private readonly string $datasetId,
        private readonly string $attemptKey,
        private readonly mixed $listingHosts,
        private readonly mixed $halted,
        private readonly mixed $saved,
        private readonly mixed $scope = null,
        private readonly mixed $evidence = null,
    ) {}

    public function schema(): array
    {
        return $this->records->get($this->datasetId)->schema;
    }

    public function objective(): string
    {
        return $this->records->get($this->datasetId)->objective;
    }

    public function constraints(): array
    {
        return array_values(array_filter((array) ($this->records->get($this->datasetId)->sources['constraints'] ?? []), 'is_array'));
    }

    public function rows(): array
    {
        // A row held back over the search's row limit is filled too: it comes back once it ranks among the results (RelevanceCuts::applyRowLimit);
        // not one stored past the row target (keep_accepted_rows), which waits unfilled until it is a result.
        $rows = array_values(array_filter($this->rowStore->rows($this->datasetId, ['includeCut' => true]),
            static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'
                || (\App\Lib\Harvester\Service\RelevanceCuts::waitsForFill($r) && !\App\Lib\Harvester\Service\RelevanceCuts::waitsUnfilled($r))));
        return $this->scope === null ? $rows : array_values(array_filter($rows, $this->scope));
    }

    public function allRows(): array
    {
        return $this->rowStore->rows($this->datasetId);
    }

    public function everyRow(): array
    {
        return $this->rowStore->rows($this->datasetId, ['includeCut' => true]);
    }

    public function rowRev(): int
    {
        return $this->rowStore->rowRev($this->datasetId);
    }

    public function savedSince(int $rev): array
    {
        return array_values(array_filter($this->rowStore->rows($this->datasetId), static fn(DatasetRow $r): bool => $r->rev > $rev));
    }

    public function normalizer(): Normalizer
    {
        return Normalizer::forLocation($this->records->get($this->datasetId)->sources['serp_location'] ?? null, ($this->listingHosts)());
    }

    public function attemptKey(): string
    {
        return $this->attemptKey;
    }

    public function update(string $rowId, callable $change): ?DatasetRow
    {
        if (($this->halted)()) {
            return null;
        }
        $before = null;
        $evidence = $this->evidence;
        $row = $this->rowStore->updateRow($this->datasetId, $rowId, static function (DatasetRow $fresh) use ($change, &$before, $evidence): ?DatasetRow {
            $before = $fresh;
            $after = $change($fresh);
            return $after !== null && $evidence !== null ? $evidence($fresh, $after) : $after;
        });
        if ($row !== null && $before !== null) {
            ($this->saved)($before, $row);
        }
        return $row;
    }
}
