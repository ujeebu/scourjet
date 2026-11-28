<?php
namespace App\Lib\Harvester\Llm;

/**
 * Where a pass's time-bound decisions (CampaignScheduler: the lead reserve's mark, the discovery
 * deadline, the deadline) are kept with its recording, so an offline replay makes them where the
 * run made them. A replay takes no time: on the wall clock it never reaches a mark the run passed
 * (its detail reads, which stop at the discovery deadline, read pages the run never read, and the
 * pass's self-check is asked about another pass).
 *
 * A recorder (LlmRecorder) notes, for each mark the first time the pass's clock passes it, how
 * many calls (LLM and search) the pass had made and how many times the mark had been asked since
 * the last of them. A replay (LlmReplay) answers that the mark is passed at that same point: when
 * it has served as many of the pass's recorded calls and been asked as often since. A pass
 * recorded before marks were kept is read on the clock, as before.
 */
interface TimeMarks
{
    /** Marks a pass's time-bound decisions are taken on. */
    public const LEAD_RESERVE = 'lead_reserve';
    public const DISCOVERY_OVER = 'discovery_over';
    public const OUT_OF_TIME = 'out_of_time';

    /**
     * Whether the pass has passed $mark: $onClock is what its clock says (a recorder notes the
     * first true and returns it; a replay answers from the recording, or $onClock when the pass
     * was recorded without marks).
     */
    public function passed(string $mark, bool $onClock): bool;
}
