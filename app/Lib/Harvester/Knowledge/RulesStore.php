<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Clock;
use App\Lib\Harvester\Repository\File\AtomicFile;
use App\Lib\Harvester\Reveal\PageLayout;

/**
 * What the searches on this server learned about each site, per host and page layout, in one
 * file (storage/scourjet/knowledge/rules.json; hosted, one per workspace and the install's fetch
 * facts apart: KnowledgeScope):
 *
 *     {version: 1, imported: {sha1, at}, facts_at,
 *      hosts: {host: {facts: {...}, recipe_reads: {url: {layout, mode, at}},
 *                     layouts: {layout: {facts: {kind: rule}, recipes: {mode: rule}}}}}}
 *
 * - `facts`: the host's site facts as HostKnowledge keeps them (detail-held fields and their
 *   yield, its own contact details, its reveals and their cost, what its pages cost):
 *   HostKnowledge is the API over them. `facts_at`: when any host's facts last changed.
 * - a layout's `facts`: what one page layout of the host does, by kind (FACT_KINDS): its consent
 *   wall, its unreadable pages, its pagination quirks, contacts shown only as a relay, and what the
 *   marks agree on (no entries the search wants, values of a kind in the wrong column).
 * - a layout's `recipes`: per page kind (record: one entry a page), the rules that read the
 *   layout's fields with no LLM call (Read\SelectorRecipe, Read\LayoutRecipes), by field kind
 *   (SchemaFields::kind): `{block, block_path, fingerprint, rules: {kind: rule}, empty: [kinds], meta}`.
 * - `recipe_reads`: the host's last RECIPE_READS pages a recipe read (so a mark on a value read
 *   there counts against the recipe: RecipeMarks); a recipe's `unchecked`: the pages it read
 *   since its last agreeing spot check (flagged when a check or a mark finds it wrong).
 *
 * Every rule carries its metadata: `source` (learned, published, mark), `confidence` (0..1),
 * `confirmed_on` (the last CONFIRMED_PAGES pages that confirmed it), `last_verified` (Unix
 * seconds), `expires_at` (last_verified plus the expiry, 30 days by default or as given) and
 * `failures` with `failed_at`. A rule past its expiry, or dropped after a failure, is not used;
 * failures older than the expiry are forgotten (a layout that failed long ago may be learned
 * again).
 *
 * A host is its bare name (no `www.`, lower case); a layout is the URL path shape of
 * Reveal\PageLayout (the same key the marks are kept under). Only site-level rules are kept:
 * never an entry's value. The pages a rule was confirmed on or read are kept locally and never
 * exported.
 *
 * Every change is a read-modify-write under the file's own lock (`rules.json.lock`), written
 * atomically. That lock is a leaf: nothing else is locked while it is held. A host knowledge
 * file of the earlier form (`hosts.json`, $legacyFile) is imported when it is not the one last
 * imported (`imported`: its sha1) and is not older than the facts (`facts_at`): its facts replace
 * the host facts (recipes and layout facts are kept). The file is left in place. When the lock
 * cannot be taken for the import, the store is read with the file's facts and nothing is
 * written. Without a file the store is kept in memory (tests).
 */
final class RulesStore
{
    public const SOURCES = ['learned', 'published', 'mark'];
    /** The kinds of layout fact the store keeps. */
    public const FACT_KINDS = ['consent', 'unreadable', 'pagination', 'relay_only', 'not_entity', 'wrong_column', 'site_contact'];
    public const DEFAULT_EXPIRY_DAYS = 30;
    /** Most pages kept per rule in `confirmed_on`. */
    private const CONFIRMED_PAGES = 10;
    /** Most pages kept per host in `recipe_reads`, and per recipe in `unchecked`. */
    private const RECIPE_READS = 500;

    /** @var array<string,mixed> the in-memory store (no file) */
    private array $memory = ['version' => 1, 'hosts' => []];

    /**
     * @param ?string $storageDir the server's storage the store belongs to (its passes keep their other records there):
     *                            given for a store kept below its knowledge directory (KnowledgeScope), else the
     *                            directory two levels above the file (<storage>/knowledge/rules.json)
     */
    public function __construct(
        private readonly ?string $file = null,
        private readonly ?string $legacyFile = null,
        private readonly int $expiryDays = self::DEFAULT_EXPIRY_DAYS,
        private readonly ?string $storageDir = null,
    ) {
        if ($this->file !== null && !is_dir(dirname($this->file))) {
            @mkdir(dirname($this->file), 0777, true);
        }
    }

    /** The store's file (null: kept in memory). */
    public function file(): ?string
    {
        return $this->file;
    }

    /** The server's storage the store belongs to (null: kept in memory). */
    public function storageDir(): ?string
    {
        return $this->storageDir ?? ($this->file !== null ? dirname($this->file, 2) : null);
    }

    /** The store of a server's storage directory, importing its earlier host knowledge file. */
    public static function inStorage(string $storageDir): self
    {
        return new self($storageDir . '/knowledge/rules.json', $storageDir . '/knowledge/hosts.json');
    }

    /** The layout key of a page: its URL path shape (Reveal\PageLayout). */
    public static function layoutOf(string $url): string
    {
        return PageLayout::of($url);
    }

    public static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    // ---- host facts (HostKnowledge) ----

    /** @return array<string, array<string,mixed>> bare host => its facts */
    public function hostFacts(): array
    {
        $out = [];
        foreach ((array) ($this->read()['hosts'] ?? []) as $host => $h) {
            if (is_array($h['facts'] ?? null) && $h['facts'] !== []) {
                $out[(string) $host] = $h['facts'];
            }
        }
        return $out;
    }

    /** @param callable(array):array $fn the host's facts, changed (stamped `updated_at`) */
    public function changeHostFacts(string $host, callable $fn): void
    {
        $host = self::bare($host);
        if ($host === '') {
            return;
        }
        $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $now = Clock::now();
        $this->change(static function (array $all) use ($host, $fn, $at, $now): array {
            $facts = $fn((array) ($all['hosts'][$host]['facts'] ?? []));
            $facts['updated_at'] = $at;
            $all['hosts'][$host]['facts'] = $facts;
            $all['facts_at'] = $now;
            return $all;
        });
    }

    // ---- search types: what a search type's results on a site resolve to ----

    /** What a search result read can resolve to: the entity's own page, a list of entries, or another kind of thing. */
    public const RESOLVES = ['entity', 'list', 'other'];

    /**
     * One search result read: a result of search type $type on $host, for a search of $entity
     * (what one row is), resolved to $outcome (RESOLVES). Counted as evidence, kept by search type
     * and site (`search_types`).
     */
    public function noteSearchType(string $type, string $host, string $entity, string $outcome): void
    {
        $host = self::bare($host);
        $type = strtolower(trim($type)) ?: 'search';
        $entity = trim(mb_strtolower($entity));
        if ($host === '' || $entity === '' || !in_array($outcome, self::RESOLVES, true)) { return; }
        $this->change(static function (array $all) use ($type, $host, $entity, $outcome): array {
            $c = (array) ($all['search_types'][$type][$host][$entity] ?? []);
            $c[$outcome] = (int) ($c[$outcome] ?? 0) + 1;
            $c['at'] = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
            $all['search_types'][$type][$host][$entity] = $c;
            return $all;
        });
    }

    /** @return array<string, array<string, array<string, array<string,mixed>>>> type => host => entity => counts */
    public function searchTypes(): array
    {
        return (array) ($this->read()['search_types'] ?? []);
    }

    /**
     * The evidence for a drafter or planner, one line per search type and site whose results
     * resolved to an entity's own page at least once (most first, at most $max lines).
     *
     * @return list<string>
     */
    public function searchTypeLines(int $max = 10): array
    {
        $lines = [];
        foreach ($this->searchTypes() as $type => $hosts) {
            foreach ((array) $hosts as $host => $entities) {
                foreach ((array) $entities as $entity => $c) {
                    $own = (int) ($c['entity'] ?? 0);
                    if ($own === 0) { continue; }
                    $all = $own + (int) ($c['list'] ?? 0) + (int) ($c['other'] ?? 0);
                    $lines[$own * 1000 + $all][] = "search_type {$type}: results on {$host} were the own pages of a {$entity} {$own} of {$all} times";
                }
            }
        }
        krsort($lines);
        return array_slice(array_merge(...array_values($lines ?: [[]])), 0, $max);
    }

    // ---- tool outcomes: what each tool gave the searches of a kind of row (the tool knowledge base's learned layer) ----

    /** Hosts kept per tool and kind of row (the most rows first). */
    private const TOOL_HOSTS = 40;
    /** The counts a pass adds to a tool's outcome for a kind of row. */
    public const TOOL_COUNTS = ['calls', 'pages', 'rows', 'kept', 'cut', 'entities', 'credits', 'ai_usd', 'seconds', 'wrong'];

    /**
     * What one pass's tools gave, added to what they gave earlier passes of the same kind of row
     * (Knowledge\ToolOutcomes::ofPass): per tool, its calls, pages read under it, rows it found
     * first (new rows), kept and cut of those at the pass end, entities it added or merged, the
     * credits, AI dollars and seconds spent under it, and per host (a listing's or a site search's
     * site) its rows kept and cut. Counts only: never a row, a value, a query or a dataset id.
     * Under `tools` in the store: tool => kind of row => counts, with `passes` and `at` (the last pass).
     *
     * @param array<string, array<string, mixed>> $byTool tool => {calls, pages, rows, kept, cut, entities, credits, ai_usd, seconds, hosts?: {host: {rows, kept, cut}}}
     */
    public function noteToolOutcomes(string $kind, array $byTool, ?int $now = null): void
    {
        $kind = trim($kind) !== '' ? trim($kind) : '_any';
        if ($byTool === []) { return; }
        $at = gmdate('Y-m-d\TH:i:s\Z', $now ?? Clock::now());
        $this->change(static function (array $all) use ($kind, $byTool, $at): array {
            foreach ($byTool as $tool => $c) {
                $tool = trim((string) $tool);
                if ($tool === '' || !is_array($c)) { continue; }
                $cur = (array) ($all['tools'][$tool][$kind] ?? []);
                foreach (self::TOOL_COUNTS as $k) {
                    $cur[$k] = round((float) ($cur[$k] ?? 0) + (float) ($c[$k] ?? 0), 4);
                }
                $cur['passes'] = (int) ($cur['passes'] ?? 0) + 1;
                $cur['at'] = $at;
                $hosts = (array) ($cur['hosts'] ?? []);
                foreach ((array) ($c['hosts'] ?? []) as $h => $hc) {
                    $h = self::bare((string) $h);
                    if ($h === '' || !is_array($hc)) { continue; }
                    foreach (['rows', 'kept', 'cut'] as $k) { $hosts[$h][$k] = (int) ($hosts[$h][$k] ?? 0) + (int) ($hc[$k] ?? 0); }
                }
                uasort($hosts, static fn(array $a, array $b): int => ($b['rows'] ?? 0) <=> ($a['rows'] ?? 0));
                $cur['hosts'] = array_slice($hosts, 0, self::TOOL_HOSTS, true);
                $all['tools'][$tool][$kind] = $cur;
            }
            return $all;
        });
    }

    /**
     * Kept rows found wrong since (Knowledge\ToolMarks: the user's cuts and wrong-cell marks, an
     * offline check's), added to (or, a mark cleared, taken from) their tool's outcome for the kind
     * of row, as `wrong` beside the raw `kept`. Counts only.
     *
     * @param array<string, array<string, int>> $delta tool => kind of row => change in wrong rows
     */
    public function addToolWrong(array $delta): void
    {
        if ($delta === []) { return; }
        $this->change(static function (array $all) use ($delta): array {
            foreach ($delta as $tool => $byKind) {
                foreach ((array) $byKind as $kind => $n) {
                    $cur = (array) ($all['tools'][(string) $tool][(string) $kind] ?? []);
                    $cur['wrong'] = max(0, (int) ($cur['wrong'] ?? 0) + (int) $n);
                    $all['tools'][(string) $tool][(string) $kind] = $cur;
                }
            }
            return $all;
        });
    }

    /** @return array<string, array<string, array<string, mixed>>> tool => kind of row => counts (noteToolOutcomes) */
    public function toolOutcomes(): array
    {
        return (array) ($this->read()['tools'] ?? []);
    }

    // ---- productive sources: hosts whose rows were confirmed on the entity's own page, by kind of entity ----

    /** Hosts kept per entity kind, and searches per host (the oldest go first). */
    private const PRODUCTIVE_HOSTS = 60;
    private const PRODUCTIVE_SEARCHES = 20;
    /** Most words kept of a kind's entity terms, and of one search's subject. */
    private const PRODUCTIVE_WORDS = 12;

    /**
     * One search's evidence per host for what one of its rows is ($entity, the plan's entity type):
     * host => rows it offered (kept and cut), rows kept, and how many were confirmed on the entity's
     * own page or site (Service\ProductiveSources::ofRows), with the kind's entity terms (the list
     * noun, synonyms and each language's nouns: how kinds named differently are matched, sameKind)
     * and the search's subject words (what it was about: a host is never added to a plan on another
     * subject). Kept per search ($search: a short hash, never a dataset id or a row): a later pass of
     * the same search replaces its counts. A host whose rows were offered and not confirmed is noted
     * too: the evidence that it is no productive source.
     *
     * @param array<string, array{rows: int, offered?: int, confirmed: int}> $hosts
     * @param list<string> $terms @param list<string> $subject
     */
    public function noteProductive(string $entity, string $search, array $hosts, array $terms = [], array $subject = []): void
    {
        $kind = self::kind($entity);
        if ($kind === '' || $search === '') { return; }
        $words = static fn(array $l): array => array_values(array_slice(array_unique(array_filter(array_map(static fn($t): string => is_scalar($t) ? trim((string) $t) : '', $l),
            static fn(string $t): bool => $t !== '' && mb_strlen($t) <= 60)), 0, self::PRODUCTIVE_WORDS));
        $this->change(static function (array $all) use ($kind, $search, $hosts, $terms, $subject, $words): array {
            $byHost = (array) ($all['productive'][$kind] ?? []);
            foreach ($byHost as $h => $searches) { unset($byHost[$h][$search]); if ($byHost[$h] === []) { unset($byHost[$h]); } }
            foreach ($hosts as $h => $c) {
                $h = self::bare((string) $h);
                $offered = (int) ($c['offered'] ?? $c['rows'] ?? 0);
                if ($h === '' || $offered <= 0) { continue; }
                $byHost[$h][$search] = ['rows' => (int) ($c['rows'] ?? 0), 'offered' => $offered, 'confirmed' => (int) ($c['confirmed'] ?? 0), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
                if (count($byHost[$h]) > self::PRODUCTIVE_SEARCHES) {
                    uasort($byHost[$h], static fn(array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']));
                    $byHost[$h] = array_slice($byHost[$h], -self::PRODUCTIVE_SEARCHES, null, true);
                }
            }
            if (count($byHost) > self::PRODUCTIVE_HOSTS) {
                uasort($byHost, static fn(array $a, array $b): int => strcmp((string) max(array_column($a, 'at')), (string) max(array_column($b, 'at'))));
                $byHost = array_slice($byHost, -self::PRODUCTIVE_HOSTS, null, true);
            }
            $all['productive'][$kind] = $byHost;
            if ($terms !== []) {
                $all['productive_terms'][$kind] = $words([...$words($terms), ...(array) ($all['productive_terms'][$kind] ?? [])]);
            }
            $subjects = (array) ($all['productive_subjects'][$kind] ?? []);
            unset($subjects[$search]);
            if ($subject !== []) { $subjects[$search] = $words($subject); }
            $subjects = array_slice($subjects, -self::PRODUCTIVE_SEARCHES, null, true);
            if ($subjects !== []) { $all['productive_subjects'][$kind] = $subjects; } else { unset($all['productive_subjects'][$kind]); }
            return $all;
        });
    }

    /** Searches a host must have given confirmed rows in before it is known productive for a kind of entity. */
    public const PRODUCTIVE_MIN_SEARCHES = 2;

    /**
     * Every host's evidence for the kinds of entity that are $entity's kind (sameKind, through the
     * kinds' entity terms): its searches, rows offered, kept and confirmed, the kinds it was noted
     * for, the subjects of its searches, and whether it is productive by $policy
     * (ProductiveSources::policy: in PRODUCTIVE_MIN_SEARCHES searches or more, at least min_share of
     * the rows the search offered there were confirmed, at least min_confirmed in those searches) or
     * known unproductive (enough rows offered to show it, under min_share of them confirmed); neither
     * is not known yet. Productive first: most searches, most confirmed, the host.
     *
     * @param list<string> $terms $entity's own entity terms
     * @param array{min_confirmed: int, min_share: float, max_added: int} $policy
     * @return list<array{host: string, searches: int, offered: int, rows: int, confirmed: int, kinds: list<string>, subject: list<string>, productive: bool, unproductive: bool}>
     */
    public function productiveEvidence(string $entity, array $terms, array $policy): array
    {
        if (self::kind($entity) === '') { return []; }
        $all = $this->read();
        $hosts = [];
        foreach ((array) ($all['productive'] ?? []) as $kind => $byHost) {
            if (!self::sameKind((string) $kind, $entity, (array) ($all['productive_terms'][$kind] ?? []), $terms)) { continue; }
            foreach ((array) $byHost as $h => $searches) {
                foreach ((array) $searches as $key => $c) {
                    $x = &$hosts[$h];
                    $x['offered'] = ($x['offered'] ?? 0) + (int) ($c['offered'] ?? $c['rows'] ?? 0);
                    $x['rows'] = ($x['rows'] ?? 0) + (int) ($c['rows'] ?? 0);
                    $x['confirmed'] = ($x['confirmed'] ?? 0) + (int) ($c['confirmed'] ?? 0);
                    // A search speaks for the host when enough of the rows it offered there were confirmed (a search of 55 thin rows from one collection page does not).
                    $offered = (int) ($c['offered'] ?? $c['rows'] ?? 0);
                    if ((int) ($c['confirmed'] ?? 0) > 0 && $offered > 0 && (int) $c['confirmed'] / $offered >= (float) $policy['min_share']) {
                        $x['searches'][$key] = true;
                        $x['good'] = ($x['good'] ?? 0) + (int) $c['confirmed'];
                    }
                    $x['kinds'][(string) $kind] = true;
                    foreach ((array) ($all['productive_subjects'][$kind][$key] ?? []) as $w) { $x['subject'][(string) $w] = true; }
                    unset($x);
                }
            }
        }
        $out = [];
        foreach ($hosts as $h => $x) {
            $searches = count((array) ($x['searches'] ?? []));
            $productive = $searches >= self::PRODUCTIVE_MIN_SEARCHES && (int) ($x['good'] ?? 0) >= (int) $policy['min_confirmed'];
            // Known unproductive: enough rows offered to have shown min_confirmed at min_share, and too few of them confirmed.
            $enough = (int) ceil((int) $policy['min_confirmed'] / max(0.01, (float) $policy['min_share']));
            $unproductive = !$productive && $x['offered'] >= $enough && $x['confirmed'] / $x['offered'] < (float) $policy['min_share'];
            $out[] = ['host' => (string) $h, 'searches' => $searches, 'offered' => $x['offered'], 'rows' => $x['rows'], 'confirmed' => $x['confirmed'],
                'kinds' => array_keys($x['kinds']), 'subject' => array_keys((array) ($x['subject'] ?? [])), 'productive' => $productive, 'unproductive' => $unproductive];
        }
        usort($out, static fn(array $a, array $b): int => [$b['productive'], $b['searches'], $b['confirmed'], $a['host']] <=> [$a['productive'], $a['searches'], $a['confirmed'], $b['host']]);
        return $out;
    }

    /**
     * The hosts known productive for $entity (productiveEvidence), at most $max (the policy's
     * max_added by default). A host whose rows were offered and not confirmed on the entities' own
     * pages (a document-sharing host, a list article, a reseller) is never one.
     *
     * @param list<string> $terms
     * @param ?array{min_confirmed: int, min_share: float, max_added: int} $policy
     * @return list<array{host: string, searches: int, offered: int, rows: int, confirmed: int, kinds: list<string>, subject: list<string>, productive: bool}>
     */
    public function productiveFor(string $entity, ?int $max = null, array $terms = [], ?array $policy = null): array
    {
        $policy ??= \App\Lib\Harvester\Service\ProductiveSources::policy();
        $found = array_values(array_filter($this->productiveEvidence($entity, $terms, $policy), static fn(array $h): bool => $h['productive']));
        return array_slice($found, 0, $max ?? (int) $policy['max_added']);
    }

    /** @return list<string> the entity kinds with productive hosts noted */
    public function productiveKinds(): array
    {
        return array_map('strval', array_keys((array) ($this->read()['productive'] ?? [])));
    }

    /** The entity terms noted for a kind of entity (noteProductive). @return list<string> */
    public function productiveTerms(string $kind): array
    {
        return array_map('strval', (array) ($this->read()['productive_terms'][self::kind($kind)] ?? []));
    }

    /** An entity kind as kept: lower-cased, spaces folded. */
    private static function kind(string $entity): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($entity)));
    }

    /**
     * Two entity kinds are one when both are named and, compared in a normal form (kindWords:
     * lower-cased, singular, no word with a digit, words of 3 letters or more):
     * - they end in the same two words, or the same word when one is a single word
     *   ("retailer price listing", "iPhone 17 Pro price listing" and "product price listing" are
     *   each a "price listing"; "paper" is a "peer-reviewed paper");
     * - or they end in the same word and share an entity term of either ("research paper" and
     *   "peer-reviewed paper" both written "papers"; their terms, as the planner and the drafter
     *   state them per language: noteProductive).
     * Sharing another word is not enough ("climate tech startup" is no "tech conference"), nor the
     * same last word alone ("job listing" is no "price listing").
     *
     * @param list<string> $termsA @param list<string> $termsB
     */
    public static function sameKind(string $a, string $b, array $termsA = [], array $termsB = []): bool
    {
        [$wa, $wb] = [self::kindWords($a), self::kindWords($b)];
        if ($wa === [] || $wb === []) { return false; }
        if (end($wa) !== end($wb)) { return false; }
        if (count($wa) === 1 || count($wb) === 1 || self::tail($wa) === self::tail($wb)) { return true; }
        $forms = static function (array $terms): array {
            $out = [];
            foreach ($terms as $t) { $w = self::kindWords((string) $t); if ($w !== []) { $out[implode(' ', self::tail($w))] = true; $out[(string) end($w)] = true; } }
            return $out;
        };
        $ta = $forms($termsA);
        $tb = $forms($termsB);
        // A term that is only the head word both kinds end in says nothing: it must be another form.
        unset($ta[(string) end($wa)], $tb[(string) end($wb)]);
        return array_intersect_key($ta, $tb) !== [] || isset($ta[implode(' ', self::tail($wb))]) || isset($tb[implode(' ', self::tail($wa))]);
    }

    /** @param list<string> $w @return list<string> the last two words */
    private static function tail(array $w): array
    {
        return array_slice($w, -2);
    }

    /** True when $word names the entity kind's head word (its last word, singular or plural). */
    public static function namesKind(string $word, string $kind): bool
    {
        $w = self::kindWords($word);
        $k = self::kindWords($kind);
        return count($w) === 1 && $k !== [] && $w[0] === end($k);
    }

    /** @return list<string> an entity kind's normal form: its words of 3 letters or more with no digit, lower-cased, singular */
    public static function kindWords(string $t): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($t), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            if (mb_strlen($w) < 3 || preg_match('/\d/', $w) === 1) { continue; }
            $out[] = \App\Lib\Harvester\Entity\EntityType::singular($w);
        }
        return $out;
    }

    // ---- the layouts' rules as a whole (a pass's recorded start state) ----

    /** @return array<string, array<string, array<string,mixed>>> bare host => layout => its facts and recipes */
    public function layoutRules(): array
    {
        $out = [];
        foreach ((array) ($this->read()['hosts'] ?? []) as $host => $h) {
            $layouts = array_filter((array) ($h['layouts'] ?? []), static fn($l): bool => array_filter((array) $l) !== []);
            if ($layouts !== []) {
                $out[(string) $host] = $layouts;
            }
        }
        return $out;
    }

    /** The layouts' rules become $rules (layoutRules()), the host facts left as they are. */
    public function restoreLayoutRules(array $rules): void
    {
        $this->change(static function (array $all) use ($rules): array {
            foreach (array_keys((array) $all['hosts']) as $host) {
                unset($all['hosts'][$host]['layouts']);
            }
            foreach ($rules as $host => $layouts) {
                if (is_array($layouts)) {
                    $all['hosts'][self::bare((string) $host)]['layouts'] = $layouts;
                }
            }
            return $all;
        });
    }

    // ---- layout facts ----

    /**
     * A page of the layout confirmed a fact of $kind: kept with its value, or confirmed again
     * (the same value) or replaced (another value).
     */
    public function noteFact(string $host, string $layout, string $kind, mixed $value, string $source, string $page, ?int $now = null): void
    {
        if (!in_array($kind, self::FACT_KINDS, true)) {
            throw new \InvalidArgumentException("unknown site fact kind: {$kind}");
        }
        $now ??= Clock::now();
        $this->changeRule($host, $layout, 'facts', $kind, function (?array $r) use ($value, $source, $page, $now): array {
            $same = $r !== null && ($r['value'] ?? null) == $value;
            $meta = $same ? (array) $r['meta'] : $this->meta($source, [], $now);
            return ['value' => $value, 'meta' => $this->confirmed($meta, $page, $now)];
        });
    }

    /** The layout's fact of $kind, while it has not expired. @return ?array{value: mixed, meta: array<string,mixed>} */
    public function fact(string $host, string $layout, string $kind, ?int $now = null): ?array
    {
        $r = $this->rule($host, $layout, 'facts', $kind);
        return $r !== null && self::live($r, $now ?? Clock::now()) ? $r : null;
    }

    public function forgetFact(string $host, string $layout, string $kind): void
    {
        $this->changeRule($host, $layout, 'facts', $kind, static fn(?array $r): ?array => null);
    }

    // ---- recipes ----

    /**
     * A recipe induced and accepted on $pages (or published): it replaces the layout's recipe for
     * that page kind, verified now. Failures within the expiry are carried over.
     *
     * @param array{rules: array<string, array<string,mixed>>, block?: ?string, fingerprint?: string, empty?: list<string>} $recipe
     * @param list<string> $pages
     */
    public function saveRecipe(string $host, string $layout, string $mode, array $recipe, array $pages, ?int $now = null, string $source = 'learned', ?int $expiryDays = null): void
    {
        $now ??= Clock::now();
        $days = $expiryDays ?? $this->expiryDays;
        $this->changeRule($host, $layout, 'recipes', $mode, function (?array $r) use ($recipe, $pages, $now, $source, $days): array {
            $meta = $this->meta($source, $pages, $now, $days);
            $meta['failures'] = self::failuresOf((array) ($r['meta'] ?? []), $now, $days);
            if ($meta['failures'] > 0) {
                $meta['failed_at'] = (int) $r['meta']['failed_at'];
            }
            $meta['learned_at'] = $now;
            $meta['confidence'] = self::confidence($meta);
            return ['rules' => (array) ($recipe['rules'] ?? []), 'block' => $recipe['block'] ?? null, 'block_path' => (string) ($recipe['block_path'] ?? ''),
                'fingerprint' => (string) ($recipe['fingerprint'] ?? ''),
                'empty' => array_values((array) ($recipe['empty'] ?? [])), 'meta' => $meta];
        });
    }

    /**
     * The layout's recipe for a page kind, while it is active and not expired.
     *
     * @return ?array{rules: array<string, array<string,mixed>>, block: ?string, fingerprint: string, empty: list<string>, meta: array<string,mixed>}
     */
    public function recipe(string $host, string $layout, string $mode, ?int $now = null): ?array
    {
        $r = $this->rule($host, $layout, 'recipes', $mode);
        if ($r === null || !is_array($r['rules'] ?? null) || !empty($r['meta']['dropped_at']) || !self::live($r, $now ?? Clock::now())) {
            return null;
        }
        return $r + ['block' => null, 'block_path' => '', 'fingerprint' => '', 'empty' => []];
    }

    /** Failures of the layout's recipes for a page kind within the expiry (kept when a recipe is dropped, forgotten after). */
    public function recipeFailures(string $host, string $layout, string $mode, ?int $now = null, ?int $expiryDays = null): int
    {
        return self::failuresOf((array) ($this->rule($host, $layout, 'recipes', $mode)['meta'] ?? []), $now ?? Clock::now(), $expiryDays ?? $this->expiryDays);
    }

    /**
     * Pages read with the layout's recipe (one write for a batch): counted, kept as read by it
     * on the host (recipe_reads) and as unchecked since its last agreeing spot check.
     *
     * @param list<string> $pages
     */
    public function noteRecipeReads(string $host, string $layout, string $mode, array $pages, ?int $now = null): void
    {
        if ($pages === [] || self::bare($host) === '') {
            return;
        }
        $now ??= Clock::now();
        $bare = self::bare($host);
        $this->change(static function (array $all) use ($bare, $layout, $mode, $pages, $now): array {
            $r = $all['hosts'][$bare]['layouts'][$layout]['recipes'][$mode] ?? null;
            if (!is_array($r) || !is_array($r['rules'] ?? null) || !empty($r['meta']['dropped_at'])) {
                return $all;
            }
            $r['meta']['uses'] = (int) ($r['meta']['uses'] ?? 0) + count($pages);
            $r['meta']['unchecked'] = array_slice(array_values(array_unique([...(array) ($r['meta']['unchecked'] ?? []), ...$pages])), -self::RECIPE_READS);
            $all['hosts'][$bare]['layouts'][$layout]['recipes'][$mode] = $r;
            $reads = (array) ($all['hosts'][$bare]['recipe_reads'] ?? []);
            foreach ($pages as $p) {
                unset($reads[$p]);
                $reads[$p] = ['layout' => $layout, 'mode' => $mode, 'at' => $now];
            }
            $all['hosts'][$bare]['recipe_reads'] = array_slice($reads, -self::RECIPE_READS, null, true);
            return $all;
        });
    }

    /** The layout and page kind of the recipe that read $url on the host, or null. @return ?array{layout: string, mode: string, at: int} */
    public function recipeReadOf(string $host, string $url): ?array
    {
        $r = $this->read()['hosts'][self::bare($host)]['recipe_reads'][$url] ?? null;
        return is_array($r) ? ['layout' => (string) $r['layout'], 'mode' => (string) $r['mode'], 'at' => (int) ($r['at'] ?? 0)] : null;
    }

    /**
     * A check of the recipe: a spot check (the reading LLM read a page the recipe read too), or a
     * user's mark on a value it read. Agreeing, the recipe is verified again (its confidence
     * grows, its expiry moves, its unchecked pages are cleared). Otherwise its failure is counted
     * and, once there are $dropAfter failures within the expiry, it is dropped: the layout goes
     * back to the LLM until a recipe is learned again.
     *
     * @return list<string> on a failure, the pages the recipe read since its last agreeing check (to flag)
     */
    public function noteRecipeCheck(string $host, string $layout, string $mode, bool $agreed, string $page, ?int $now = null, ?int $expiryDays = null, int $dropAfter = 1): array
    {
        $now ??= Clock::now();
        $days = $expiryDays ?? $this->expiryDays;
        $suspects = [];
        $this->changeRule($host, $layout, 'recipes', $mode, function (?array $r) use ($agreed, $page, $now, $days, $dropAfter, &$suspects): ?array {
            if ($r === null) {
                return null;
            }
            $m = (array) ($r['meta'] ?? []);
            $m['checks'] = (int) ($m['checks'] ?? 0) + 1;
            if ($agreed) {
                $m['agreed'] = (int) ($m['agreed'] ?? 0) + 1;
                $m['unchecked'] = [];
                $r['meta'] = $this->confirmed($m, $page, $now, $days);
            } else {
                $suspects = array_values(array_unique([...(array) ($m['unchecked'] ?? []), ...($page !== '' ? [$page] : [])]));
                $m['unchecked'] = [];
                $m['failures'] = self::failuresOf($m, $now, $days) + 1;
                $m['failed_at'] = $now;
                if ($m['failures'] >= max(1, $dropAfter)) {
                    $m['dropped_at'] = $now;
                }
                $r['meta'] = $m;
            }
            $r['meta']['confidence'] = self::confidence($r['meta']);
            return $r;
        });
        return $suspects;
    }

    /**
     * The active recipes in Ujeebu's recipe schema (app/Config/knowledge/ujeebu/recipes.json, one
     * entry per host, layout and page kind, with its CSS `extract_rules`, and the fields read by a
     * JSON-LD key path in `structured_rules`), for the recipe pipeline:
     * written, never uploaded. Selectors and site-level metadata only, never a page or a value.
     *
     * @return array{version: string, count: int, recipes: list<array<string,mixed>>}
     */
    public function export(?int $now = null): array
    {
        $now ??= Clock::now();
        $out = [];
        foreach ((array) ($this->read()['hosts'] ?? []) as $host => $h) {
            foreach ((array) ($h['layouts'] ?? []) as $layout => $l) {
                foreach ((array) ($l['recipes'] ?? []) as $mode => $_) {
                    $r = $this->recipe((string) $host, (string) $layout, (string) $mode, $now);
                    if ($r === null || $r['rules'] === []) {
                        continue;
                    }
                    $out[] = self::ujeebuRecipe((string) $host, (string) $layout, (string) $mode, $r);
                }
            }
        }
        return ['version' => 'ujb.recipes/v1', 'count' => count($out), 'recipes' => $out];
    }

    /** @param array{rules: array<string, array<string,mixed>>, meta: array<string,mixed>} $r */
    private static function ujeebuRecipe(string $host, string $layout, string $mode, array $r): array
    {
        $rules = [];
        $structured = [];
        foreach ($r['rules'] as $kind => $rule) {
            $name = (string) ($rule['field'] ?? $kind);
            if (($rule['type'] ?? '') === 'jsonld') {
                $structured[$name] = ['source' => 'json-ld', 'path' => (string) ($rule['path'] ?? '')];
            } else {
                $rules[$name] = array_intersect_key($rule, array_flip(['selector', 'type', 'attribute']));
            }
        }
        if (($r['block'] ?? null) !== null && $rules !== []) {
            // The CSS rules are read inside the entity's block, as Ujeebu's nested rules are.
            $rules = ['entity' => ['selector' => (string) $r['block'], 'type' => 'obj', 'children' => $rules]];
        }
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($host . $layout));
        // The layout's generalised segments ({id}, {slug}; `*` in layouts kept before they were told apart) as url_pattern placeholders.
        $pattern = 'https://' . $host . str_replace('*', '{slug}', $layout);
        return [
            'recipe' => trim((string) $slug, '-') . '/' . ($mode === 'record' ? 'detail' : 'listing'),
            'domain' => $host,
            'page_type' => $mode === 'record' ? 'detail' : 'listing',
            'url_pattern' => $pattern,
            'fields' => array_values(array_unique([...array_keys((array) ($rules['entity']['children'] ?? $rules)), ...array_keys($structured)])),
            'settings' => ['js' => true],
            'extract_rules' => $rules !== [] ? $rules : new \stdClass(),
            // Values read from the page's JSON-LD by key path, which CSS extract rules cannot express.
            'structured_rules' => $structured !== [] ? $structured : new \stdClass(),
            'source' => (string) ($r['meta']['source'] ?? 'learned'),
            'confidence' => (float) ($r['meta']['confidence'] ?? 0),
            'last_verified' => gmdate('Y-m-d\TH:i:s\Z', (int) ($r['meta']['last_verified'] ?? 0)),
        ];
    }

    // ---- metadata ----

    /** @param list<string> $pages */
    private function meta(string $source, array $pages, int $now, ?int $days = null): array
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException("unknown rule source: {$source}");
        }
        $m = ['source' => $source, 'confirmed_on' => array_slice(array_values(array_unique($pages)), -self::CONFIRMED_PAGES),
            'last_verified' => $now, 'expires_at' => $now + ($days ?? $this->expiryDays) * 86400, 'failures' => 0];
        $m['confidence'] = self::confidence($m);
        return $m;
    }

    private function confirmed(array $m, string $page, int $now, ?int $days = null): array
    {
        if ($page !== '') {
            $pages = array_values(array_diff((array) ($m['confirmed_on'] ?? []), [$page]));
            $pages[] = $page;
            $m['confirmed_on'] = array_slice($pages, -self::CONFIRMED_PAGES);
        }
        $m['last_verified'] = $now;
        $m['expires_at'] = $now + ($days ?? $this->expiryDays) * 86400;
        $m['confidence'] = self::confidence($m);
        return $m;
    }

    /** Failures within the expiry: older ones are forgotten. */
    private static function failuresOf(array $m, int $now, int $days): int
    {
        $at = (int) ($m['failed_at'] ?? $m['dropped_at'] ?? 0);
        return $at > 0 && $now - $at > $days * 86400 ? 0 : (int) ($m['failures'] ?? 0);
    }

    /**
     * Agreeing evidence over all of it, smoothed (Laplace): the pages a rule was confirmed on
     * and its agreeing checks against its failures.
     */
    private static function confidence(array $m): float
    {
        $good = count((array) ($m['confirmed_on'] ?? [])) + (int) ($m['agreed'] ?? 0);
        $bad = (int) ($m['failures'] ?? 0);
        return round(($good + 1) / ($good + $bad + 2), 3);
    }

    private static function live(array $rule, int $now): bool
    {
        return (int) ($rule['meta']['expires_at'] ?? 0) >= $now;
    }

    // ---- storage ----

    /**
     * A layout's rule; one kept under the layout's earlier key (PageLayout::legacy, the `*`
     * scheme) when there is none under its own and the migration could not recompute that key.
     *
     * @return ?array<string,mixed>
     */
    private function rule(string $host, string $layout, string $section, string $key): ?array
    {
        $layouts = (array) ($this->read()['hosts'][self::bare($host)]['layouts'] ?? []);
        $r = $layouts[$layout][$section][$key] ?? $layouts[PageLayout::legacy($layout)][$section][$key] ?? null;
        return is_array($r) ? $r : null;
    }

    /** The whole store as kept (a migration reads it). @return array<string,mixed> */
    public function raw(): array
    {
        return $this->read();
    }

    /** Change the whole store under its lock (a migration). @param callable(array):array $fn */
    public function transform(callable $fn): void
    {
        $this->change($fn);
    }

    /** @param callable(?array):?array $fn the rule, changed (null removes it) */
    private function changeRule(string $host, string $layout, string $section, string $key, callable $fn): void
    {
        $host = self::bare($host);
        if ($host === '' || $layout === '') {
            return;
        }
        $this->change(static function (array $all) use ($host, $layout, $section, $key, $fn): array {
            $cur = $all['hosts'][$host]['layouts'][$layout][$section][$key] ?? null;
            $new = $fn(is_array($cur) ? $cur : null);
            if ($new === null) {
                unset($all['hosts'][$host]['layouts'][$layout][$section][$key]);
            } else {
                $all['hosts'][$host]['layouts'][$layout][$section][$key] = $new;
            }
            return $all;
        });
    }

    /** @return array<string,mixed> */
    private function read(): array
    {
        if ($this->file === null) {
            return $this->memory;
        }
        $all = $this->load();
        if ($this->legacyDue($all) !== null) {
            if (!$this->change(static fn(array $a): array => $a, false)) {
                // The lock is busy: read with the earlier file's facts, write nothing.
                $this->importLegacy($all);
                return $all;
            }
            return $this->load();
        }
        return $all;
    }

    /** @return array<string,mixed> */
    private function load(): array
    {
        $empty = ['version' => 1, 'hosts' => []];
        if (!is_file((string) $this->file)) {
            return $empty;
        }
        try {
            $all = AtomicFile::readJson((string) $this->file);
        } catch (\RuntimeException) {
            return $empty;   // a corrupt store only costs what was learned
        }
        return ['version' => 1, 'hosts' => (array) ($all['hosts'] ?? [])]
            + array_intersect_key($all, ['imported' => 1, 'facts_at' => 1, 'layout_keys' => 1, 'search_types' => 1, 'productive' => 1, 'productive_terms' => 1, 'productive_subjects' => 1, 'tools' => 1]);
    }

    /**
     * Change the whole store under its lock. $wait false: give up at once when the lock is busy.
     *
     * @param callable(array):array $fn the whole store, changed
     * @return bool whether the lock was taken
     */
    private function change(callable $fn, bool $wait = true): bool
    {
        if ($this->file === null) {
            $this->memory = $fn($this->memory);
            return true;
        }
        $h = @fopen($this->file . '.lock', 'ce');
        if ($h === false || !flock($h, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            if ($h !== false) {
                fclose($h);
            }
            return false;   // what a pass learned is a hint: never worth failing it
        }
        try {
            $all = $this->load();
            $this->importLegacy($all);
            AtomicFile::writeJson((string) $this->file, $fn($all));
        } catch (\Throwable) {
            // as above
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return true;
    }

    /**
     * The earlier host knowledge file's sha1 when it is due for import: not the one last imported,
     * and not older than the facts. Null otherwise.
     */
    private function legacyDue(array $all): ?string
    {
        if ($this->legacyFile === null || !is_file($this->legacyFile)) {
            return null;
        }
        $sha = (string) @sha1_file($this->legacyFile);
        if ($sha === '' || $sha === ($all['imported']['sha1'] ?? null)) {
            return null;
        }
        clearstatcache(true, $this->legacyFile);
        return (int) @filemtime($this->legacyFile) >= (int) ($all['facts_at'] ?? 0) ? $sha : null;
    }

    /** A host knowledge file of the earlier form, when due, replaces the host facts and is marked imported. */
    private function importLegacy(array &$all): void
    {
        $sha = $this->legacyDue($all);
        if ($sha === null) {
            return;
        }
        try {
            $hosts = AtomicFile::readJson((string) $this->legacyFile);
        } catch (\RuntimeException) {
            $hosts = [];
        }
        foreach (array_keys((array) $all['hosts']) as $host) {
            unset($all['hosts'][$host]['facts']);
        }
        foreach ($hosts as $host => $facts) {
            if (is_array($facts)) {
                $all['hosts'][self::bare((string) $host)]['facts'] = $facts;
            }
        }
        $all['imported'] = ['sha1' => $sha, 'at' => Clock::now()];
    }
}
