<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Capability\CapabilityStore;
use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Domain\Template;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Validators\{PlanRules, RequestConditions, RequestRanges};

/**
 * DatasetSynthesizer backed by the LLM ConfigSynthesizer (the same one `harvest:init` uses).
 * The hint template's columns go into the prompt as suggestions; the synthesized config is
 * validated through JobConfig and mapped onto dataset fields.
 */
final class ConfigDatasetSynthesizer implements UnderstoodSynthesizer, ScopedSynthesizer
{
    /**
     * @param string|null $configDir app/Config: when set, the provider catalog and capabilities are
     *                               offered to the synthesizer (read on use, not at construction)
     * @param ?UjeebuKnowledge $knowledge site guides: describe Ujeebu in the prompt, and hosts they
     *                               mark blocked or login-walled are dropped from the sources
     */
    public function __construct(
        private readonly ConfigSynthesizer $synthesizer,
        private readonly ?string $configDir = null,
        private readonly ?UjeebuKnowledge $knowledge = null,
        /**
         * what earlier searches learned (search types' results, productive sources): one store, or each search's
         * workspace's (KnowledgeScope, read through forWorkspace(); hosted, none without a workspace)
         */
        private readonly \App\Lib\Harvester\Knowledge\RulesStore|\App\Lib\Harvester\Knowledge\KnowledgeScope|null $rules = null,
        private readonly ?string $workspaceId = null,
    ) {}

    public function forWorkspace(string $workspaceId): self
    {
        return new self($this->synthesizer, $this->configDir, $this->knowledge, $this->rules, $workspaceId);
    }

    /** The rules store this search may read: its workspace's (KnowledgeScope), the one given, or none. */
    private function store(): ?\App\Lib\Harvester\Knowledge\RulesStore
    {
        if (!$this->rules instanceof \App\Lib\Harvester\Knowledge\KnowledgeScope) { return $this->rules; }
        if ($this->workspaceId !== null) { return $this->rules->rules($this->workspaceId); }
        return $this->rules->perWorkspace() ? null : $this->rules->rules('default');
    }

    /**
     * The request's language and the sources' languages, as data on the search (sources.request_language,
     * sources.languages: BCP-47 codes, the request's first): as the drafter gave them, else the request's
     * language guessed from its script (Language\LanguageGuess), else its search language, else English.
     * The search language (serp_lang) is one of the languages.
     *
     * @param array<string, mixed> $sources
     * @return array<string, mixed>
     */
    private static function languages(array $sources, string $prompt): array
    {
        $code = static fn($c): string => is_scalar($c) && preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/', trim((string) $c)) ? str_replace('_', '-', trim((string) $c)) : '';
        $serp = array_values(array_filter(array_map($code, (array) ($sources['serp_lang'] ?? []))));
        $request = $code($sources['request_language'] ?? '');
        if ($request === '') {
            $request = \App\Lib\Harvester\Language\LanguageGuess::of($prompt) ?? ($serp[0] ?? 'en');
        }
        $langs = [$request];
        foreach (array_merge(array_map($code, (array) ($sources['languages'] ?? [])), $serp) as $l) {
            if ($l !== '' && !in_array(strtolower($l), array_map('strtolower', $langs), true)) { $langs[] = $l; }
        }
        // A place that is a group of countries (parked: multi_country_reading): its sources are written in its countries' main
        // languages, the most written first, after the request's own (Entity\CountryGroups), whatever languages the draft gave.
        if (\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Entity\CountryGroups::SWITCH)) {
            $langs = self::groupLanguages($sources, $request, $langs, $serp);
        }
        $sources['request_language'] = $request;
        $sources['languages'] = $langs;
        return $sources;
    }

    /**
     * The languages of a search whose place is a group of countries: the request's own, then the group's, at most
     * CountryGroups::MAX_LANGUAGES, the search language (serp_lang) kept among them; $langs as they are when the place is
     * no group.
     *
     * @param array<string, mixed> $sources @param list<string> $langs @param list<string> $serp
     * @return list<string>
     */
    public static function groupLanguages(array $sources, string $request, array $langs, array $serp): array
    {
        $max = \App\Lib\Harvester\Entity\CountryGroups::MAX_LANGUAGES;
        $group = \App\Lib\Harvester\Entity\CountryGroups::standard()->sourceLanguages(['request_language' => $request, 'languages' => $langs] + $sources, $max);
        if ($group === null) { return $langs; }
        $primary = static fn(string $l): string => strtolower((string) preg_split('/[-_]/', $l)[0]);
        // The request's own as the draft wrote it ("pt-BR"), never its bare code.
        $out = array_map(static fn(string $l): string => $primary($l) === $primary($request) ? $request : $l, $group);
        foreach ($serp as $s) {
            if (in_array($primary($s), array_map($primary, $out), true)) { continue; }
            if (count($out) >= $max) { array_pop($out); }
            $out[] = $s;
        }
        return array_values(array_unique($out));
    }

    public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array
    {
        return $this->drafted($prompt, $hint, $requiredColumns, null, $location);
    }

    /**
     * Drafted from the assignment read first (understand_first): the drafter is shown it, and what
     * one row is, the search terms' order and the subject's own site follow it (Assignment::applyToSources).
     */
    public function synthesizeUnderstood(string $prompt, ?Template $hint, array $requiredColumns, \App\Lib\Harvester\Understanding\Assignment $assignment, ?string $location = null): array
    {
        return $this->drafted($prompt, $hint, $requiredColumns, $assignment->usable() ? $assignment : null, $location);
    }

    private function drafted(string $prompt, ?Template $hint, array $requiredColumns, ?\App\Lib\Harvester\Understanding\Assignment $assignment, ?string $location = null): array
    {
        $request = $prompt;
        $requiredColumns = array_values(array_filter(array_map('strval', $requiredColumns), static fn(string $c): bool => $c !== ''));
        if ($hint !== null && $hint->schema !== []) {
            $request .= "\n\nSUGGESTED COLUMNS (from the example \"{$hint->name}\"; keep only those that fit the request above, "
                . 'and add any the request asks for): ' . json_encode($hint->schema, JSON_UNESCAPED_UNICODE);
        }

        if ($requiredColumns !== []) {
            $request .= "\n\nREQUIRED COLUMNS (the user's own, in this order: keep these exact names and this order, the first is the "
                . 'identity (what each row IS). Give each a type and role; you may add more columns AFTER them if the request needs them): '
                . json_encode($requiredColumns, JSON_UNESCAPED_UNICODE);
        }

        [$available, $caps] = $this->providerContext($prompt);
        // A caller's location (the API) is a labelled line of its own; without one the call is made as it always was.
        $raw    = $location !== null ? $this->synthesizer->synthesize($request, $available, $caps, $assignment, $location)
            : ($assignment === null ? $this->synthesizer->synthesize($request, $available, $caps)
                : $this->synthesizer->synthesize($request, $available, $caps, $assignment));
        if ($requiredColumns !== []) {
            $raw = self::withRequiredColumns($raw, $requiredColumns);
        }
        $config = JobConfig::fromArray($raw);

        // Only identity fields gate a row. Every other field the request asks for ("with phone and
        // website") is a wanted column: it drives enrichment and the "Complete" filter, but a row
        // missing it is kept and shown as incomplete instead of being dropped.
        $fields     = $config->schema();
        $hasIdentity = (bool) array_filter($fields, static fn(Field $f): bool => $f->role === 'identity');
        // The drafted rules are checked before any search (Validators\PlanRules): one that restates the
        // column's name, or that the column's own example values fail, is set aside with its reason.
        $drafted = [];
        foreach ((array) ($raw['schema'] ?? []) as $rf) {
            if (is_array($rf) && trim((string) ($rf['name'] ?? '')) !== '') { $drafted[(string) $rf['name']] ??= $rf; }
        }
        $requested = RequestRanges::of($config->objective(), $fields);
        $schema = [];
        foreach (array_values($fields) as $i => $f) {
            $checked = PlanRules::checked(['name' => $f->name, 'type' => $f->type, 'rules' => (array) ($drafted[$f->name]['rules'] ?? $f->rules)],
                (array) ($drafted[$f->name]['examples'] ?? []), $requested[$f->name] ?? []);
            // An enum the model guessed ("location in [US, Canada, Remote]") would reject and empty real
            // values ("Austin, TX"); keep it only as a hint that never filters.
            $rules = (array) ($checked['rules'] ?? []);
            if (isset($rules['in'])) {
                $rules['hint'] = $rules['in'];
                unset($rules['in']);
            }
            $required = $hasIdentity ? $f->role === 'identity' : $i === 0;
            $schema[] = array_filter([
                'name' => $f->name, 'type' => $f->type, 'required' => $required, 'priority' => $f->priority,
                'role' => $f->role, 'validator' => $f->validator, 'rules' => $rules, 'rules_off' => $checked['rules_off'] ?? null,
            ], static fn($v) => $v !== null && $v !== []);
        }

        // Two columns for one thing (screen_size and screen_size_inches): the first stays.
        $schema = self::oneColumnEach($schema);

        // A maps search type joins web search at discovery (SerpQueriesStrategy); it never replaces it.
        $sources = self::terms(self::languages(self::entityTerms($this->withSiteSearchesKnown($this->withoutOffLimitsHosts($this->withEntityType($config->sources(), $raw, $request)), $prompt)), $prompt));
        // What one row is, the search terms' order and the subject's own site, as the assignment read first says.
        if ($assignment !== null) {
            $sources = $assignment->applyToSources($sources, self::languageEntityWords($sources));
        }
        // The draft's check (CS28): a source known productive for this kind of entity that the draft left out is searched too.
        $sources = self::withKnownSources($sources, $this->store(), $this->knowledge, $config->objective());
        // The conditions the request states in words, on the schema's own columns (Validators\RequestRanges::constraints).
        // A condition with no column to apply to is refused, said in the plan (sources.constraints_refused), never silently dropped.
        $names = array_column($schema, 'name');
        $constraints = [];
        $refused = [];
        foreach ((array) ($raw['constraints'] ?? $sources['constraints'] ?? []) as $c) {
            if (!is_array($c) || !in_array($c['comparison'] ?? null, ['at_least', 'at_most'], true) || !is_scalar($c['bound'] ?? null) || trim((string) $c['bound']) === '') { continue; }
            $one = ['column' => (string) ($c['column'] ?? ''), 'comparison' => (string) $c['comparison'], 'bound' => trim((string) $c['bound'])];
            if (in_array($one['column'], $names, true)) { $constraints[] = $one; continue; }
            $refused[] = $one + ['why' => RequestRanges::NO_COLUMN];
        }
        unset($sources['constraints'], $sources['constraints_refused']);
        if ($constraints !== []) { $sources['constraints'] = $constraints; }
        if ($refused !== []) { $sources['constraints_refused'] = $refused; }
        // The conditions every row must have that are no range (parked: condition_columns, Validators\RequestConditions): a
        // yes/no column the drafter marked keeps its condition and the answer that meets it, and is required. A mark on any
        // other column is refused, said in the plan (sources.conditions_refused), never silently dropped. Off, no mark is kept.
        unset($sources['conditions_refused']);
        if (\App\Lib\Harvester\Parked::on(RequestConditions::SWITCH)) {
            [$schema, $refusedConditions] = self::conditionColumns($schema, $drafted);
            if ($refusedConditions !== []) { $sources['conditions_refused'] = $refusedConditions; }
        }
        // The one item the request names: its qualifiers are wanted columns (Entity\ItemQualifiers).
        $item = \App\Lib\Harvester\Entity\ItemQualifiers::of($raw['item'] ?? $sources['item'] ?? null);
        // Drafted from the assignment read first (understand_first, its question answered or not): the reading and an answer
        // narrow the search terms and criteria, never add a cut of rows the request's own wording accepts.
        if ($assignment !== null) { $item = \App\Lib\Harvester\Entity\ItemQualifiers::statedBy($item, $prompt); }
        // A qualifier a range of the request already holds goes (parked: fixed_columns): the range checks it as a number.
        unset($sources['item'], $sources['qualifiers_ranged']);
        if (\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Validators\FixedColumns::SWITCH)) {
            [$item, $ranged] = \App\Lib\Harvester\Entity\ItemQualifiers::withoutRanged($item, $schema, $constraints);
            if ($ranged !== []) { $sources['qualifiers_ranged'] = $ranged; }
        }
        if ($item !== null) {
            $sources['item'] = $item;
            array_push($schema, ...\App\Lib\Harvester\Entity\ItemQualifiers::columns($item, $schema));
            $schema = self::oneColumnEach($schema);
        }

        // The columns the request fixes for every row (parked: fixed_columns, Validators\FixedColumns): a column the drafter
        // marked fixed is dropped, said in the plan (sources.fixed_columns), unless the user, a condition, a range, the dedup
        // key or the named item needs it. Off, no mark is read.
        unset($sources['fixed_columns']);
        if (\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Validators\FixedColumns::SWITCH)) {
            $keep = array_merge($requiredColumns, array_column($constraints, 'column'),
                array_column(array_filter($schema, static fn(array $f): bool => isset($f['condition'])), 'name'),
                \App\Lib\Harvester\Validators\FixedColumns::dedupColumns(array_map('strval', (array) $config->dedupKey())),
                array_map('strval', array_keys((array) ($item['qualifiers'] ?? []))));
            [$schema, $fixed] = \App\Lib\Harvester\Validators\FixedColumns::dropped($schema, $drafted, $keep);
            if ($fixed !== []) { $sources['fixed_columns'] = $fixed; }
        }

        return [
            'name'      => mb_substr(trim($prompt), 0, 60),
            'objective' => $config->objective(),
            'schema'    => $schema,
            'sources'   => $sources,
            'providers' => $config->providers(),
            'dedupKey'  => $config->dedupKey(),
            // Only what the LLM set: JobConfig::budget() fills in harvest:run defaults
            // (max_credits 4000, …) that would change how web runs are capped.
            'budget'    => (array) ($raw['budget'] ?? []),
        ];
    }

    /**
     * The drafted schema with the condition marks the drafter set (RequestConditions::mark): kept on
     * a yes/no column, which is then required; refused on any other (an identity, or a column whose
     * values are text, a number or a date: a condition is answered yes or no).
     *
     * @param list<array<string,mixed>> $schema the schema as drafted() built it
     * @param array<string, array<string,mixed>> $drafted the drafter's own columns, by name
     * @return array{0: list<array<string,mixed>>, 1: list<array{column: string, condition: string, why: string}>}
     */
    public static function conditionColumns(array $schema, array $drafted): array
    {
        $refused = [];
        foreach ($schema as $i => $f) {
            $mark = RequestConditions::mark($drafted[(string) ($f['name'] ?? '')] ?? []);
            if ($mark['condition'] === '') { continue; }
            if (!in_array(strtolower((string) ($f['type'] ?? '')), ['boolean', 'bool'], true) || ($f['role'] ?? '') === 'identity') {
                $refused[] = ['column' => (string) $f['name'], 'condition' => $mark['condition'], 'why' => RequestConditions::NOT_YES_NO];
                continue;
            }
            $schema[$i] = array_merge($f, ['required' => true, 'condition' => $mark['condition'], 'expected' => $mark['expected'] ? 'yes' : 'no']);
        }
        return [$schema, $refused];
    }

    /** The draft's keys for what one row is (and its words per language), which belong in its sources. */
    private const ENTITY_KEYS = ['entity_type', 'entity_plural', 'entity_synonyms', 'terms'];

    /**
     * The draft's check that it says what one row is (CS30): sources.entity_type, also when the draft
     * put it (or the words per language) beside its sources instead of in them; a draft that says
     * it nowhere has the drafter asked once for it alone (ConfigSynthesizer::entity). Said in the
     * sources (entity_type_repair: lifted, asked, missing): a search whose draft never says it runs
     * on the planner's type (EngineRunExecutor::passSources).
     *
     * @param array<string,mixed> $sources
     * @param array<string,mixed> $raw the draft as the drafter gave it
     * @return array<string,mixed>
     */
    private function withEntityType(array $sources, array $raw, string $request): array
    {
        $said = static fn($t): bool => is_string($t) && trim($t) !== '';
        $lifted = false;
        foreach (self::ENTITY_KEYS as $k) {
            if (!isset($sources[$k]) && isset($raw[$k]) && ($k !== 'entity_type' || $said($raw[$k]))) { $sources[$k] = $raw[$k]; $lifted = $lifted || $k === 'entity_type'; }
        }
        unset($sources['entity_type_repair']);
        if ($said($sources['entity_type'] ?? null)) {
            if ($lifted) { $sources['entity_type_repair'] = 'lifted'; }
            return $sources;
        }
        $asked = $this->synthesizer->entity($request);
        if ($said($asked['entity_type'] ?? null)) {
            foreach ($asked as $k => $v) { $sources[$k] = $v; }
            $sources['entity_type_repair'] = 'asked';
            return $sources;
        }
        unset($sources['entity_type']);
        $sources['entity_type_repair'] = 'missing';
        return $sources;
    }

    /**
     * The entity words of every language a search not wholly in English states (sources.terms'
     * entity, kept by terms()): a list named in English meets an entity named in another language
     * (Entity\EntityType). None for a search wholly in English (its entity terms stay as before).
     *
     * @param array<string,mixed> $sources
     * @return list<string>
     */
    public static function languageEntityWords(array $sources): array
    {
        $english = array_diff(array_map(static fn($l): string => strtolower(substr((string) $l, 0, 2)), (array) ($sources['languages'] ?? [])), ['en']) === []
            && strtolower(substr((string) ($sources['request_language'] ?? 'en'), 0, 2)) === 'en';
        if ($english) { return []; }
        $words = [];
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            foreach (is_array($t) ? (array) ($t['entity'] ?? []) : [] as $w) {
                if (is_string($w) && trim($w) !== '') { $words[] = trim($w); }
            }
        }
        return array_values(array_unique($words));
    }

    /** Most words or phrases kept per language for the subject, and for the entity. */
    private const TERMS_PER_LANGUAGE = 8;

    /**
     * The subject and entity terms the drafter states per language (sources.terms: [{language,
     * subject, entity}]), kept as data: an entry with a language code and at least one term, each
     * list at most TERMS_PER_LANGUAGE short strings. The search-result screen reads them
     * (Discovery\ResultScreen); a search not wholly in English also takes every language's entity
     * words into its entity_terms, so a list named in English meets an entity named in another
     * language (Entity\EntityType). A search wholly in English keeps its entity terms as before.
     *
     * @param array<string,mixed> $sources
     * @return array<string,mixed>
     */
    private static function terms(array $sources): array
    {
        $clean = static fn($list): array => array_values(array_unique(array_slice(array_filter(array_map(static fn($t): string => is_scalar($t) ? trim((string) $t) : '', (array) $list),
            static fn(string $t): bool => $t !== '' && mb_strlen($t) <= 60), 0, self::TERMS_PER_LANGUAGE)));
        $out = [];
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            if (!is_array($t)) { continue; }
            $lang = is_scalar($t['language'] ?? null) && preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/', trim((string) $t['language'])) ? str_replace('_', '-', trim((string) $t['language'])) : '';
            $entry = ['language' => $lang, 'subject' => $clean($t['subject'] ?? []), 'entity' => $clean($t['entity'] ?? [])];
            if ($lang !== '' && ($entry['subject'] !== [] || $entry['entity'] !== [])) { $out[] = $entry; }
        }
        unset($sources['terms']);
        if ($out === []) { return $sources; }
        $sources['terms'] = $out;
        $words = self::languageEntityWords($sources);
        if ($words !== [] && isset($sources['entity_type'])) {
            $sources['entity_terms'] = array_values(array_unique([...(array) ($sources['entity_terms'] ?? []), ...$words]));
        }
        return $sources;
    }

    /**
     * What one row is, as the engine reads it: entity_type kept, the list noun and at most three
     * synonyms the sources use for it as entity_terms.
     *
     * @param array<string,mixed> $sources
     * @return array<string,mixed>
     */
    private static function entityTerms(array $sources): array
    {
        $terms = \App\Lib\Harvester\Plan::fromArray(array_intersect_key($sources, ['entity_plural' => 1, 'entity_synonyms' => 1, 'entity_terms' => 1]))->entityTerms;
        unset($sources['entity_plural'], $sources['entity_synonyms'], $sources['entity_terms']);
        if (!is_string($sources['entity_type'] ?? null) || trim($sources['entity_type']) === '') {
            unset($sources['entity_type']);
            return $sources;
        }
        $sources['entity_type'] = trim($sources['entity_type']);
        if ($terms !== []) { $sources['entity_terms'] = $terms; }
        return $sources;
    }

    /**
     * The user's columns win: they keep their names and order, take the type, validator and rules the
     * model chose for the same column (matched ignoring case and spacing), and the first becomes the
     * only identity (the model's own identity field is dropped). Other columns the model added follow them. The dedup key follows the identity.
     *
     * @param array<string,mixed> $raw raw job-config array
     * @param list<string> $required
     * @return array<string,mixed>
     */
    private static function withRequiredColumns(array $raw, array $required): array
    {
        // Keyed in any script: two Arabic or Japanese column names stay two columns (Language\TextUnits::columnKey).
        $key = static fn(string $n): string => \App\Lib\Harvester\Language\TextUnits::columnKey($n);
        $byKey = [];
        foreach ((array) ($raw['schema'] ?? []) as $f) {
            if (is_array($f) && trim((string) ($f['name'] ?? '')) !== '') { $byKey[$key((string) $f['name'])] ??= $f; }
        }
        $schema = []; $used = [];
        foreach ($required as $i => $name) {
            $k = $key($name);
            $f = $byKey[$k] ?? ['type' => 'string'];
            $used[$k] = true;
            $f['name'] = $name;
            $f['role'] = $i === 0 ? 'identity' : (($f['role'] ?? '') === 'identity' ? 'value' : ($f['role'] ?? Field::inferRole($name, (string) ($f['type'] ?? 'string'))));
            $f['required'] = $i === 0;
            $schema[] = $f;
        }
        foreach ($byKey as $k => $f) {
            if (isset($used[$k])) { continue; }
            if (($f['role'] ?? '') === 'identity') { continue; }   // the model's own "what the row is": the user's first column is that now
            $f['required'] = false;
            $schema[] = $f;
        }
        $raw['schema']    = $schema;
        $raw['dedup_key'] = [$required[0]];
        return $raw;
    }

    /**
     * A drafted site search on a host the site guides give no site search for would fail when the
     * search runs ("no site search for <host>"): it is searched on the web instead, as a site: query
     * (Planner::asWebQuery) added to the search terms, and said in the sources
     * (site_searches_as_queries: {site, query, why}); one with no words to search is dropped, said
     * too. So is one whose site search takes a parameter that names one specific entity (a
     * company's board name) with a value the request does not name, or names only as a word of
     * what it is about (Discovery\SiteSearchEntities). Without the site guides nothing is known and
     * the draft stays as it is.
     *
     * @param array<string,mixed> $sources
     * @return array<string,mixed>
     */
    private function withSiteSearchesKnown(array $sources, string $request = ''): array
    {
        if ($this->knowledge === null || !is_array($sources['site_searches'] ?? null)) { return $sources; }
        $kept = [];
        $moved = [];
        $topic = \App\Lib\Harvester\Discovery\SiteSearchEntities::topicWords($sources);
        foreach ($sources['site_searches'] as $in) {
            $site = is_array($in) && is_string($in['site'] ?? null) ? strtolower(trim($in['site'])) : '';
            $recipe = $site === '' ? null : $this->knowledge->searchRecipeFor($site);
            $unnamed = $recipe === null ? [] : \App\Lib\Harvester\Discovery\SiteSearchEntities::unnamed($recipe, (array) ($in['search'] ?? []), $request, $topic);
            if ($site === '' || ($recipe !== null && $unnamed === [])) { $kept[] = $in; continue; }
            $q = \App\Lib\Harvester\Planner::asWebQuery($in);
            $why = $recipe === null ? 'no known site search for ' . $site : \App\Lib\Harvester\Discovery\SiteSearchEntities::why($site, $unnamed);
            $moved[] = ['site' => $site, 'query' => (string) $q, 'why' => $why . ($q === null ? '; no words to search' : '')];
            if ($q !== null && !in_array($q, (array) ($sources['search_terms'] ?? []), true)) { $sources['search_terms'] = [...(array) ($sources['search_terms'] ?? []), $q]; }
        }
        if ($moved === []) { return $sources; }
        if ($kept !== []) { $sources['site_searches'] = $kept; } else { unset($sources['site_searches']); }
        $sources['site_searches_as_queries'] = $moved;
        return $sources;
    }

    /** Seed URLs, site:<host> search terms and site searches on hosts the site guides mark blocked or login-walled are never planned. */
    private function withoutOffLimitsHosts(array $sources): array
    {
        if ($this->knowledge === null) {
            return $sources;
        }
        foreach (['seed_urls', 'search_terms', 'site_searches'] as $key) {
            if (isset($sources[$key]) && is_array($sources[$key])) {
                $sources[$key] = array_values(array_filter($sources[$key], fn($seed) => !$this->knowledge->seedIsOffLimits($seed)));
            }
        }
        return $sources;
    }

    /** @return array{0: array<string,list<string>>, 1: string} available instances per endpoint, capabilities text */
    /** The learned search-type evidence as prompt lines ('' when none): a type whose results were an entity's own pages is one to keep for it. */
    public static function observed(?\App\Lib\Harvester\Knowledge\RulesStore $rules): string
    {
        $lines = $rules?->searchTypeLines() ?? [];
        return $lines === [] ? '' : "\nOBSERVED SEARCH TYPES (what their results were on earlier searches; choose a type whose results are the entity's own pages, "
            . "even when its name says another kind):\n- " . implode("\n- ", $lines) . "\n";
    }

    /**
     * What worked for the kinds of entity the request names (CS28), for the drafter: the hosts
     * known productive (RulesStore::productiveFor) for each entity kind noted in $rules (the
     * install's, hosted the workspace's) whose head word the request names. '' when none.
     */
    public static function productive(?\App\Lib\Harvester\Knowledge\RulesStore $rules, string $request): string
    {
        if ($rules === null) { return ''; }
        $known = [];
        foreach ($rules->productiveKinds() as $kind) {
            if (!self::namesKind($request, $kind)) { continue; }
            foreach ($rules->productiveFor($kind, null, $rules->productiveTerms($kind)) as $k) { $known[$k['host']] ??= $k; }
        }
        usort($known, static fn(array $a, array $b): int => [$b['searches'], $b['confirmed'], $a['host']] <=> [$a['searches'], $a['confirmed'], $b['host']]);
        return ProductiveSources::lines(ProductiveSources::onSubject(array_values($known), $request, []));
    }

    /**
     * The draft's sources with the known-productive sources of its kind of entity it left out
     * (RulesStore::productiveFor on sources.entity_type): each is searched first, as a site: query
     * on the draft's own first search term. Unchanged when nothing is known, the draft names them
     * already, or a site guide marks the host blocked or behind a login.
     *
     * @param array<string, mixed> $sources
     * @return array<string, mixed>
     */
    public static function withKnownSources(array $sources, ?\App\Lib\Harvester\Knowledge\RulesStore $rules, ?UjeebuKnowledge $knowledge = null, string $objective = ''): array
    {
        $known = $rules?->productiveFor((string) ($sources['entity_type'] ?? ''), null, array_map('strval', (array) ($sources['entity_terms'] ?? []))) ?? [];
        $known = ProductiveSources::onSubject($known, $objective, $sources);
        $terms = array_values(array_filter(array_map('strval', (array) ($sources['search_terms'] ?? [])), static fn(string $t): bool => trim($t) !== ''));
        $subject = '';
        foreach ($terms as $t) {
            $subject = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<!\S)-?site:\S+/i', '', $t)));
            if ($subject !== '') { break; }
        }
        if ($known === [] || $subject === '') { return $sources; }
        $add = [];
        foreach (ProductiveSources::missing($known, [], $sources) as $host) {
            if ($knowledge?->seedIsOffLimits('site:' . $host . ' ' . $subject)) { continue; }
            $add[] = 'site:' . $host . ' ' . $subject;
        }
        if ($add !== []) { $sources['search_terms'] = [...$add, ...$terms]; }
        return $sources;
    }

    /** True when a word of the request is the entity kind's head word (its singular or plural: RulesStore::namesKind). */
    private static function namesKind(string $request, string $kind): bool
    {
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($request), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (mb_strlen($w) > 2 && \App\Lib\Harvester\Knowledge\RulesStore::namesKind($w, $kind)) { return true; }
        }
        return false;
    }

    private function providerContext(string $objective): array
    {
        if ($this->configDir === null) {
            return [[], ''];
        }
        $catalog = ProviderCatalog::fromFile($this->configDir . '/providers.yml');
        $available = [
            'serp'    => $catalog->availableFor('serp'),
            'scrape'  => $catalog->availableFor('scrape'),
        ];
        $caps = CapabilityStore::fromDir($this->configDir . '/capabilities')->promptText($catalog->instances(), $this->knowledge, $objective);
        return [$available, $caps . self::observed($this->store()) . self::productive($this->store(), $objective)];
    }

    /**
     * The schema with one column per thing: two columns whose names are the same words once unit
     * words are left out (screen_size, screen_size_inches: app/Config/unit_words.json) are one
     * column; the first one drafted stays, the later one is dropped.
     *
     * @param list<array<string, mixed>> $schema
     * @return list<array<string, mixed>>
     */
    public static function oneColumnEach(array $schema): array
    {
        $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/unit_words.json'), true);
        $units = array_fill_keys(array_map('strtolower', array_map('strval', (array) ($j['words'] ?? []))), true);
        $seen = [];
        $out = [];
        foreach ($schema as $f) {
            $words = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower((string) ($f['name'] ?? ''))) ?: [], static fn(string $w): bool => $w !== '' && !isset($units[$w])));
            // A plural is the same word (hdmi_ports, hdmi_port_count).
            $key = implode('_', array_map(static fn(string $w): string => strlen($w) > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss') ? substr($w, 0, -1) : $w, $words));
            if ($key !== '' && isset($seen[$key])) { continue; }
            if ($key !== '') { $seen[$key] = true; }
            $out[] = $f;
        }
        return $out;
    }
}
