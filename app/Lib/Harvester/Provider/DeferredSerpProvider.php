<?php
namespace App\Lib\Harvester\Provider;

/**
 * A SERP provider whose web results can carry redirect links that only resolve some seconds
 * after the search. Waiting for them inside the search holds every query that long, so the
 * search answers at once with the results whose links are real, plus a pending answer that is
 * resolved later — after other work, when resolving it is quick.
 */
interface DeferredSerpProvider extends SerpProvider
{
    /**
     * Search without waiting for redirect links to resolve.
     *
     * @param array<string,scalar> $opts as for search()
     * @return array{links: list<array<string,mixed>>, pending: ?array<string,mixed>} the results
     *         usable now (redirect links left out), and the answer to resolve later (null: none)
     */
    public function searchDeferred(string $query, array $opts = []): array;

    /**
     * Resolve a pending answer's redirect links. `links` are the results with a real link now;
     * when some links are still unresolved (the provider asked to wait, was busy, or the call
     * failed) `pending` is the answer to try again after `retry_after` seconds and `unresolved`
     * how many links it still holds back.
     *
     * @param array<string,mixed> $pending
     * @return array{links: list<array<string,mixed>>, pending: ?array<string,mixed>, retry_after: int, unresolved: int}
     */
    public function resolveDeferred(array $pending): array;
}
