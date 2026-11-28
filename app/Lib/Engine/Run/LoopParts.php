<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Harvester\Campaign\{CampaignScheduler, CampaignStepper, DetailReads, GapFillRounds, PassEvents, PassTally};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Frontier\Frontier;

/**
 * v1's pass, as the action loop drives it: the frontier of actions, the stepper that runs one (discovery's page reads
 * and extraction, the page pipeline and its checks, the step's detail reads), the scheduler's caps (credits, the
 * deadline, the halt, the lead reserve), the pass's tally and events, the gap fill, the meters and the search's stored
 * rows (what a step's rows are worth is read from them). The callbacks are the orchestrator's: what a pass does after a
 * round (its iteration record), and v1's "no read left" stop.
 */
final class LoopParts
{
    /**
     * @param \Closure(): float $aiUsd the pass's AI spend so far, in dollars
     * @param \Closure(int): array<string, mixed> $afterBatch records a batch as v1 records a round (its stats)
     * @param \Closure(): ?string $noReadLeft v1's stop when the AI budget is spent and nothing readable is left
     * @param ?FillStore $rows the search's stored rows (null: none, each kept row counts action.default_fill)
     * @param ?\Closure(\App\Lib\Harvester\Domain\DatasetRow): bool $fails whether a stored row fails the request's own checks on what
     *        it shows (RowNormalizer::failsRequest: such a row is worth nothing to its source; null: none checked)
     * @param ?\App\Lib\Engine\Fill\ColumnFill $columns the column fill after each batch (the parked column_fill; null: off)
     */
    public function __construct(
        public readonly Frontier $frontier,
        public readonly CampaignStepper $stepper,
        public readonly CampaignScheduler $scheduler,
        public readonly PassTally $tally,
        public readonly PassEvents $events,
        public readonly GapFillRounds $fill,
        public readonly DetailReads $details,
        public readonly CostMeter $meter,
        public readonly \Closure $aiUsd,
        public readonly \Closure $afterBatch,
        public readonly \Closure $noReadLeft,
        public readonly ?FillStore $rows = null,
        public readonly ?\Closure $fails = null,
        public readonly ?\App\Lib\Engine\Fill\ColumnFill $columns = null,
    ) {}
}
