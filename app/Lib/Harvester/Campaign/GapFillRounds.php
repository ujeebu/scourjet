<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Entity\{FillStore, GapFiller};

/**
 * Light gap fill: the stored rows' empty fields, from their own pages, within the pass's credit
 * cap, deadline and halt (the reader stops on the LLM budget itself). The automatic fill after a
 * round may spend at most its share of the pass's credit cap in all, and read at most as many
 * pages as that round's discovery did (at least GAP_FILL_MIN_READS), so it never starves
 * discovery; a closing round once discovery is over has only the share. A fill-only pass has
 * neither limit. Fields the detail phase dropped on a host are not read there by the gap fill.
 */
final class GapFillRounds
{
    /** Pages, fields filled and rows filled this pass. */
    private int $pages = 0;
    private int $filled = 0;
    private int $rows = 0;
    /** What the automatic fill spent this pass. */
    private float $credits = 0.0;

    /** @param bool $limited false for a fill-only pass (no share, no read limit) */
    public function __construct(
        private readonly ?GapFiller $filler,
        private readonly ?FillStore $store,
        private readonly bool $limited,
        private readonly float $shareCap,
        private readonly CostMeter $meter,
        private readonly CampaignScheduler $scheduler,
        private readonly PassEvents $events,
        private readonly ?PassTally $tally = null,
    ) {}

    /**
     * One fill round over the stored rows.
     *
     * @param ?list<string> $only the fields to fill (null: every empty one)
     * @param ?int $maxReads pages it may read (null: no limit)
     * @param ?callable(string $host): list<string> $drops the fields the detail phase dropped on a host
     * @return bool true when it stopped on a limit
     */
    public function round(?array $only, ?int $maxReads = null, ?callable $drops = null): bool
    {
        if ($this->filler === null || $this->store === null) { return false; }
        $before = $this->meter->total();
        // The pass's candidates reached their bound (CampaignScheduler::fillFirst): what is left of
        // its budget fills them, no share and no read cap, the most complete rows first and each
        // from its own site first, until the row target is met.
        $first = $this->limited && $this->scheduler->filling();
        if ($this->store instanceof TallyingFillStore) { $this->store->mostCompleteFirst($first); }
        $this->filler->stopWhen(fn(): bool => $this->scheduler->fillStop()
            || ($first && $this->scheduler->targetMet())
            || ($this->limited && !$first && $this->credits + ($this->meter->total() - $before) >= $this->shareCap));
        $out = $this->filler->round($this->store, $only, $this->limited && !$first ? $maxReads : null, $drops, $first);
        $this->credits += $this->meter->total() - $before;
        // The rows in hand had their fill: those it could not try no longer hold collecting back.
        if ($first && !$out['stopped']) { $this->tally?->settleThin(); }
        $this->pages += $out['pages']; $this->filled += $out['filled']; $this->rows += $out['rows'];
        $this->events->flushNotices();
        if ($out['rows'] > 0) {
            $this->events->emit('filling gaps: ' . $out['filled'] . ' ' . ($out['filled'] === 1 ? 'field' : 'fields') . ' filled on ' . $out['rows'] . ' ' . ($out['rows'] === 1 ? 'row' : 'rows'));
        }
        // The entities' own sites said otherwise than the listings (primary_sources, parked): their values stand, said.
        if (($out['replaced'] ?? 0) > 0) {
            $n = (int) $out['replaced'];
            $this->events->notice($n . ' ' . ($n === 1 ? 'value' : 'values') . ' read on listings replaced by what the entities\' own sites say (the listings\' values are kept in each value\'s sources)');
        }
        return $out['stopped'];
    }

    /** Pages the gap fill fetched and read this pass. */
    public function pages(): int { return $this->pages; }

    /** @return array{rows:int, filled:int, pages:int} */
    public function summary(): array
    {
        return ['rows' => $this->rows, 'filled' => $this->filled, 'pages' => $this->pages];
    }
}
