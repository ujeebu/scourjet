<?php
namespace App\Lib\Harvester;

use App\Lib\Harvester\Discovery\{BuyerSources, SiteSearchEntities};
use App\Lib\Harvester\Exploration\ExplorationProfile;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\{AnswerCut, ListBounds, Llm};

final class Planner
{
    /** Primitive tools the planner may compose (see spec §8). */
    public const TOOLS = [
        'serp.search'     => 'organic web search (returns result links)',
        'serp.maps'       => 'places as rows (name, address, rating): an extra input next to web search, never instead of it',
        'serp.jobs'       => 'job postings as rows (title, company, location, link, posted, salary)',
        'site.search'     => 'a site\'s own search (a site search recipe): params in, result listing read with its recipe',
        'serp.news'       => 'news/article discovery',
        'scrape.css'      => 'fetch a page + CSS extract_rules (cheap, no LLM)',
        'scrape.render'   => 'fetch a JS-rendered page',
        'crawl.paginate'  => 'follow next/pagination links on a site',
        'extract.article' => 'extract article text + metadata',
        'read.page'       => 'read a page into rows: the site recipe when one matches, else page markdown + LLM',
        'markdown'        => 'page to markdown for LLM reading',
    ];

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'discovery_mode' => ['type' => 'string', 'enum' => ['search', 'site', 'hybrid']],
            'steps' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'tool' => ['type' => 'string'],
                    'params' => ['type' => 'object'],
                    'purpose' => ['type' => 'string'],
                ],
                'required' => ['tool', 'purpose'],
            ]],
            'seed_queries' => ['type' => 'array', 'items' => ['type' => 'string']],
            // SERP inputs with a search type other than plain web search (e.g. jobs, maps); jobs
            // inputs may add the API's job filters (date_posted's enum is set from the API description).
            'serp_inputs' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string'],
                    'search_type' => ['type' => 'string'],
                    'remote' => ['type' => 'boolean'],
                    'date_posted' => ['type' => 'string'],
                    'employment_type' => ['type' => 'string'],
                ],
                'required' => ['query', 'search_type'],
            ]],
            // Site searches on sites that have a search recipe: {site, search:{param: value}}.
            'site_searches' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'site' => ['type' => 'string'],
                    'search' => ['type' => 'object'],
                ],
                'required' => ['site', 'search'],
            ]],
            'escalation_ladder' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'when' => ['type' => 'string'],   // e.g. "missing:phone"
                    'tool' => ['type' => 'string'],   // e.g. "scrape.css"
                ],
                'required' => ['when'],
            ]],
            'stop_conditions' => ['type' => 'object'],
            'estimated_credits' => ['type' => 'integer'],
            'notes' => ['type' => 'string'],
            // What one row of the result is (free text from the request and its columns).
            'entity_type' => ['type' => 'string'],
            'entity_plural' => ['type' => 'string'],
            'entity_synonyms' => ['type' => 'array', 'items' => ['type' => 'string']],
            // The one specific item the request names, with its qualifiers (Entity\ItemQualifiers).
            'item' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'],
                'qualifiers' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => 'string']]]]]],
        ],
        // No 'required' — Plan::fromArray defaults every field, and a missing field must
        // never crash a run (the framework throws on missing required keys).
    ];

    /**
     * The most deterministic settings the provider allows, for drafting a plan (here and in the
     * drafter, ConfigSynthesizer): the same request and the same data draft the same plan as far
     * as the model can, instead of a plan that depends on luck.
     */
    public const DRAFTING = ['temperature' => 0.0];

    /**
     * A compact plan's lists, asked for when the planner's answer ran past the output limit (a list
     * that kept growing: live, "climate tech climate <word> Germany" seed queries past 1,000). The
     * answer is asked for once more with these bounds in its instructions and schema, and kept to
     * them. Only an answer that would otherwise give the user nothing is asked again.
     */
    /** What the planner is told of a relation's direction (relation_direction on): the drafter's sources.relation. */
    /** What the planner is told of sources (primary_sources, parked): the authoritative ones before third parties. */
    public const PRIMARY_RULE = 'PRIMARY SOURCES — prefer the sources that hold the rows first-hand: an official registry or national directory '
        . '(a professional order\'s list, a government register, the national yellow pages), and the entities\' own sites (an event\'s, an '
        . 'organisation\'s, a product\'s official page), over third-party aggregators that copy them (listing farms, lead sites, '
        . '"top N" lists). Put queries that reach those first: the directory or registry by its name in the place\'s main language, and '
        . '"official site" for entities that have one.' . "\n";

    public const RELATION_RULE = 'RELATION — when SOURCES has a relation whose direction is "other_kind" (the rows are the subject\'s customers, '
        . 'users, buyers or leads), the rows are on the relation\'s other side: every query names their kind and the signs of the '
        . 'relation (needing, using, hiring for, integrating, reviewing or asking about what the subject offers), and sub-types are the kinds '
        . 'of rows on that side (the industries and roles that need it), never the subject\'s own kind: no query for its category alone or '
        . 'with offer words ("<category> tools", "<category> providers", "<category> platforms", "best <category>", "<category> '
        . 'alternatives"), which find its rivals.' . "\n";

    public const COMPACT_BOUNDS = ['seed_queries' => 40, 'serp_inputs' => 20, 'site_searches' => 10, 'steps' => 6, 'escalation_ladder' => 6, 'entity_synonyms' => 3];

    /**
     * The output room of the compact plan: its bounded lists need about 2,500 tokens, so this only
     * caps what a second runaway answer costs (half the first's).
     */
    public const COMPACT_MAX_TOKENS = 8000;

    /**
     * The most entries each list of a normal plan keeps (the parked change plan_list_bounds): above
     * every recorded draft's lists but the outliers (a draft of 164 seed queries, four of 41 to 56
     * SERP inputs, mostly the seed queries again as plain web searches). Off, a plan keeps every entry.
     */
    public const LIST_BOUNDS = ['seed_queries' => 80, 'serp_inputs' => 40, 'site_searches' => 12, 'steps' => 8, 'escalation_ladder' => 8, 'entity_synonyms' => 3];

    /** /serp date_posted values when no knowledge copy describes them (API description). */
    private const DATE_POSTED = ['today', '3days', 'week', 'month'];
    /**
     * /serp employment_type values (the API description lists them in prose: FULLTIME, PARTTIME,
     * CONTRACTOR, INTERN, TEMPORARY, comma-separated, case-insensitive, with these spellings too).
     */
    private const EMPLOYMENT_TYPES = [
        'FULLTIME' => 'FULLTIME', 'PARTTIME' => 'PARTTIME', 'CONTRACTOR' => 'CONTRACTOR', 'CONTRACT' => 'CONTRACTOR',
        'INTERN' => 'INTERN', 'INTERNSHIP' => 'INTERN', 'TEMPORARY' => 'TEMPORARY', 'TEMP' => 'TEMPORARY',
    ];

    /** @param ?UjeebuKnowledge $knowledge site guides: hosts they mark blocked or login-walled are never planned */
    public function __construct(private readonly Llm $llm, private readonly string $model, private readonly ?UjeebuKnowledge $knowledge = null) {}

    /**
     * @param array{guidance?:string} $steeringContext
     * @param string $capabilities Optional description of provider-level capabilities/params (e.g. SERP search_type).
     */
    public function plan(JobConfig $config, array $steeringContext = [], ?ExplorationProfile $exploration = null, string $capabilities = ''): Plan
    {
        // The rows are the users or buyers of the request's subject (buyer_sources, parked): planned where those are named.
        $buyers = BuyerSources::applies($config->sources());
        $catalog = '';
        foreach (self::TOOLS as $name => $desc) {
            $catalog .= "- {$name}: {$desc}\n";
        }
        $fields = array_map(
            static fn($f) => "{$f->name} (type={$f->type}, required=" . ($f->required ? 'yes' : 'no') . ", priority={$f->priority})",
            $config->schema()
        );

        $system = 'You are a planner for a generic web-data harvester. '
            . \App\Lib\Harvester\Language\LanguagePolicy::drafting() . "\n" 
            . 'Given an objective, a target schema, and available provider capabilities, produce a concrete plan '
            . "composing ONLY these primitive tools:\n" . $catalog
            . 'Prefer cheap-first: discover with serp.search, read listing pages with read.page, '
            . 'and escalate only for rows missing important fields. '
            . "Two things matter most:\n"
            . '1) seed_queries — generate a LARGE, diverse, creative set of concrete, ready-to-run discovery '
            . 'inputs (aim for 40-80) that maximise coverage of the target records. A single source or phrasing '
            . 'rarely contains them all, so deliberately vary queries across every axis that fits the objective. '
            . "For example:\n"
            . '   - geographic sub-areas (districts/zones/areas within the target location) — generate a query '
            . "per sub-area, not just one for the whole location;\n"
            . '   - sub-types / categories / sub-fields of the target — enumerate as many as are plausible from '
            . "the objective and generate queries for each;\n"
            . '   - DISTINCT source sites and directories likely to list the targets — name them explicitly; you '
            . 'may use a `site:<domain>` operator ONLY for a source you can justify actually holds these records '
            . "(never guess a domain);\n"
            . '   - language and dialect variants — generate queries in EACH relevant language, not just one; '
            . "mix languages across the full set so every language web is covered;\n"
            . '   - a mix of exact-phrase queries ("..."), broad/synonym queries, `A OR B` alternations, and '
            . "direct-name queries.\n"
            . 'Do not stop at the obvious aggregator; assume there are many more records spread across smaller '
            . 'directories and individual sites. Derive the actual values for each axis yourself from the '
            . "objective, schema, location, and languages.\n"
            . 'Derive all query phrasing, variations, and angles from the objective and schema alone — '
            . 'do NOT assume any domain, vertical, or data category. '
            . 'When the available capabilities expose useful parameters (e.g. a SERP search_type), recommend the '
            . "appropriate value for this objective.\n"
            . 'serp_inputs — SERP queries with a search_type from the capabilities: "jobs" when the objective is '
            . 'job postings; "maps" when the objective names a place and the entities are physical places — '
            . "always IN ADDITION to web seed_queries, never instead of them.\n"
            . 'A jobs input may add the job filters: remote (true for remote-only postings), date_posted (one of '
            . implode(', ', $this->datePosted()) . ') and employment_type (comma-separated: '
            . implode(', ', array_unique(self::EMPLOYMENT_TYPES)) . ") — only when the objective asks for them.\n"
            . 'site_searches — when the capabilities list site searches for the objective\'s category, add '
            . '{site, search:{param: value}} inputs for the sites that fit, using only the listed param names. '
            . "Prefer sites with recipes (their pages are read reliably) when they fit the objective. "
            . 'A web search engine is never a site search: searching the web is what seed_queries and serp_inputs do.' . "\n"
            . 'NEVER plan a host the capabilities list as blocked or login wall — not as a seed, a site: query or a '
            . "site search.\n"
            . 'CRITICAL: write queries in the LANGUAGES listed in sources.languages — do NOT default to English '
            . "unless English is listed. Mix languages across the set so every language web is covered.\n"
            . 'entity_type — what ONE row of the result is, in one to three words (in the request\'s language) taken from the objective and its '
            . 'identity column (a singular noun phrase). Choose serp search types and site searches whose results are '
            . 'themselves of this type; never ones whose results are another kind of thing that only mentions it or '
            . 'belongs to it (rows would be those things, not the entity), unless each result links to its entity\'s own page. '
            . 'entity_plural — the plural or list noun sources use for it; entity_synonyms — up to three other nouns '
            . "sources use for the same thing.\n"
            . 'item — ONLY when the request names one specific item whose offers, prices or listings are collected: its name and '
            . 'its qualifiers exactly as the request states them (name/value pairs, e.g. what the request says of its model, size, '
            . 'version or condition); omit it otherwise. ' . "\n"
            . (Parked::on(\App\Lib\Harvester\Understanding\Assignment::SWITCH) && (($config->sources()['relation']['direction'] ?? '') === \App\Lib\Harvester\Understanding\Assignment::OTHER_KIND)
                ? self::RELATION_RULE : '')
            . (Parked::on(\App\Lib\Harvester\Entity\MergePolicy::PRIMARY_SWITCH) ? self::PRIMARY_RULE : '')
            . ($buyers ? BuyerSources::RULE : '')
            . '2) escalation_ladder — list rules of the form {when:"missing:<field>", tool:"scrape.css"} naming '
            . 'which missing fields are worth fetching from a detail page. '
            . 'Estimate total credits (serp=25, read.page~1-5, scrape~1).';

        // The engine a search runs on (sources.engine, Engine\EngineChoice) is no part of where it looks: left out, so the
        // prompt is the one a search that records none gets.
        $user = "OBJECTIVE: {$config->objective()}\n"
            . 'TARGET FIELDS: ' . implode('; ', $fields) . "\n"
            . 'SOURCES (incl. location, languages, search_terms): ' . json_encode(array_diff_key($config->sources(), ['engine' => true]), JSON_UNESCAPED_UNICODE) . "\n"
            . 'BUDGET: ' . json_encode($config->budget()) . "\n";

        if ($capabilities !== '') {
            $user .= "\nAVAILABLE PROVIDER CAPABILITIES:\n" . $capabilities . "\n";
        }

        if (!empty($steeringContext['guidance'])) {
            $user .= "\nUSER GUIDANCE (bias discovery toward/away per this):\n" . $steeringContext['guidance'] . "\n";
        }

        if ($exploration !== null && $exploration->hasContent()) {
            $j = static fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $user .= "\nEXPLORATION MEMORY (from prior runs — DO NOT just rebuild what was already drained):\n"
                . 'already-exhausted sources (deprioritize): ' . $j($exploration->exhaustedSources) . "\n"
                . 'untapped avenues to PRIORITIZE this run: ' . $j($exploration->untappedAvenues) . "\n"
                . ($exploration->coverageNotes !== '' ? 'coverage to improve: ' . $exploration->coverageNotes . "\n" : '')
                . ($exploration->avoidQueries !== [] ? 'avoid these query patterns: ' . $j($exploration->avoidQueries) . "\n" : '');
        }

        $schema = self::SCHEMA;
        $schema['properties']['serp_inputs']['items']['properties']['date_posted']['enum'] = $this->datePosted();
        if ($buyers) { $schema['properties']['vendor_queries'] = ['type' => 'array', 'items' => ['type' => 'string']]; }
        $out = $this->draft($schema, $system, $user);

        $seeds = (array) ($out['seed_queries'] ?? []);
        if ($buyers) {
            // The subject's sellers first: their customer pages are where its users are named (the sellers are sources, never rows).
            $seeds = [...self::vendorSeeds($out, $config), ...$seeds];
        }
        foreach ((array) ($out['serp_inputs'] ?? []) as $in) {
            if (is_array($in) && is_string($in['query'] ?? null)) {
                $type = is_string($in['search_type'] ?? null) ? trim($in['search_type']) : '';
                $seeds[] = $type === '' || $type === 'search' ? $in['query'] : ['query' => $in['query'], 'params' => ['search_type' => $type] + ($type === 'jobs' ? $this->jobParams($in) : [])];
            }
        }
        // What the request names and what it is about: a site search on a parameter that names one entity
        // (a company's board) runs only with a name the request states (Discovery\SiteSearchEntities).
        $topic = [...SiteSearchEntities::topicWords($config->sources()), ...SiteSearchEntities::topicWords([
            'entity_type' => $out['entity_type'] ?? null,
            'entity_terms' => [...(array) ($out['entity_synonyms'] ?? []), ...(is_string($out['entity_plural'] ?? null) ? [$out['entity_plural']] : [])],
        ])];
        foreach ((array) ($out['site_searches'] ?? []) as $in) {
            if ($this->isSiteSearch($in) && $this->entitiesNamed($in, $config->objective(), $topic)) {
                $seeds[] = $in;
            } elseif (($q = self::asWebQuery($in)) !== null) {
                // a site with no known site search, or one asked for an entity the request does not name,
                // is searched on the web, never dropped unseen (CS31)
                $seeds[] = $q;
            }
        }
        $out['seed_queries'] = array_values(array_filter($seeds, fn($seed) => !$this->knowledge?->seedIsOffLimits($seed)));

        return Plan::fromArray($out);
    }

    /**
     * The searches that find the subject's sellers (buyer_sources): the planner's vendor_queries (at most
     * BuyerSources::vendorQueries()), each a web search whose result hosts are sellers whose customer pages are searched
     * (Discoverer), and, for a subject whose own site the request's reading found, the search of that site's customer
     * pages itself.
     *
     * @param array<string, mixed> $out the planner's answer
     * @return list<array{query: string, params: array<string, mixed>}>
     */
    private static function vendorSeeds(array $out, JobConfig $config): array
    {
        $seeds = [];
        $queries = array_values(array_unique(array_filter(array_map(static fn($q): string => is_scalar($q) ? trim((string) $q) : '', (array) ($out['vendor_queries'] ?? [])), 'strlen')));
        foreach (array_slice($queries, 0, BuyerSources::vendorQueries()) as $q) {
            $seeds[] = ['query' => $q, 'params' => BuyerSources::VENDORS];
        }
        $a = \App\Lib\Harvester\Understanding\Assignment::fromArray($config->sources()['understanding'] ?? null);
        $languages = \App\Lib\Harvester\Read\PageLanguage::ofSearch($config->sources());
        foreach ($a?->ownHosts() ?? [] as $host) {
            $seeds[] = ['query' => BuyerSources::customerQuery($host, $languages), 'params' => ['vendor' => BuyerSources::bareHost($host), 'search_type' => 'search']];
        }
        return $seeds;
    }

    /**
     * The planner's answer. One the output limit cut (AnswerCut: it ran away, usually a list that
     * kept growing) would leave the user with no plan, so it is asked for once more as a compact plan
     * (COMPACT_BOUNDS in its instructions and schema, COMPACT_MAX_TOKENS of room) and kept to those
     * bounds. A compact answer cut again is PlanTooLong, which the search shows with a retry. A
     * normal answer is kept as it is, or to LIST_BOUNDS while plan_list_bounds is on.
     *
     * @param array<string,mixed> $schema @return array<string,mixed>
     */
    private function draft(array $schema, string $system, string $user): array
    {
        try {
            $out = $this->llm->extract($schema, [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
                ['model' => $this->model] + self::DRAFTING);
        } catch (\Throwable $e) {
            if (!AnswerCut::is($e)) { throw $e; }
            error_log('SJ planner: the answer ran past the output limit; asked again for a compact plan');
            $compact = "\nCOMPACT PLAN: an earlier answer to this request ran past the output limit, because a list kept growing. "
                . 'Answer again with a compact plan: ' . ListBounds::words(self::COMPACT_BOUNDS) . '. Each entry of a list differs in substance '
                . 'from the others (never the same query with one word swapped or added). serp_inputs only for search types other than plain '
                . 'web search. notes in one sentence.';
            try {
                $out = $this->llm->extract(ListBounds::schema($schema, self::COMPACT_BOUNDS),
                    [['role' => 'system', 'content' => $system . $compact], ['role' => 'user', 'content' => $user]],
                    ['model' => $this->model, 'max_tokens' => self::COMPACT_MAX_TOKENS] + self::DRAFTING);
            } catch (\Throwable $again) {
                throw AnswerCut::is($again) ? new PlanTooLong($again) : $again;
            }
            return ListBounds::cut($out, self::COMPACT_BOUNDS)[0];
        }
        return Parked::on('plan_list_bounds') ? ListBounds::cut($out, self::LIST_BOUNDS)[0] : $out;
    }

    /**
     * A planned site search is kept only for a site that has one: never a web search engine (web
     * searching is the SERP inputs' job), and, with the site guides loaded, only a site they give
     * a search recipe.
     */
    private function isSiteSearch(mixed $in): bool
    {
        $site = is_array($in) && is_string($in['site'] ?? null) ? strtolower(trim($in['site'])) : '';
        if ($site === '' || SearchEngineHosts::contains($site)) {
            return false;
        }
        return $this->knowledge === null || $this->knowledge->searchRecipeFor($site) !== null;
    }

    /**
     * True unless the site's search takes a parameter that names one specific entity (a company's
     * board name) and the planned value is not a name the request states, or is a word of what the
     * request is about ("company": "php" for remote PHP jobs): Discovery\SiteSearchEntities.
     *
     * @param list<string> $topic
     */
    private function entitiesNamed(mixed $in, string $request, array $topic): bool
    {
        $recipe = is_array($in) && is_string($in['site'] ?? null) ? $this->knowledge?->searchRecipeFor($in['site']) : null;
        return $recipe === null || SiteSearchEntities::unnamed($recipe, (array) ($in['search'] ?? []), $request, $topic) === [];
    }

    /**
     * A planned site search on a host with no known site search as the web search that reaches the
     * same pages: "site:<host> <its search words>" (the values of its search params), or null for
     * none (no host, a web search engine, no words).
     */
    public static function asWebQuery(mixed $in): ?string
    {
        $site = is_array($in) && is_string($in['site'] ?? null) ? strtolower(trim($in['site'])) : '';
        $site = (string) preg_replace('#^(?:https?://)?(?:www\.)?([^/\s]+).*$#i', '$1', $site);
        if ($site === '' || SearchEngineHosts::contains($site)) { return null; }
        $words = [];
        foreach ((array) ($in['search'] ?? []) as $v) {
            if (is_scalar($v) && !is_bool($v) && trim((string) $v) !== '') { $words[] = trim((string) $v); }
        }
        return $words === [] ? null : 'site:' . $site . ' ' . implode(' ', $words);
    }

    /** @return list<string> the date_posted values the API accepts */
    private function datePosted(): array
    {
        return $this->knowledge?->serpParams()['enums']['date_posted'] ?? self::DATE_POSTED;
    }

    /**
     * The job filters of a planned jobs input that the API accepts; anything else is dropped.
     * @param array<string,mixed> $in
     * @return array<string,scalar>
     */
    private function jobParams(array $in): array
    {
        $out = [];
        if (($in['remote'] ?? null) === true) {
            $out['remote'] = true;   // false is the API default: not sent
        }
        $date = is_string($in['date_posted'] ?? null) ? strtolower(trim($in['date_posted'])) : '';
        if ($date !== '' && in_array($date, $this->datePosted(), true)) {
            $out['date_posted'] = $date;
        }
        $types = [];
        foreach (explode(',', is_string($in['employment_type'] ?? null) ? $in['employment_type'] : '') as $t) {
            $t = strtoupper((string) preg_replace('/[\s_-]+/', '', $t));
            if ($t !== '' && isset(self::EMPLOYMENT_TYPES[$t])) {
                $types[] = self::EMPLOYMENT_TYPES[$t];
            }
        }
        if ($types !== []) {
            $out['employment_type'] = implode(',', array_unique($types));
        }
        return $out;
    }
}
