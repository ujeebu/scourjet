<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Thresholds;

/**
 * When the pass stops (spec 6.5), computed in code and said in the Log; the AI is never asked. The first that holds:
 * 1. the person or the AI cap halted the pass (the scheduler's halt);
 * 2. the row target is reached with rows that count;
 * 3. the credits, the deadline or the most rounds of a pass are spent (the scheduler's caps, checked before a batch; a
 *    round, as in v1, ends once every open action was visited in it);
 * 4. the AI budget is spent and nothing readable without it is left (v1's rule, kept);
 * 5. nothing is left that may run (no open action, no search link to resolve);
 * 6. the plateau: every action that may run was started (a family left after its empty streak runs no more), no lead
 *    waits, no search link waits, and the last action.plateau_batches batches kept no row and found nothing new.
 * The marginal value rule of spec 6.5 (leave a source that pays less than the others) is the action model's order: a
 * source that pays less waits behind those that pay more; one that pays nothing is left (R6).
 */
final class StopRules
{
    private int $dryBatches = 0;

    /** Before a new round: the scheduler's caps (halt, deadline, rounds, credits). */
    public function before(PassView $v): ?Stop
    {
        $reason = $v->roundCap();
        return $reason === null ? null : new Stop($reason, 'budget', self::capWords($reason));
    }

    /** Between two batches of one round: the same caps but the round cap (a round is not over yet). */
    public function within(PassView $v): ?Stop
    {
        $reason = $v->batchCap();
        return $reason === null ? null : new Stop($reason, 'budget', self::capWords($reason));
    }

    /** After a batch that kept $rows rows and found $joined new actions. */
    public function after(PassView $v, int $rows, int $joined): ?Stop
    {
        if ($v->halted()) { return new Stop('halted', 'halted'); }
        if ($v->targetMet()) { return new Stop('target_rows', 'target', 'Stopped: the row target is reached'); }
        if ($v->capReached()) { return null; }   // the caps: named by the next check
        if (($why = $v->noReadLeft()) !== null) { return new Stop($why, 'no_read_left'); }   // v1 says it in the Log
        // A batch waiting on search links is no dry one: their pages are still to come.
        $this->dryBatches = $rows === 0 && $joined === 0 && !$v->linksPending() ? $this->dryBatches + 1 : 0;
        if ($this->dryBatches >= max(1, (int) Thresholds::get('action.plateau_batches')) && $v->openLeads() === 0 && !$v->linksPending() && $v->breadthDone()) {
            return new Stop('unproductive_sources', 'plateau', 'Stopped: every source left to read was tried, and the last '
                . $this->dryBatches . ' rounds kept no new row and found nothing new to read');
        }
        return null;
    }

    /** Nothing may run: no open action the model would pick, no search link left to resolve. */
    public function nothingLeft(): Stop
    {
        return new Stop('no_moves', 'nothing_left', 'Stopped: nothing is left to read in this pass');
    }

    /** What the Log says for a cap (null: the app says it, as for a halt). */
    private static function capWords(string $reason): ?string
    {
        return match ($reason) {
            'max_credits' => "Stopped: this pass's credits are spent",
            'deadline' => "Stopped: this pass's time is up (the rest is kept for filling the rows in hand)",
            'max_iterations' => 'Stopped: this pass took the most rounds a pass takes',
            default => null,
        };
    }
}
