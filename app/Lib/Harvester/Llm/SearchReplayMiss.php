<?php
namespace App\Lib\Harvester\Llm;

/**
 * A replayed run asked the search provider something its recording does not hold (another query,
 * type, page or parameters, or a run recorded before searches were). The search fails: a replay
 * never answers a search from a stand-in. Counted per endpoint (LlmReplay::stats()['search']),
 * with the refused calls.
 */
final class SearchReplayMiss extends \RuntimeException
{
}
