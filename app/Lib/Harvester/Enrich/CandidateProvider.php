<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;

/**
 * What a targeted read (TargetedReader) reads for each row, and what counts as tried: the rows
 * it works on, the fields each is read for, the pages in turn (a page may follow from one read
 * before it), and the attempt to record. Reading, value checks, merging, the attempt record's
 * bookkeeping and the spend are the reader's.
 */
interface CandidateProvider
{
    /** The tag the attempts and the merged values carry (AttemptRecord::FILL / DETAIL). */
    public function via(): string;

    /** @return list<DatasetRow> the rows to work on */
    public function rows(FillStore $store): array;

    /** @return list<string> the fields $row is read for ([] skips it) */
    public function wanted(DatasetRow $row, ReadContext $ctx): array;

    /** The next page to read for the target, or null when it is done. */
    public function next(ReadTarget $t): ?Candidate;

    /**
     * A page was asked for: `attempted` (a read was made), `read` (it gave a page), `values`
     * (its values for the candidate's fields), `links`.
     *
     * @param array<string,mixed> $page
     */
    public function onPage(ReadTarget $t, Candidate $c, array $page): void;

    /**
     * What to record for the row, or null to leave it unwritten: the fields a page was read for
     * and those whose read failed, whether the row counts as read, the fields that read was for
     * (per-field yield), and optionally (`also`) fields read under another via as well
     * (via => fields: the gap fill's read of the detail page is a detail read too).
     *
     * @return array{read: list<string>, failed: list<string>, counted: bool, for: list<string>, also?: array<string, list<string>>}|null
     */
    public function outcome(ReadTarget $t): ?array;
}
