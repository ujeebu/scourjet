<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Harvester\Domain\Dataset;

/**
 * What past runs learned about sources and tools (source-selection 6.4 and 8: past runs feed in), keyed by the kind
 * of row, the place and the language, then by family of actions (a search type in a language, a site's own search, a
 * host's pages). Read by the plan (its prompt) and by the action model (its priors); written at each v2 pass end.
 * Scoped per workspace on hosted, install-wide on self-hosted (KnowledgeScope's rule).
 */
interface SourceMemory
{
    /**
     * Family key => kept rows, cost and, when known, the rows' value (each by the share of the wanted columns it fills,
     * Engine\Run\RowValue; unknown: each row at action.default_fill) and the weight of the figure as evidence (a share of a
     * prior's weight; unknown: whole), for this search's kind.
     *
     * @return array<string, array{rows: float, cost: float, value?: float, weight?: float}>
     */
    public function familyPriors(Dataset $d): array;

    /** @return list<string> plain lines for the deciding model: what paid for this kind of row, and what was left */
    public function lines(Dataset $d, int $max = 12): array;

    /** @param array<string, mixed> $trace a v2 pass's trace (Engine\Run\ActionLoop::trace) */
    public function record(Dataset $d, array $trace): void;
}
