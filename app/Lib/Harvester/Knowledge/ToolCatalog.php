<?php
namespace App\Lib\Harvester\Knowledge;

/**
 * The tool knowledge base's catalog: every tool the engine can reach, what it returns, the kind of
 * result it gives, what it costs and how long it takes, and how reliable it is, in one list the
 * tool policy and the scheduler both read (Discovery\ToolPolicy, Campaign\ToolLedger).
 *
 * Built from two sources and never from a guess in code:
 * - the synced site guides and API description (UjeebuKnowledge): one tool per recipe
 *   (`recipe:<name>`, its credits and its site's status) and per site search
 *   (`site_search:<domain>`, billed as its listing page: the site's credits per page), and the
 *   SERP search types the API takes;
 * - the curated file app/Config/tool_catalog.json for what the feeds do not say: each endpoint
 *   and search type's returns and kind of result (`result`: words for what one result is, and the
 *   fields it carries), what each of the guides' categories lists (`categories`), credits and
 *   seconds with where each figure comes from, and how the engine uses it today (the inventory).
 *
 * Matching (matches(), fit()) is one rule for every tool: a kind of result fits a search when its
 * words hold the head word of what one row is (the entity type and terms, in the drafter's English
 * terms for any language), or its fields give most of the search's columns with one of its
 * distinctive fields asked. No code path names a kind of row, a site or a language.
 *
 * A tool id is `serp:<search type>`, `site_search:<domain>`, `recipe:<name>`, `answer:<engine>`
 * or a curated id (markdown, scrape, extract...). The learned layer (ToolOutcomes, what each tool
 * gave earlier searches of the same kind) replaces a tool's figures once it has data.
 */
final class ToolCatalog
{
    /** Site guide statuses a tool of that site may be used under; blocked and login_wall never. */
    public const USABLE_STATUS = ['working', 'partial', 'limited'];

    /** @param array<string,mixed> $curated the curated file's content */
    private function __construct(private readonly ?UjeebuKnowledge $knowledge, private readonly array $curated) {}

    /** This install's catalog: the synced guides (or the bundle) and the curated file. */
    public static function installed(?UjeebuKnowledge $knowledge = null): self
    {
        return self::fromParts($knowledge ?? UjeebuKnowledge::installed(), self::curatedFile());
    }

    /** @param array<string,mixed> $curated */
    public static function fromParts(?UjeebuKnowledge $knowledge, array $curated): self
    {
        return new self($knowledge, $curated);
    }

    /** @return array<string,mixed> app/Config/tool_catalog.json ([] when unreadable: the catalog then lists the guides' tools only) */
    public static function curatedFile(): array
    {
        $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/tool_catalog.json'), true);
        return is_array($j) ? $j : [];
    }

    public function knowledge(): ?UjeebuKnowledge { return $this->knowledge; }

    /** @return array<string, array<string,mixed>> the guides' category => what its results are {what, words, fields, distinct} */
    public function categories(): array
    {
        return array_filter((array) ($this->curated['categories'] ?? []), 'is_array');
    }

    /** @return array<string,mixed> the answer engines' settings (when, prompt, max_candidates...) */
    public function answerSettings(): array
    {
        return (array) ($this->curated['answer_engines'] ?? []);
    }

    /** @return array<string,mixed> the policy's knobs */
    public function policySettings(): array
    {
        return (array) ($this->curated['policy'] ?? []);
    }

    /** The crawl tool's knobs (Campaign\CrawlTool: candidacy, caps, polling), the curated file's `crawl` block. @return array<string, int|float> */
    public function crawlSettings(): array
    {
        return array_filter((array) ($this->curated['crawl'] ?? []), 'is_numeric');
    }

    /** Web search beside a search's own type (Discovery\WebBeside, parked web_beside_own_type), the curated file's `web_beside` block. @return array<string, int|float> */
    public function webBesideSettings(): array
    {
        return array_filter((array) ($this->curated['web_beside'] ?? []), 'is_numeric');
    }

    /**
     * Every tool, curated ones first, then the guides' recipes and site searches.
     *
     * @return array<string, array<string,mixed>> id => {id, label, endpoint, returns, what, result, categories,
     *   credits, credits_source, seconds, seconds_source, status, editions, engine_use, ...}
     */
    public function tools(): array
    {
        $out = [];
        foreach ((array) ($this->curated['tools'] ?? []) as $id => $t) {
            if (!is_array($t)) { continue; }
            $out[(string) $id] = self::entry((string) $id, $t);
        }
        foreach ($this->knowledge?->serpParams()['search_types'] ?? [] as $type) {
            $id = 'serp:' . $type;
            // A search type the API lists that the curated file does not describe is still a tool, with no figures yet.
            $out[$id] ??= self::entry($id, ['endpoint' => '/serp', 'label' => $type . ' searches', 'params' => ['search_type' => $type], 'returns' => 'links',
                'what' => 'the API\'s ' . $type . ' search', 'engine_use' => ['status' => 'unused', 'why_not' => 'not described in the curated catalog yet']]);
        }
        foreach ($this->knowledge === null ? [] : $this->knowledge->searchRecipes() as $sr) {
            $guide = $this->knowledge->site($sr->domain);
            $result = $this->knowledge->recipeNamed($sr->resultRecipe);
            $id = 'site_search:' . $sr->domain;
            $out[$id] = self::entry($id, [
                'endpoint' => '/scrape', 'label' => $sr->domain . "'s own search", 'params' => ['recipe' => $sr->recipe], 'returns' => 'rows',
                'what' => 'the site\'s own search (' . implode(', ', array_column($sr->params, 'name')) . '), its listing read with ' . $sr->resultRecipe,
                'categories' => $sr->category !== '' ? [$sr->category] : [], 'row_fields' => $result?->itemFields ?? [],
                'credits' => ['per_call' => $this->sitePrice($sr->domain, $result), 'source' => 'the site guide: billed as its listing page'],
                'status' => $guide?->status ?? '',
                'engine_use' => ['status' => 'partly', 'how' => 'when the planner writes it ({site, search})'],
            ]);
        }
        foreach ($this->knowledge === null ? [] : $this->knowledge->recipeNames() as $name) {
            $r = $this->knowledge->recipeNamed($name);
            if ($r === null) { continue; }
            $guide = $this->knowledge->site($r->domain);
            $id = 'recipe:' . $name;
            $out[$id] = self::entry($id, [
                'endpoint' => '/scrape', 'label' => $r->domain . "'s " . $r->pageType . ' recipe', 'params' => ['recipe' => $name], 'returns' => $r->pageType === 'listing' ? 'rows' : 'page',
                'what' => 'a ' . $r->pageType . ' page of ' . $r->domain . ' read by its recipe, no AI', 'page_type' => $r->pageType,
                'categories' => $guide?->category !== null && $guide->category !== '' ? [$guide->category] : [], 'row_fields' => $r->itemFields,
                'credits' => ['per_call' => $r->credits > 0 ? $r->credits : null, 'source' => 'the recipe\'s credits in the guides'],
                'status' => $guide?->status ?? '',
                'engine_use' => ['status' => 'used', 'how' => 'a page whose address matches it is read with it'],
            ]);
        }
        return $out;
    }

    /** @return ?array<string,mixed> one tool (null: none by that id) */
    public function tool(string $id): ?array
    {
        $all = $this->tools();
        if (isset($all[$id])) { return $all[$id]; }
        // A typed search of a type the catalog does not list is a web search's kin: its figures are a search's.
        if (str_starts_with($id, 'serp:') && isset($all['serp:search'])) {
            return ['id' => $id, 'label' => substr($id, 5) . ' searches', 'short' => ''] + $all['serp:search'];
        }
        return null;
    }

    /** The tool's credits a call (or a page), from the catalog's figure; null when the catalog states none. */
    public function credits(string $id): ?float
    {
        $c = $this->tool($id)['credits'] ?? null;
        return is_numeric($c) ? (float) $c : null;
    }

    /**
     * The curated file's credit figures of every tool at $endpoint, each variant as the file states
     * it (per call, without JS, with premium proxies, per 10 results...), with the tool's params:
     * the worst price of a request of that type is read from them (Money\WorstCost).
     *
     * @return list<array{params: array<string,mixed>, credits: array<string,mixed>}>
     */
    public function endpointCredits(string $endpoint): array
    {
        $out = [];
        foreach ((array) ($this->curated['tools'] ?? []) as $t) {
            if (!is_array($t) || (string) ($t['endpoint'] ?? '') !== $endpoint || !is_array($t['credits'] ?? null)) { continue; }
            $out[] = ['params' => (array) ($t['params'] ?? []), 'credits' => $t['credits']];
        }
        return $out;
    }

    /** The endpoints the curated file names (/serp, /scrape...), each once. @return list<string> */
    public function endpoints(): array
    {
        $out = [];
        foreach ((array) ($this->curated['tools'] ?? []) as $t) {
            $e = is_array($t) ? (string) ($t['endpoint'] ?? '') : '';
            if ($e !== '' && !in_array($e, $out, true)) { $out[] = $e; }
        }
        return $out;
    }

    /** The tool's typical seconds a call, from the catalog's figure; null when it states none. */
    public function seconds(string $id): ?float
    {
        $s = $this->tool($id)['seconds'] ?? null;
        return is_numeric($s) ? (float) $s : null;
    }

    /** True when the tool may be used in this edition (the hosted edition reaches Ujeebu production only). */
    public function inEdition(string $id, bool $hosted): bool
    {
        $t = $this->tool($id);
        if ($t === null) { return false; }
        return !$hosted || $t['editions'] === [] || in_array('hosted', $t['editions'], true);
    }

    /**
     * True when the account may use the tool: in its edition, and, for a tool that needs a grant
     * of its own (`needs`: crawl jobs need the account's crawl access), only when that grant is in
     * $granted (what the account's own calls showed: Provider\Crawl\CrawlAccess). A tool that
     * needs no grant is as inEdition() says.
     *
     * @param list<string> $granted
     */
    public function usable(string $id, bool $hosted, array $granted = []): bool
    {
        if (!$this->inEdition($id, $hosted)) { return false; }
        $needs = $this->tool($id)['needs'] ?? null;
        return $needs === null || in_array($needs, $granted, true);
    }

    /**
     * What one row of a search is, as the catalog matches it: the head word of the entity type, of
     * an entity term and of a language's entity terms (the drafter states them in English too), a
     * generic head (generic_heads: a "price listing") giving the word before it its say; and the
     * other words of those phrases. @return array{heads: list<string>, words: list<string>}
     *
     * @param array<string,mixed> $sources
     */
    public function rowWords(array $sources): array
    {
        $phrases = [];
        foreach ([$sources['entity_type'] ?? null, ...(array) ($sources['entity_terms'] ?? [])] as $p) {
            if (is_string($p) && trim($p) !== '') { $phrases[] = $p; }
        }
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            foreach (is_array($t) ? (array) ($t['entity'] ?? []) : [] as $p) {
                if (is_string($p) && trim($p) !== '') { $phrases[] = $p; }
            }
        }
        $generic = array_map('strval', (array) ($this->curated['generic_heads'] ?? []));
        $heads = [];
        $words = [];
        foreach ($phrases as $p) {
            $ws = array_map([self::class, 'singular'], preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($p), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            for ($i = count($ws) - 1; $i >= 0; $i--) {
                if (!in_array($ws[$i], $generic, true)) { $heads[$ws[$i]] = true; break; }   // a generic head itself is no kind
            }
            foreach ($ws as $w) { $words[$w] = true; }
        }
        return ['heads' => array_keys($heads), 'words' => array_keys($words)];
    }

    /**
     * The canonical fields a search's columns ask for (field_aliases: a column's name words or its
     * type), one per column, null for a column that maps to none. @param list<array<string,mixed>|object> $schema
     * @return list<?string>
     */
    public function schemaFields(array $schema): array
    {
        $aliases = (array) ($this->curated['field_aliases'] ?? []);
        $out = [];
        foreach ($schema as $f) {
            $f = (array) $f;
            $type = strtolower((string) ($f['type'] ?? ''));
            $words = array_map([self::class, 'singular'], preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(str_replace('_', ' ', (string) ($f['name'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            $hit = null;
            // A column's own words first (a "channel_link" is a link, a "job_title" a title: its last word), then its type.
            foreach (array_reverse($words) as $w) {
                foreach ($aliases as $canon => $a) {
                    if (in_array($w, array_map([self::class, 'singular'], (array) ($a['words'] ?? [])), true)) { $hit = (string) $canon; break 2; }
                }
            }
            if ($hit === null) {
                foreach ($aliases as $canon => $a) {
                    if ($type !== '' && in_array($type, (array) ($a['types'] ?? []), true)) { $hit = (string) $canon; break; }
                }
            }
            $out[] = $hit;
        }
        return $out;
    }

    /**
     * How well a kind of result fits what one row of a search is: 1 when its words hold a head word
     * of the row (match_head), less when they hold another word of it (match_modifier), plus the
     * share of the search's columns its fields give (match_fields_weight). A kind with no word of the
     * row fits on its fields alone when they give fit_only_min of the columns and one of its
     * distinctive fields is asked (a phone for places, a salary for postings).
     *
     * @param array{what?: string, words?: list<string>, fields?: list<string>, distinct?: list<string>} $kind
     * @param array{heads: list<string>, words: list<string>} $row rowWords()
     * @param list<?string> $columns schemaFields()
     * @return array{score: float, by: string, fit: float}
     */
    public function fit(array $kind, array $row, array $columns): array
    {
        $p = $this->policySettings() + ['match_head' => 1.0, 'match_modifier' => 0.3, 'match_fields_weight' => 0.6, 'fit_only_min' => 0.75];
        $words = array_map([self::class, 'singular'], array_map('mb_strtolower', (array) ($kind['words'] ?? [])));
        $fields = (array) ($kind['fields'] ?? []);
        $asked = array_values(array_filter($columns, static fn($c): bool => $c !== null));
        $fit = $columns === [] ? 0.0 : count(array_filter($columns, static fn($c): bool => $c !== null && in_array($c, $fields, true))) / count($columns);
        $word = array_intersect($row['heads'], $words) !== [] ? (float) $p['match_head'] : (array_intersect($row['words'], $words) !== [] ? (float) $p['match_modifier'] : 0.0);
        if ($word > 0) {
            return ['score' => round($word + (float) $p['match_fields_weight'] * $fit, 4), 'by' => $word >= (float) $p['match_head'] ? 'kind' : 'kind word', 'fit' => round($fit, 4)];
        }
        $distinct = array_intersect((array) ($kind['distinct'] ?? []), $asked) !== [];
        return ['score' => $fit >= (float) $p['fit_only_min'] && $distinct ? round((float) $p['match_fields_weight'] + $fit, 4) : 0.0, 'by' => 'fields', 'fit' => round($fit, 4)];
    }

    /**
     * Every source whose kind of result fits what one row of the search is, best first, by one rule
     * for every tool (fit()): the SERP search types (their `result`), the guides' categories (their
     * recipes and site searches: `categories`), and the reading tools (`extract`: an entity's own
     * page). The answer engines name things of any kind: they are no match here (ToolPolicy decides
     * when to ask one). A source is matched when its score reaches match_min.
     *
     * @param array<string,mixed> $sources the search's sources
     * @param list<array<string,mixed>|object> $schema its columns
     * @return list<array{source: string, kind: string, what: string, score: float, by: string, fit: float, reads?: string}> source: a tool id or category:<name>
     */
    public function matches(array $sources, array $schema): array
    {
        $row = $this->rowWords($sources);
        $columns = $this->schemaFields($schema);
        $min = (float) ($this->policySettings()['match_min'] ?? 0.8);
        $out = [];
        foreach ((array) ($this->curated['tools'] ?? []) as $id => $t) {
            $kind = is_array($t['result'] ?? null) ? $t['result'] : null;
            if ($kind === null || ($kind['words'] ?? []) === [] || !empty($kind['lookup'])) { continue; }
            if (str_starts_with((string) $id, 'serp:') && !in_array(substr((string) $id, 5), $this->knowledge?->serpParams()['search_types'] ?? [substr((string) $id, 5)], true)) { continue; }
            $f = $this->fit($kind, $row, $columns);
            if ($f['score'] >= $min) {
                $out[] = ['source' => (string) $id, 'kind' => (string) $id, 'what' => (string) ($kind['what'] ?? $id), 'score' => $f['score'], 'by' => $f['by'], 'fit' => $f['fit']]
                    + (isset($kind['reads']) ? ['reads' => (string) $kind['reads']] : []);
            }
        }
        foreach ($this->categories() as $name => $kind) {
            $f = $this->fit($kind, $row, $columns);
            if ($f['score'] >= $min) {
                $out[] = ['source' => 'category:' . $name, 'kind' => 'category:' . $name, 'what' => (string) ($kind['what'] ?? $name), 'score' => $f['score'], 'by' => $f['by'], 'fit' => $f['fit']];
            }
        }
        usort($out, static fn($a, $b) => [$b['score'], $a['source']] <=> [$a['score'], $b['source']]);
        return $out;
    }

    /**
     * The kind of row a search collects, as its learned outcomes are kept and looked up: one key per
     * kind of row whatever the draft's wording, columns or language, `head:<word>`, the head word of
     * the drafter's English entity term (sources.terms' English entry: the drafter states one for
     * every request), else of the entity type, else of its first entity term (null: none says). A
     * phrase's head is its last word before a linking word ("apartment for rent": apartment), a
     * generic head (generic_heads: a "retailer listing") giving the word before it its say, singular.
     * Never the best matching source's kind: which source matches best changes with a draft's columns
     * (a videos search for one draft of a kind of row, the social category for another), so what was
     * learned under one key would not be found under the other. The same rule for every search;
     * nothing here names a use case.
     *
     * @param array<string,mixed> $sources @param list<array<string,mixed>|object> $schema
     */
    public function kindOf(array $sources, array $schema = []): ?string
    {
        $phrases = [];
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            $lang = is_array($t) ? strtolower(trim((string) ($t['language'] ?? ''))) : '';
            if ($lang !== 'en' && !str_starts_with($lang, 'en-')) { continue; }
            foreach ((array) ($t['entity'] ?? []) as $p) {
                if (is_string($p) && trim($p) !== '') { $phrases[] = $p; break 2; }
            }
        }
        $phrases[] = is_string($sources['entity_type'] ?? null) ? $sources['entity_type'] : '';
        foreach ((array) ($sources['entity_terms'] ?? []) as $p) { if (is_string($p)) { $phrases[] = $p; break; } }
        foreach ($phrases as $p) {
            $head = $this->headWord($p);
            if ($head !== null) { return 'head:' . $this->canonicalHead($head); }
        }
        return null;
    }

    /**
     * One word for the words the catalog holds for one kind of result ("posting", "vacancy" and "job"
     * are one kind: "job"): the first word of the first kind of result whose words hold it (the search
     * types' and other tools', then the guides' categories', in the file's order; a reading tool's
     * article-shaped words are none), else the word itself. By the word alone, never the columns, so
     * one kind of row gets one key whatever a draft's columns are.
     */
    public function canonicalHead(string $head): string
    {
        $groups = [];
        foreach ((array) ($this->curated['tools'] ?? []) as $t) {
            $kind = is_array($t['result'] ?? null) ? $t['result'] : null;
            if ($kind !== null && !isset($kind['reads']) && empty($kind['lookup'])) { $groups[] = (array) ($kind['words'] ?? []); }
        }
        foreach ($this->categories() as $kind) { $groups[] = (array) ($kind['words'] ?? []); }
        foreach ($groups as $words) {
            $words = array_values(array_map(static fn($w): string => self::singular(mb_strtolower((string) $w)), $words));
            if ($words !== [] && in_array($head, $words, true)) { return $words[0]; }
        }
        return $head;
    }

    /** The head word of a noun phrase (kindOf()): its last word before a linking word, not a generic head, singular; null for none. */
    public function headWord(string $phrase): ?string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(trim($phrase)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $i => $w) {
            if ($i > 0 && in_array($w, self::LINK_WORDS, true)) { $words = array_slice($words, 0, $i); break; }
        }
        $generic = array_map('strval', (array) ($this->curated['generic_heads'] ?? []));
        for ($i = count($words) - 1; $i >= 0; $i--) {
            $w = self::singular($words[$i]);
            if ($w !== '' && !in_array($w, $generic, true)) { return $w; }
        }
        return null;
    }

    /** Words after which a phrase's head is behind it ("apartment for rent", "offre d'emploi"), in the request languages the engine meets. */
    public const LINK_WORDS = ['of', 'to', 'for', 'with', 'like', 'in', 'from', 'at', 'near', 'and', 'or', 'that', 'which', 'who', 'similar', 'such', 'by', 'on',
        'de', 'du', 'des', 'd', 'à', 'a', 'au', 'aux', 'pour', 'avec', 'en', 'del', 'para', 'con', 'zu', 'von', 'für', 'mit', 'im', 'der', 'die', 'das', 'di', 'per'];

    /**
     * The site searches of a guides' category the policy may add: on a site of a usable status,
     * whose required parameters are search words or a free-text place (never an entity parameter:
     * SearchParamKinds), most reliable status first, a site of the search's own country before a
     * generic one, the guides' order kept. A site whose domain names another country than
     * $country (a two-letter code; null: none) is left out.
     *
     * @return list<SearchRecipe>
     */
    public function siteSearchesOf(string $category, ?string $country = null): array
    {
        if ($this->knowledge === null) { return []; }
        $country = $country !== null ? strtolower(trim($country)) : null;
        $rank = array_flip(self::USABLE_STATUS);
        $out = [];
        foreach ($this->knowledge->searchRecipes() as $i => $sr) {
            // A web search engine is never a site search: searching the web is the SERP API's (as the planner holds it).
            if ($sr->category !== $category || \App\Lib\Harvester\SearchEngineHosts::contains($sr->domain)) { continue; }
            $status = $this->knowledge->site($sr->domain)?->status ?? '';
            if (!isset($rank[$status]) || $this->knowledge->site($sr->domain)?->isOffLimits()) { continue; }
            if (self::queryParam($sr) === null) { continue; }
            $required = array_filter($sr->params, static fn(array $p): bool => !empty($p['required']));
            if (array_filter($required, static fn(array $p): bool => SearchParamKinds::isEntity($p)) !== []) { continue; }
            // Every required parameter is the search words or a free-text place: a set format (a slug, a code) is the planner's to fill.
            $query = self::queryParam($sr);
            $place = self::placeParam($sr);
            if (array_filter($required, static fn(array $p): bool => ($p['name'] ?? '') !== $query && (($p['name'] ?? '') !== $place || !empty($p['pattern']))) !== []) { continue; }
            // A site of one country (its domain's country code) is searched for a search in that country only.
            $tld = self::countryOf($sr->domain);
            if ($tld !== null && $tld !== $country) { continue; }
            $out[] = [$rank[$status], $tld !== null ? 0 : 1, $i, $sr];
        }
        usort($out, static fn($a, $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        return array_column($out, 3);
    }

    /** The hosts whose listing pages a recipe of the category reads (no AI: their rows are read by the recipe). @return list<string> */
    public function listingHostsOf(string $category): array
    {
        $out = [];
        foreach ($this->knowledge === null ? [] : $this->knowledge->recipeNames() as $name) {
            $r = $this->knowledge->recipeNamed($name);
            $guide = $r !== null ? $this->knowledge->site($r->domain) : null;
            if ($r === null || $r->pageType !== 'listing' || $guide === null || $guide->category !== $category || $guide->isOffLimits()
                || \App\Lib\Harvester\SearchEngineHosts::contains($r->domain)) { continue; }
            $out[$r->domain] = true;
        }
        return array_keys($out);
    }

    /** The country a domain's ending names (shop.example.de: de, homes.example.co.uk: gb), null for a generic ending (.com, .io). */
    public static function countryOf(string $domain): ?string
    {
        $parts = explode('.', strtolower($domain));
        $last = (string) end($parts);
        if (strlen($last) !== 2 || in_array($last, ['io', 'ai', 'co', 'me', 'tv', 'fm', 'gg', 'ly', 'to', 'cc'], true)) { return null; }
        return $last === 'uk' ? 'gb' : $last;
    }

    /** The site search's parameter that takes search words (null: none): a free text parameter that names no place, language or entity. */
    public static function queryParam(SearchRecipe $sr): ?string
    {
        foreach ($sr->params as $p) {
            $type = strtolower((string) ($p['type'] ?? 'string'));
            if (($p['enum'] ?? null) !== null || !in_array($type, ['string', 'text', ''], true) || SearchParamKinds::isEntity($p)) { continue; }
            $text = mb_strtolower(str_replace(['_', '-'], ' ', (string) ($p['name'] ?? '')) . ' ' . (string) ($p['description'] ?? ''));
            if (preg_match('/\b(query|keywords?|search|words|terms?|tag|q|skill|role|title)\b/u', $text) && !preg_match('/\b(city|location|place|country|region|area|zip|postcode|language)\b/u', mb_strtolower((string) ($p['name'] ?? '')))) {
                return (string) $p['name'];
            }
        }
        return null;
    }

    /** The site search's parameter that takes a place (null: none). */
    public static function placeParam(SearchRecipe $sr): ?string
    {
        foreach ($sr->params as $p) {
            if (($p['enum'] ?? null) !== null) { continue; }
            if (preg_match('/\b(location|city|place|where|area|region)\b/u', mb_strtolower(str_replace(['_', '-'], ' ', (string) ($p['name'] ?? ''))))) { return (string) $p['name']; }
        }
        return null;
    }

    /**
     * The inventory: every tool with how the engine uses it today, for the report and the CLI
     * (bin/tool-knowledge.php). Recipes and site searches are counted per category.
     *
     * @return array{tools: list<array<string,mixed>>, recipes: array<string, array{listing:int, detail:int, page:int}>, site_searches: array<string, int>, statuses: array<string,int>}
     */
    public function inventory(): array
    {
        $tools = [];
        $recipes = [];
        $searches = [];
        foreach ($this->tools() as $id => $t) {
            if (str_starts_with($id, 'recipe:')) {
                $c = $t['categories'][0] ?? 'none';
                $recipes[$c][(string) ($t['page_type'] ?? 'page')] = ($recipes[$c][(string) ($t['page_type'] ?? 'page')] ?? 0) + 1;
                continue;
            }
            if (str_starts_with($id, 'site_search:')) {
                $c = $t['categories'][0] ?? 'none';
                $searches[$c] = ($searches[$c] ?? 0) + 1;
                continue;
            }
            $tools[] = $t;
        }
        ksort($recipes);
        ksort($searches);
        $statuses = [];
        foreach ($this->knowledge?->siteStatuses() ?? [] as $s) { $statuses[$s] = ($statuses[$s] ?? 0) + 1; }
        return ['tools' => $tools, 'recipes' => $recipes, 'site_searches' => $searches, 'statuses' => $statuses];
    }

    /** One catalog entry, its fields flattened. @param array<string,mixed> $t */
    private static function entry(string $id, array $t): array
    {
        $credits = (array) ($t['credits'] ?? []);
        $seconds = (array) ($t['seconds'] ?? []);
        $per = $credits['per_call'] ?? (isset($credits['per_10_results']) ? (float) $credits['per_10_results'] : null);
        return [
            'id' => $id,
            'label' => (string) ($t['label'] ?? $id),
            // Its name on the plan card's source lines (Service\PlanSources); '' when the curated file gives none.
            'short' => (string) ($t['short'] ?? ''),
            'endpoint' => (string) ($t['endpoint'] ?? ''),
            'params' => (array) ($t['params'] ?? []),
            'returns' => (string) ($t['returns'] ?? 'links'),
            'what' => (string) ($t['what'] ?? ''),
            'result' => is_array($t['result'] ?? null) ? $t['result'] : null,
            'categories' => array_values(array_map('strval', (array) ($t['categories'] ?? []))),
            'row_fields' => array_values(array_map('strval', (array) ($t['row_fields'] ?? []))),
            'page_type' => isset($t['page_type']) ? (string) $t['page_type'] : null,
            'credits' => is_numeric($per) ? (float) $per : null,
            'credits_source' => (string) ($credits['source'] ?? ''),
            // Another provider's tool (self-hosted): the credits of its own a call takes, and its price a thousand calls by the
            // catalog's estimate; the install's own rate (providers.yml) prices it first (Engine\Plan\Arsenal).
            'provider_credits_per_call' => is_numeric($credits['provider_credits_per_call'] ?? null) ? (float) $credits['provider_credits_per_call'] : null,
            'usd_per_1000_calls' => is_numeric($credits['usd_per_1000_calls'] ?? null) ? (float) $credits['usd_per_1000_calls'] : null,
            // A tool billed by the page it reads (a crawl: the quote's credits a page), apart from a call's credits.
            'credits_per_page' => is_numeric($credits['per_page'] ?? null) ? (float) $credits['per_page'] : null,
            'seconds' => is_numeric($seconds['typical'] ?? null) ? (float) $seconds['typical'] : null,
            'seconds_slow' => is_numeric($seconds['slow'] ?? null) ? (float) $seconds['slow'] : null,
            'seconds_source' => (string) ($seconds['source'] ?? ''),
            'results_per_call' => is_numeric($t['results_per_call']['typical'] ?? null) ? (float) $t['results_per_call']['typical'] : null,
            'status' => (string) ($t['status'] ?? 'working'),
            'editions' => array_values(array_map('strval', (array) ($t['editions'] ?? []))),
            'free_with' => isset($t['free_with']) ? (string) $t['free_with'] : null,
            // A grant the account needs before the tool is usable (usable()); null: none.
            'needs' => isset($t['needs']) && is_string($t['needs']) && $t['needs'] !== '' ? $t['needs'] : null,
            'engine_use' => (array) ($t['engine_use'] ?? []),
        ];
    }

    /** A site search's credits: its site's credits per page in the guides, else the result recipe's. */
    private function sitePrice(string $domain, ?Recipe $result): ?float
    {
        $price = $this->knowledge?->site($domain)?->creditsPerPage;
        if ($price !== null) { return $price; }
        return $result !== null && $result->credits > 0 ? (float) $result->credits : null;
    }

    /** "jobs" → "job", "companies" → "company"; "news", "class" stay. */
    public static function singular(string $w): string
    {
        if (preg_match('/ies$/u', $w) && mb_strlen($w) > 4) { return mb_substr($w, 0, -3) . 'y'; }
        return (string) preg_replace('/(?<![sw])s$/u', '', $w);
    }
}
