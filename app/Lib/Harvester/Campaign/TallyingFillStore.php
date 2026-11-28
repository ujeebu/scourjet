<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{FillStore, Normalizer};

/**
 * A pass's fill store that tells its tally of every row a fill or a detail read saved
 * (PassTally::saved): a thin row of the pass counts toward the row target once its wanted columns
 * were tried. In fill-first mode (the pass's candidates reached their bound) its rows come the most
 * complete first: the rows closest to what was asked are filled before the others.
 */
final class TallyingFillStore implements FillStore, \App\Lib\Harvester\Entity\EveryRow, \App\Lib\Harvester\Entity\RowChanges
{
    private bool $mostCompleteFirst = false;

    public function __construct(private readonly FillStore $inner, private readonly PassTally $tally) {}

    /** The rows the most complete first (most wanted columns filled; ties keep the store's order). */
    public function mostCompleteFirst(bool $on): void
    {
        $this->mostCompleteFirst = $on;
    }

    public function schema(): array { return $this->inner->schema(); }

    public function objective(): string { return $this->inner->objective(); }
    public function constraints(): array { return $this->inner->constraints(); }

    /** The rows the gap fill works on, less those the pass stored past its row target (PassTally::waitsPastTarget): a later pass fills them. */
    public function rows(): array
    {
        $rows = array_values(array_filter($this->inner->rows(), fn(DatasetRow $r): bool => !$this->tally->waitsPastTarget($r)));
        if (!$this->mostCompleteFirst) { return $rows; }
        $wanted = \App\Lib\Harvester\Service\KeptRows::wanted($this->schema());
        $filled = static function (DatasetRow $r) use ($wanted): int {
            $n = 0;
            foreach ($wanted as $f) { $v = $r->fields[$f] ?? null; if ($v !== null && $v !== '' && $v !== []) { $n++; } }
            return $n;
        };
        $order = [];
        foreach ($rows as $i => $r) { $order[] = [-$filled($r), $i, $r]; }
        usort($order, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_column($order, 2);
    }

    public function allRows(): array { return $this->inner->allRows(); }

    public function everyRow(): array { return $this->inner instanceof \App\Lib\Harvester\Entity\EveryRow ? $this->inner->everyRow() : $this->inner->allRows(); }

    /** The inner store's row rev (0 when it keeps none: then no row is ever saved since). */
    public function rowRev(): int { return $this->inner instanceof \App\Lib\Harvester\Entity\RowChanges ? $this->inner->rowRev() : 0; }

    public function savedSince(int $rev): array { return $this->inner instanceof \App\Lib\Harvester\Entity\RowChanges ? $this->inner->savedSince($rev) : []; }

    public function normalizer(): Normalizer { return $this->inner->normalizer(); }

    public function attemptKey(): string { return $this->inner->attemptKey(); }

    public function update(string $rowId, callable $change): ?DatasetRow
    {
        $row = $this->inner->update($rowId, $change);
        if ($row !== null) { $this->tally->saved($row, $this->schema()); }
        return $row;
    }
}
