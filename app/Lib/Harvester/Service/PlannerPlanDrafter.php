<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\PlanVersion;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Knowledge\{KnowledgeScope, RulesStore, UjeebuKnowledge};
use App\Lib\Harvester\Planner;

final class PlannerPlanDrafter implements PlanDrafter
{
    /**
     * @param ?UjeebuKnowledge $knowledge site guides summarized for the planner (search types, site searches, blocked hosts)
     * @param RulesStore|KnowledgeScope|null $rules what earlier searches learned: one store, or each search's workspace's (KnowledgeScope)
     */
    public function __construct(private readonly Planner $planner, private readonly ?UjeebuKnowledge $knowledge = null,
        private readonly RulesStore|KnowledgeScope|null $rules = null) {}

    public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array
    {
        // What earlier searches learned, as the dataset's workspace may read it (hosted: its own searches' alone).
        $rules = $this->rules instanceof KnowledgeScope ? $this->rules->rules($d->workspaceId) : $this->rules;
        $config = JobConfig::fromArray([
            'objective' => $d->objective,
            'schema'    => $d->schema,
            'sources'   => $d->sources,
        ]);

        $guidance = [];
        if ($previous !== null) {
            $guidance[] = 'This is a re-plan. Prior version body: ' . json_encode($previous->body, JSON_UNESCAPED_UNICODE);
        }
        if (trim($hints) !== '') {
            // User-edited next-cycle suggestions (from the cycle review). Incorporate them.
            $guidance[] = 'Incorporate these user-approved next-cycle improvements (widen coverage accordingly): ' . trim($hints);
        }

        // The assignment read before drafting (understand_first): the planner writes its searches from the kind and criteria.
        $understood = \App\Lib\Harvester\Understanding\Assignment::fromArray($d->sources['understanding'] ?? null);
        $understood = $understood !== null && $understood->usable() ? $understood : null;
        if ($understood !== null) {
            $guidance[] = 'ONE ROW IS: ' . $understood->kind . ($understood->criteria !== '' ? ' (in scope: ' . $understood->criteria . ')' : '')
                . ($understood->relationPhrase() !== '' ? '; the request asks for ' . $understood->relationPhrase() . ', which are rows of that kind' : '')
                . '. Write seed_queries from the kind and its criteria, category queries first; entity_type is that kind, never the relation.';
            // The choices the reading made where the request leaves them open (the person's answers, or its best guesses shown on
            // the plan): only when it made some.
            $choices = \App\Lib\Harvester\Understanding\Assumptions::lines($understood->assumptions);
            if ($choices !== []) {
                $guidance[] = 'SETTLED WITH THE PERSON (plan by these, as if the request said them): ' . implode('; ', $choices) . '.';
            }
        }

        $steering = $guidance !== [] ? ['guidance' => implode("\n", $guidance)] : [];

        // The dataset fields let site searches filed under other categories qualify when their results fit.
        $fieldNames = array_map(static fn(\App\Lib\Harvester\Field $f) => $f->name, $config->schema());
        $caps = $this->knowledge?->promptText($this->category($d->objective, $config->sources()), $fieldNames) ?? '';
        $caps .= ConfigDatasetSynthesizer::observed($rules);
        // A search type whose results were the entity's own pages in this dataset is kept (passSources runs it anyway).
        foreach ((array) ($d->stats['search_types'] ?? []) as $type => $c) {
            if ((int) ($c['entity'] ?? 0) > 0) {
                $caps .= "\nIN THIS DATASET: search_type {$type} results were the entity's own pages " . (int) $c['entity'] . " times: keep searching with it.";
            }
        }
        // What worked for this kind of entity in earlier searches (CS28): of the install, hosted of this workspace alone, as data.
        // Only hosts whose rows were confirmed on the entities' own pages, of this kind (matched through its entity terms), on this subject, at most the policy's few (CS28b).
        $known = ProductiveSources::onSubject($rules?->productiveFor((string) ($config->sources()['entity_type'] ?? ''), null,
            array_map('strval', (array) ($config->sources()['entity_terms'] ?? []))) ?? [], $d->objective, $config->sources());
        $caps .= ProductiveSources::lines($known);
        $plan = $this->planner->plan($config, $steering, null, $caps);

        // Plain queries stay editable text; SERP inputs with params and site searches keep their
        // structure under 'inputs' (EngineRunExecutor::planBody hands both to the engine).
        $queries = array_values(array_filter($plan->seedQueries, 'is_string'));
        $inputs  = array_values(array_filter($plan->seedQueries, 'is_array'));
        // The plan's check: a known-productive source the draft left out is added, first, searched
        // on the plan's own first subject (a site: query), so the plan never depends on the model
        // remembering it.
        $subject = '';
        foreach ($queries as $q) {
            $subject = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<!\S)-?site:\S+/i', '', $q)));
            if ($subject !== '') { break; }
        }
        if ($subject !== '') {
            $add = [];
            foreach (ProductiveSources::missing($known, [...$queries, ...$inputs], $config->sources()) as $host) {
                if ($this->knowledge?->seedIsOffLimits('site:' . $host . ' ' . $subject)) { continue; }
                $add[] = 'site:' . $host . ' ' . $subject;
            }
            $queries = [...$add, ...$queries];
        }
        // The plan covers what the request names (CS31): each place the search's location names gets a
        // search of its own (the plan's first search naming no place, with that place), run in turn
        // with the other places' first searches (QueryOrder::interleave); a site search the draft
        // named on a host with no known site search is searched on the web instead, as a site: query
        // (ConfigDatasetSynthesizer::withSiteSearchesKnown), when the plan does not already hold it.
        $queries = [...$queries, ...QueryOrder::missingPlaces($queries, $config->sources()['serp_location'] ?? null)];
        foreach ((array) ($config->sources()['site_searches_as_queries'] ?? []) as $c) {
            $q = is_array($c) && is_string($c['query'] ?? null) ? trim($c['query']) : '';
            if ($q !== '' && !in_array($q, $queries, true)) { $queries[] = $q; }
        }

        if ($understood !== null) {
            $queries = $understood->categoryFirst($queries);
        }

        return [
            'queries'         => $queries,
            'inputs'          => $inputs,
            'seeds'           => array_map(fn($s) => $s['params']['url'] ?? '', array_filter($plan->steps, fn($s) => ($s['tool'] ?? '') === 'scrape.css')),
            'sources'         => $plan->steps,
            'field_rules'     => $plan->escalationLadder,
            'stop_conditions' => $plan->stopConditions,
            // What one row is (the planner's words): sources whose items are another kind make no rows.
            'entity_type'     => $understood !== null ? $understood->kind : $plan->entityType,
            'entity_terms'    => $understood !== null ? array_values((array) ($d->sources['entity_terms'] ?? [])) : $plan->entityTerms,
        ] + ($plan->item !== null ? ['item' => $plan->item] : [])
          // Shown in the plan review ("Looking for: ...") and edited there (PlanWorkflow::editUnderstanding).
          + ($understood !== null ? ['understanding' => $understood->toArray()] : []);
    }

    /**
     * The site guides' category of the request: found in its words, as before; for a request not
     * written in English that names none, in the English subject and entity terms the drafter
     * states (sources.terms), since the categories are named in English.
     *
     * @param array<string,mixed> $sources
     */
    private function category(string $objective, array $sources): ?string
    {
        $found = $this->knowledge?->inferCategory($objective);
        if ($found !== null || in_array(strtolower(substr((string) ($sources['request_language'] ?? 'en'), 0, 2)), ['', 'en'], true)) { return $found; }
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            if (!is_array($t) || strtolower(substr((string) ($t['language'] ?? ''), 0, 2)) !== 'en') { continue; }
            $words = implode(', ', array_map('strval', [...(array) ($t['entity'] ?? []), ...(array) ($t['subject'] ?? [])]));
            if ($words !== '' && ($c = $this->knowledge?->inferCategory($words)) !== null) { return $c; }
        }
        return null;
    }
}
