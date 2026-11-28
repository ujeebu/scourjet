<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Parked;

/**
 * A round's share of new searches from the pass's approved budget (parked budgeted_frontier): as many of the searches not
 * run yet as the credits left for discovery cover, at what a search with the pages it led to costs, and at least one. The
 * frontier picks them in its own order, the plan's (with typed_searches_first's turns), so the searches the budget covers
 * are the plan's first ones.
 *
 * Waiting: the frontier's open root searches (a query with no parent, not a lead's follow-up) not run yet that the pass may
 * read. Cost per search: a root search run whose listings were read (none of the pages it found waits unread), plus every
 * cursor under it through its parent (the listings it found, their detail pages, the leads they led to), averaged over
 * those once MIN_MEASURED were, else PRIOR_CREDITS. A search whose pages wait is not measured yet: its own few credits
 * alone would make every search look cheap and the next round start more searches than the budget can read. A frontier
 * carried over from an earlier search (Find more) counts only the searches not run yet and is measured by those run.
 *
 * The share is worked out on a round's first ask and kept for that round. The first round that leaves searches uncovered
 * says so in the Log, once a pass. The pass then ends on its existing limits (the credit cap, the lead reserve, the
 * deadline, the plateau), each of which the Log already states. Nothing in it reads what a search is about: the budget,
 * the measured cost and the plan's order only.
 */
final class BudgetedSearchShare implements SearchShare
{
    /**
     * Credits a search with the pages it led to costs before any is measured: the mean of the frozen 3,000-credit searches
     * of release 63 (27 to 101).
     */
    public const PRIOR_CREDITS = 60.0;

    /** Searches run with their listings read before their mean replaces the prior. */
    public const MIN_MEASURED = 3;

    /** The round the share was worked out for (null: none yet). */
    private ?int $round = null;
    private int $share = 1;
    /** The uncovered searches were said this pass. */
    private bool $said = false;

    /** @param ?\Closure(string): void $notice what the Log is told, once a pass, when the budget leaves searches uncovered */
    public function __construct(private readonly ?\Closure $notice = null) {}

    /** The share while budgeted_frontier is on, else null (the round starts engine.queries_per_round new searches). */
    public static function parked(?\Closure $notice = null): ?self
    {
        return Parked::on('budgeted_frontier') ? new self($notice) : null;
    }

    public function perRound(Frontier $frontier, callable $eligible, ?float $creditsLeft, int $round): int
    {
        if ($round === $this->round) { return $this->share; }
        $c = self::covered($frontier, $eligible, $creditsLeft);
        $this->round = $round;
        $this->share = max(1, $c['covered']);
        if (!$this->said && $c['covered'] < $c['waiting']) {
            $this->said = true;
            if ($this->notice !== null) { ($this->notice)(self::sentence($c)); }
        }
        return $this->share;
    }

    /**
     * The searches waiting, how many of them the credits left cover (every one with no cap, or when a search costs
     * nothing), and the cost per search it went by.
     *
     * @param callable(Cursor): bool $eligible
     * @return array{waiting: int, covered: int, per_search: float}
     */
    public static function covered(Frontier $f, callable $eligible, ?float $creditsLeft): array
    {
        $waiting = 0;
        foreach ($f->all() as $c) {
            if (self::isRootSearch($c) && $c->isOpen() && !$c->started() && $eligible($c)) { $waiting++; }
        }
        $per = self::perSearch($f);
        $covered = $creditsLeft === null || $per <= 0.0 ? $waiting : (int) min((float) $waiting, floor(max(0.0, $creditsLeft) / $per));
        return ['waiting' => $waiting, 'covered' => $covered, 'per_search' => $per];
    }

    /**
     * What a search with the pages it led to costs: the mean over the root searches run whose listings were read, once
     * MIN_MEASURED were, else PRIOR_CREDITS.
     */
    public static function perSearch(Frontier $f): float
    {
        $byId = [];
        foreach ($f->all() as $c) { $byId[$c->id()] = $c; }
        $spent = [];   // root search run => its credits and those of every cursor under it
        foreach ($byId as $id => $c) {
            if (self::isRootSearch($c) && $c->started()) { $spent[$id] = 0.0; }
        }
        // A search with a page it found still to read (an open listing not read yet) is not measured: its cost is not known yet.
        foreach ($byId as $c) {
            if ($c->parent !== null && isset($spent[$c->parent]) && !$c->isQuery() && !$c->isLeadFollowUp() && $c->isOpen() && !$c->started()) {
                unset($spent[$c->parent]);
            }
        }
        if (count($spent) < self::MIN_MEASURED) { return self::PRIOR_CREDITS; }
        foreach ($byId as $c) {
            $root = self::rootOf($c, $byId);
            if ($root !== null && isset($spent[$root])) { $spent[$root] += $c->credits; }
        }
        return array_sum($spent) / count($spent);
    }

    /** A search of its own: a query no other cursor led to, and no lead's follow-up. */
    private static function isRootSearch(Cursor $c): bool
    {
        return $c->isQuery() && $c->parent === null && !$c->isLeadFollowUp();
    }

    /**
     * The id of the cursor $c's parents lead up to (itself when it has none); null when a parent left the frontier.
     *
     * @param array<string, Cursor> $byId
     */
    private static function rootOf(Cursor $c, array $byId): ?string
    {
        $seen = [];
        while ($c->parent !== null) {
            if (isset($seen[$c->parent]) || !isset($byId[$c->parent])) { return null; }
            $seen[$c->parent] = true;
            $c = $byId[$c->parent];
        }
        return $c->id();
    }

    /** @param array{waiting: int, covered: int, per_search: float} $c */
    private static function sentence(array $c): string
    {
        $per = (int) round($c['per_search']);
        if ($c['covered'] === 0) {
            return sprintf("The budget left covers none of the plan's %s not run yet, at about %d credits a search with the pages it finds. One runs a round, in the plan's order, while the budget lasts.",
                $c['waiting'] === 1 ? 'one search' : $c['waiting'] . ' searches', $per);
        }
        return sprintf("The budget left covers %d of the plan's %d searches not run yet, at about %d credits each with the pages they find. %s first, in the plan's order, and the others only while the budget lasts.",
            $c['covered'], $c['waiting'], $per, $c['covered'] === 1 ? 'It runs' : 'They run');
    }
}
