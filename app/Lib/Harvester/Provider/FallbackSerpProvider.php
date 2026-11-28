<?php
namespace App\Lib\Harvester\Provider;

/**
 * A role's web search: its providers asked in order, the next one when one fails (Settings\Routing: Web search). A search of
 * a type a provider does not serve (SearchTypes: Serper has no jobs search) is never sent to it; a type none of them
 * serves is refused, plainly, before anything is sent (the planner is not offered it either: Engine\Plan\Arsenal). A refused
 * key leaves that provider out for the rest of the pass, a request its provider calls invalid is final, a time-out is asked
 * of the next one (said in the run's log: the first may have charged it too). One at a time, never raced.
 */
final class FallbackSerpProvider implements DeferredSerpProvider
{
    /** @var array<int, true> the chain members whose key was refused in this pass, by object id */
    private array $refused = [];

    /** @param list<SerpProvider> $chain ordered by priority */
    public function __construct(private readonly array $chain) {}

    /**
     * The chain's members that serve the search type $opts ask (search when none), in order; refused when none does.
     * @param array<string, mixed> $opts @return list<SerpProvider>
     */
    private function serving(array $opts): array
    {
        $type = strtolower((string) ($opts['search_type'] ?? 'search')) ?: 'search';
        $out = array_values(array_filter($this->chain, fn(SerpProvider $p): bool => !isset($this->refused[spl_object_id($p)])
            && (!$p instanceof SearchTypes || in_array($type, $p->searchTypes(), true))));
        if ($out === [] && $this->chain !== []) {
            throw new ProviderError(ProviderError::INVALID, 'No search provider of this install serves ' . $type . ' searches.');
        }
        return $out;
    }

    /** Whether a member's failure ends the search (true) or the next member is asked; a refused key leaves the member out. */
    private function final(SerpProvider $p, \Throwable $e, bool $more): bool
    {
        $kind = ProviderError::kindOf($e);
        if ($kind === ProviderError::AUTH) {
            $this->refused[spl_object_id($p)] = true;
            ProviderNotices::add('A search provider refused its key, so it is not asked again in this run: ' . mb_substr($e->getMessage(), 0, 160));
        }
        if ($kind === ProviderError::TIMEOUT && $more) {
            ProviderNotices::add('A search timed out and was sent to the next search provider; the first may have charged it too.');
        }
        return $kind === ProviderError::INVALID || $e instanceof \App\Lib\Harvester\Money\SpendRefused;
    }

    /** The chain's first member that is an answer engine (null: none). */
    public function answerEngine(): ?AnswerEngine
    {
        foreach ($this->chain as $p) {
            if ($p instanceof AnswerEngine) { return $p; }
        }
        return null;
    }

    public function search(string $query, array $opts = []): array
    {
        $last = null;
        $chain = $this->serving($opts);
        foreach ($chain as $i => $p) {
            try { return $p->search($query, $opts); }
            catch (\Throwable $e) {
                $last = $e;
                if ($this->final($p, $e, isset($chain[$i + 1]))) { throw $e; }
            }
        }
        throw $last ?? new \RuntimeException('no serp providers configured');
    }

    /** The first provider that answers; a pending answer remembers which one it was. */
    public function searchDeferred(string $query, array $opts = []): array
    {
        $last = null;
        $serving = $this->serving($opts);
        foreach ($this->chain as $i => $p) {
            if (!in_array($p, $serving, true)) { continue; }
            try {
                if (!$p instanceof DeferredSerpProvider) {
                    return ['links' => $p->search($query, $opts), 'pending' => null];
                }
                $r = $p->searchDeferred($query, $opts);
                return ['links' => $r['links'], 'pending' => $r['pending'] === null ? null : ['provider' => $i, 'answer' => $r['pending']]];
            } catch (\Throwable $e) {
                $last = $e;
                if ($this->final($p, $e, $p !== end($serving))) { throw $e; }
            }
        }
        throw $last ?? new \RuntimeException('no serp providers configured');
    }

    public function resolveDeferred(array $pending): array
    {
        $i = (int) ($pending['provider'] ?? -1);
        $p = $this->chain[$i] ?? null;
        if (!$p instanceof DeferredSerpProvider || !is_array($pending['answer'] ?? null)) {
            return ['links' => [], 'pending' => null, 'retry_after' => 0, 'unresolved' => 0];
        }
        try {
            $r = $p->resolveDeferred($pending['answer']);
        } catch (\Throwable $e) {
            return ['links' => [], 'pending' => $pending, 'retry_after' => 30, 'unresolved' => 0];
        }
        $r['pending'] = $r['pending'] === null ? null : ['provider' => $i, 'answer' => $r['pending']];
        return $r;
    }
}
