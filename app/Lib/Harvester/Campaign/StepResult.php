<?php
namespace App\Lib\Harvester\Campaign;

/**
 * What one step of a pass did, as the next decisions need it: the pages it read (listing and
 * detail pages: the round's page count, which the gap fill's read limit and the no-moves stop go
 * by) and the cursors it added to the frontier (a round with nothing left to read goes on when
 * resolved search links joined). The rows and credits a step added are kept where they are
 * counted once: the pass's tally, the meter and the cursor's own yield.
 */
final class StepResult
{
    public function __construct(
        public readonly int $pages = 0,
        public readonly int $joined = 0,
    ) {}

    /** A step that read nothing. */
    public static function none(): self
    {
        return new self();
    }
}
