<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Entity\RowChanges;

/**
 * What the rows one step kept are worth, measured around it: the rows saved while it ran (inserted, merged into, filled
 * from their own pages: each save takes the dataset's next row rev, RowChanges), each by the share of the request's
 * wanted columns it fills (RowValue). A row that fails the request's own checks on what it shows (a value outside a range
 * the request names: the pass end cuts it) fills the request nowhere and is worth nothing (spec 6.6 of source selection:
 * yield counts rows past the checks); so is a row the pass stored past its row target (the parked keep_accepted_rows: the
 * rest of a page read and paid for), which is no result: held, no page read for it this pass, cut at the pass end unless it
 * then ranks among the results. Rows stay what the step kept (the zero-yield rule counts them). Started before the step,
 * read after it.
 */
final class StepValue
{
    /**
     * @param list<string> $hidden
     * @param ?\Closure(\App\Lib\Harvester\Domain\DatasetRow): bool $fails
     * @param ?\Closure(\App\Lib\Harvester\Domain\DatasetRow): bool $pastTarget
     */
    private function __construct(
        private readonly ?FillStore $rows,
        private readonly ?RowChanges $saved,
        private readonly int $rev,
        private readonly array $hidden,
        private readonly ?\Closure $fails = null,
        private readonly ?\Closure $pastTarget = null,
    ) {}

    /**
     * Before a step: the search's stored rows and the row rev now.
     *
     * @param ?FillStore $rows the search's stored rows (null, or a store that says no rev: no row can be read)
     * @param list<string> $hidden the columns the person hid
     * @param ?\Closure(\App\Lib\Harvester\Domain\DatasetRow): bool $fails whether a stored row fails the request's own checks
     *        (RowNormalizer::failsRequest; null: none checked)
     * @param ?\Closure(\App\Lib\Harvester\Domain\DatasetRow): bool $pastTarget whether the pass stored a row past its row target
     *        (Campaign\PassTally::waitsPastTarget; null: none is)
     */
    public static function start(?FillStore $rows, array $hidden = [], ?\Closure $fails = null, ?\Closure $pastTarget = null): self
    {
        $saved = $rows instanceof RowChanges ? $rows : null;
        return new self($rows, $saved, $saved?->rowRev() ?? 0, $hidden, $fails, $pastTarget);
    }

    /** @var ?list<\App\Lib\Harvester\Domain\DatasetRow> the rows saved since the step started, read once */
    private ?array $since = null;

    /** @return list<\App\Lib\Harvester\Domain\DatasetRow> the rows saved since the step started ([]: none can be read) */
    public function savedRows(): array
    {
        if ($this->saved === null || $this->saved->rowRev() <= $this->rev) { return []; }
        return $this->since ??= $this->saved->savedSince($this->rev);
    }

    /**
     * After the step that kept $kept rows: their worth (the step's saved rows' fill, never more than $kept), or null when
     * no row can be read (each kept row then counts action.default_fill: StepOutcome).
     */
    public function after(int $kept): ?float
    {
        if ($kept <= 0) { return 0.0; }
        if ($this->saved === null || $this->rows === null) { return null; }
        if ($this->saved->rowRev() <= $this->rev) { return 0.0; }
        $rows = array_filter($this->savedRows(), fn(\App\Lib\Harvester\Domain\DatasetRow $r): bool
            => !($this->fails !== null && ($this->fails)($r)) && !($this->pastTarget !== null && ($this->pastTarget)($r)));
        return min((float) $kept, RowValue::of($this->rows->schema(), $this->hidden)->sum($rows));
    }
}
