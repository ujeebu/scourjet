<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

/**
 * Between batches, the plan and what the run found go back to the deciding model (source-selection 6.3), which
 * returns typed changes; code applies the safe ones and says the rest as suggestions. $trigger says why it is asked:
 * a batch ended, or nothing is left to run.
 */
interface Reconsideration
{
    public const BATCH = 'batch';
    public const NOTHING_LEFT = 'nothing_left';

    /** @return int the actions it added to the frontier */
    public function between(LoopParts $p, ActionModel $m, string $trigger): int;

    /**
     * A round of the run begins (its first one too): what the person accepted since is applied now (the parked
     * reconsider_cards; nothing otherwise). @return int the actions it added to the frontier
     */
    public function beforeRound(LoopParts $p, ActionModel $m, int $round): int;

    /** @return array<string, mixed> what it did this pass, for the run's trace */
    public function trace(): array;
}
