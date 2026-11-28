<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\Frontier\{Cursor, Frontier};

/**
 * How many new searches a round of a pass may start (Frontier::nextStep's $queriesPerRound), asked by the stepper before
 * each step. Without one, a round starts engine.queries_per_round of them. The seam a later action model replaces: it sees
 * the frontier, what the pass may read, the credits left for discovery and the round, and answers a count, never which
 * searches (the frontier picks them in its own order).
 */
interface SearchShare
{
    /**
     * @param callable(Cursor): bool $eligible whether the pass may read a cursor now
     * @param ?float $creditsLeft credits left for discovery (CampaignScheduler::discoveryCreditsLeft), null: no cap
     * @param int $round the pass's round (CampaignScheduler::round)
     * @return int at least 1
     */
    public function perRound(Frontier $frontier, callable $eligible, ?float $creditsLeft, int $round): int;
}
