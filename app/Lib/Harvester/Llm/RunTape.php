<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\Http\HttpResponse;

/**
 * A run's whole recording, beyond its LLM answers: every search-provider answer (SearchCall) and
 * the state each pass started from. A recorder (LlmRecorder) asks the provider and keeps the
 * answer; a replay (LlmReplay) answers from the recording and never reaches the provider.
 */
interface RunTape extends LlmTape
{
    /** The search's answer: $live() asks the provider (a recorder calls it, a replay never does). @param callable(): HttpResponse $live */
    public function search(SearchCall $call, callable $live): HttpResponse;

    /**
     * A page read's answer (SearchCall::page): a recorder calls $live() and keeps the read only
     * when the saved pages will not hold it (it failed, or gave a block page: SearchCall::unsaved);
     * a replay answers such a recorded read again, in order, and leaves every other read to $live()
     * (its saved pages). @param callable(): HttpResponse $live
     */
    public function page(SearchCall $call, callable $live): HttpResponse;

    /** Keeps the state a pass starts from (host knowledge, steering profile, frontier); a replay keeps nothing. @param array<string,mixed> $state */
    public function state(array $state): void;
}
