<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

/**
 * What the stop rules read of a pass (StopRules), as plain answers: the scheduler's caps and halt, v1's "no read left"
 * rule, the leads and search links still open, and whether every action that may run was started. LoopPassView answers
 * from a live pass; tests answer with values.
 */
interface PassView
{
    /** Why no new round may start (the scheduler's: halted, deadline, max_iterations, max_credits), or null. */
    public function roundCap(): ?string;

    /** Why no further batch of a round under way may run (halted, deadline, max_credits), or null. */
    public function batchCap(): ?string;

    public function halted(): bool;

    public function targetMet(): bool;

    /** A cap, the deadline, the target or a halt stops reading now (the next check names which). */
    public function capReached(): bool;

    /** v1's stop when the AI budget is spent and nothing readable without it is left (it says so in the Log), or null. */
    public function noReadLeft(): ?string;

    /** Lead follow-ups that may run and were not read yet. */
    public function openLeads(): int;

    /** Search links still wait to resolve. */
    public function linksPending(): bool;

    /** Every action that may run was started at least once. */
    public function breadthDone(): bool;
}
