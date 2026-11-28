<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * The rows a gap fill works on, as their owner keeps them. Read fresh on every round, so a
 * column added while the search runs is picked up by the next round.
 */
interface FillStore
{
    /** The dataset's schema as it stands now. */
    public function schema(): array;

    /** What the search asks for, in the user's words (the ranges it names filter rows, they never empty a value). */
    public function objective(): string;

    /** @return list<array<string,mixed>> the constraints the request states in words, as the drafter gave them (sources.constraints) */
    public function constraints(): array;

    /** @return list<DatasetRow> the stored rows the gap fill works on */
    public function rows(): array;

    /** @return list<DatasetRow> every stored row, whatever the gap fill's scope (detail reads work on these) */
    public function allRows(): array;

    /** Normaliser for the search: its phone regions, and the hosts seen acting as listings (never an own site). */
    public function normalizer(): Normalizer;

    /** What a fill attempt is recorded under (the search id): a row is tried once per field under one key. */
    public function attemptKey(): string;

    /**
     * Change a stored row: re-read under the row lock, $change (fn(DatasetRow): ?DatasetRow)
     * applied and saved. Null when the row is gone, $change returned null, or the owner halted
     * the run (then nothing is written).
     */
    public function update(string $rowId, callable $change): ?DatasetRow;
}
