<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

/**
 * What one step did, measured around it: its cost (page credits plus its AI at the person's price, in credits), the
 * rows it kept (new and merged, its detail pages' fills included), what those rows are worth (value: each row the step
 * saved counted by the share of the request's wanted columns it fills, RowValue; never more than the rows), the pages it
 * read, the actions it found (a search's results, a listing's follow-up pages) and whether it was the action's first step.
 */
final class StepOutcome
{
    public readonly float $value;

    /** @param ?float $value the step's useful rows; null: none of its rows was read, each counts action.default_fill */
    public function __construct(
        public readonly float $cost,
        public readonly int $rows,
        public readonly int $pages,
        public readonly int $joined,
        public readonly bool $first,
        public readonly bool $moved,
        ?float $value = null,
    ) {
        $this->value = min((float) $rows, max(0.0, $value ?? RowValue::unread($rows)));
    }
}
