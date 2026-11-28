<?php
namespace App\Lib\Harvester\Llm;

/**
 * A tape that answers from what live runs recorded and never reaches a model or a provider: a run's own recording replayed
 * (LlmReplay) or the battery's frozen web (Test\Eval\Battery\Replay\FrozenTape). The engine treats either as an offline
 * replay: no pause before a retry, no wait between crawl polls, no source memory written, and the crawl tool and page
 * countries on only where the recorded passes had them (states()). Nothing is kept from a replay (Corpus::active()).
 */
interface ReplayTape extends RunTape
{
    /** The states the recorded passes started from, in order (the run's own passes). @return list<array<string,mixed>> */
    public function states(): array;
}
