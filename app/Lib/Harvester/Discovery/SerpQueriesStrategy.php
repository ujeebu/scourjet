<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\Language\LanguageGuess;

final class SerpQueriesStrategy implements DiscoveryStrategy
{
    /**
     * @param ?WebBeside $beside the pass's web searches beside its own type (parked
     *        web_beside_own_type; null: off, a maps search's rule as before)
     */
    public function __construct(private readonly ?WebBeside $beside = null) {}

    /**
     * Yields a DiscoveryInput('query', ...) for each entry in Plan::$seedQueries.
     * If the plan carries no seed queries, falls back to sources.search_terms from JobConfig.
     * Per-query params are passed through when the plan format carries them; otherwise [].
     * Site search seeds ({site, search}) belong to SiteSearchStrategy and are skipped here.
     * A job whose serp_search_type is maps searches each query on the web AND on maps: maps
     * results join web results, never replace them. With WebBeside (parked), a search of any own
     * type other than web search runs its plain queries on the web too, on the share it sizes.
     *
     * @return iterable<DiscoveryInput>
     */
    public function inputs(JobConfig $config, Plan $plan, ?ExplorationProfile $exploration): iterable
    {
        $i = 0;
        $queries = iterator_to_array($this->queries($config, $plan), false);
        // Parked queries_by_language: a search in several languages runs a query of each from its first round.
        if (\App\Lib\Harvester\Parked::on('queries_by_language')) { $queries = LanguageTurns::order($config, $queries); }
        foreach ($queries as $input) {
            $plain = self::plain($input);
            foreach (self::alongsideMaps($config, $input, $this->beside, $plain ? $i : -1) as $in) {
                yield $in;   // not `yield from`: its keys would repeat and collide in iterator_to_array
            }
            if ($plain) { $i++; }
        }
    }

    /**
     * On a job whose serp_search_type is maps, a query that sets no search_type of its own runs
     * twice: on the web and on maps (maps joins web search, never replaces it). Anything else —
     * a URL, a query with its own search_type, a job without maps — is returned as it is.
     *
     * With $beside (parked web_beside_own_type): on a job of any own type other than web search,
     * the $i-th plain query (no search_type of its own, not a URL; -1: not one) runs on the web
     * too when WebBeside::twin($i) says so, its web search first: maps's rule made one for every
     * own type, on the share WebBeside sizes. The own type's search keeps the shape it had (on
     * maps its own search_type, as the maps rule gave it), so a search's existing cursors keep
     * their ids.
     *
     * @return list<DiscoveryInput>
     */
    public static function alongsideMaps(JobConfig $config, DiscoveryInput $input, ?WebBeside $beside = null, int $i = -1): array
    {
        $input = self::inLanguage($config, $input);
        $base = self::alongsideMapsOnly($config, $input);
        if ($beside !== null && $beside->active() && self::plain($input)) {
            // The own type's search as it ran before (the maps rule's web search left to the twin), and the web search beside it.
            $web = new DiscoveryInput('query', $input->value, $input->params + ['search_type' => 'search']);
            $mine = array_values(array_filter($base, static fn(DiscoveryInput $in): bool => $in != $web));
            $base = $i >= 0 && $beside->twin($i) ? [$web, ...$mine] : $mine;
        }
        // Search types whose results were the entity's own pages in this dataset (keep_search_types,
        // EngineRunExecutor::passSources) run alongside, never dropped by a later plan.
        $keep = array_values(array_filter(array_map('strval', (array) ($config->sources()['keep_search_types'] ?? [])), 'strlen'));
        if ($keep !== [] && self::plain($input)) {
            $own = (string) (is_scalar($config->sources()['serp_search_type'] ?? null) ? $config->sources()['serp_search_type'] : 'search');
            $out = $base;
            foreach ($keep as $t) {
                if ($t !== $own && !($own === 'maps' && $t === 'search' && $beside === null)) {
                    $in = new DiscoveryInput('query', $input->value, $input->params + ['search_type' => $t]);
                    if (!in_array($in, $out)) { $out[] = $in; }
                }
            }
            return $out;
        }
        return $base;
    }

    /** A plain query: a search with no search_type of its own (its job's own type), not a URL. */
    private static function plain(DiscoveryInput $input): bool
    {
        return $input->kind === 'query' && !isset($input->params['search_type']) && !preg_match('#^https?://#i', $input->value);
    }

    /**
     * A query of a search in several languages (sources.languages) is searched in its own language:
     * the language its script tells (Language\LanguageGuess::ofQuery), when that is one of the search's
     * and not its search language (serp_lang), is the query's own `lang` (kept on its cursor, so a
     * replay searches it the same way). A query of a search in one language, a query whose script does
     * not tell, or one that sets its own language is left as it is.
     */
    public static function inLanguage(JobConfig $config, DiscoveryInput $input): DiscoveryInput
    {
        if ($input->kind !== 'query' || isset($input->params['lang']) || preg_match('#^https?://#i', $input->value)) { return $input; }
        $langs = array_values(array_filter(array_map(static fn($l): string => is_scalar($l) ? trim((string) $l) : '', (array) ($config->sources()['languages'] ?? [])), 'strlen'));
        if (count($langs) < 2) { return $input; }
        $lang = LanguageGuess::ofQuery($input->value, $langs);
        // Parked queries_by_language: a query in Latin letters the marks do not place is in the language whose own words of
        // the search's terms it holds (LanguageTurns), so it searches in it.
        if ($lang === null && \App\Lib\Harvester\Parked::on('queries_by_language')) {
            $p = LanguageTurns::languageOf($config, $input);
            foreach ($langs as $l) {
                if ($p !== null && LanguageGuess::primary($l) === $p) { $lang = $l; break; }
            }
        }
        $serp = $config->sources()['serp_lang'] ?? '';
        $serp = (string) (is_array($serp) ? (reset($serp) ?: '') : $serp);
        if ($lang === null || ($serp !== '' && LanguageGuess::primary($serp) === LanguageGuess::primary($lang))) { return $input; }
        return new DiscoveryInput('query', $input->value, $input->params + ['lang' => $lang]);
    }

    /** @return list<DiscoveryInput> */
    private static function alongsideMapsOnly(JobConfig $config, DiscoveryInput $input): array
    {
        if (($config->sources()['serp_search_type'] ?? '') !== 'maps' || $input->kind !== 'query'
            || isset($input->params['search_type']) || preg_match('#^https?://#i', $input->value)) {
            return [$input];
        }
        return [
            new DiscoveryInput('query', $input->value, $input->params + ['search_type' => 'search']),
            new DiscoveryInput('query', $input->value, $input->params + ['search_type' => 'maps']),
        ];
    }

    /** @return iterable<DiscoveryInput> */
    private function queries(JobConfig $config, Plan $plan): iterable
    {
        $queries = array_values(array_filter($plan->seedQueries, static fn($q) => !is_array($q) || !isset($q['site'])));

        if (empty($queries)) {
            // Fall back to sources.search_terms
            $terms = $config->sources()['search_terms'] ?? [];
            $yieldedAny = false;
            foreach ($terms as $term) {
                if (is_string($term) && $term !== '') {
                    yield new DiscoveryInput('query', $term);
                    $yieldedAny = true;
                }
            }
            // Ultimate backstop: if both seedQueries and search_terms are empty,
            // derive a query from the objective so a run never starts with zero inputs.
            if (!$yieldedAny) {
                $objective = $config->objective();
                if (is_string($objective) && $objective !== '') {
                    yield new DiscoveryInput('query', $objective);
                }
            }
            return;
        }

        // A query planned twice (as text, and as an input of the search's own type) is one search, paid once.
        $own = (string) (is_scalar($config->sources()['serp_search_type'] ?? null) ? $config->sources()['serp_search_type'] : 'search');
        $seen = [];
        foreach ($queries as $entry) {
            // Support both plain strings and structured ['query' => '...', 'params' => [...]]
            if (is_string($entry)) {
                [$query, $params] = [$entry, []];
            } elseif (is_array($entry) && isset($entry['query'])) {
                [$query, $params] = [(string) $entry['query'], (array) ($entry['params'] ?? [])];
            } else {
                continue;
            }
            $key = $params + ['search_type' => $own];
            ksort($key);
            $key = mb_strtolower(trim($query)) . '|' . json_encode($key);
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            yield new DiscoveryInput('query', $query, $params);
        }
    }
}
