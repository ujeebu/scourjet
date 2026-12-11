<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Entity\{EntityType, SchemaFields};

use App\Lib\Harvester\Enrich\PageLinks;
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Extract\StructuredData;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Engine\Thresholds;

/**
 * Reads a page in the cheapest way that works:
 *  1. structured data (JSON-LD) on a page already fetched — no call at all;
 *  2. the site's Ujeebu recipe whose url_pattern matches (most specific wins), with its settings;
 *  3. the page as markdown (js when the site guide or a failed plain attempt says so) + LLM
 *     extraction against the schema. Without a markdown source the page HTML is fetched instead,
 *     and its structured data is tried before the LLM.
 * A listing whose markdown rows lack contact details is re-read once from the page HTML (hidden
 * content, tel:/mailto: targets and links kept); when that gives more contact details, or as
 * many and more of the entries' own page links (which a detail read needs), that host then goes
 * straight to HTML. Likewise a record read (a detail page) whose markdown gives none of the
 * fields the caller wants (hints `want`) is re-read from the page HTML at once (the same page);
 * when that gives one, the host's records go straight to HTML. This is decided per field: a field
 * the HTML didn't give on HTML_RECORD_TRIES of a host's pages (counted across passes with the
 * saved pages) isn't looked for there any more. Both step-ups are kept with the saved pages, like
 * js and proxy ones, so later passes and searches start there. A detail page read from its HTML
 * goes to its layout's learned recipe first (LayoutRecipes, useRecipes): when the recipe reads
 * it, no LLM call is made (`via` learned-recipe); the LLM's reads of the layout teach and
 * spot-check it.
 * Ujeebu's /extract is never used: it extracts articles only.
 */
final class UjeebuPageReader implements PageReader
{
    /** Keys of a recipe answer that may hold the next listing page. */
    private const NEXT_KEYS = ['next_url', 'next_page', 'next', 'next_link', 'next_page_url'];

    /** /markdown proxy_type of the step-up on an unknown host (the API's default is the basic rotating tier). */
    private const STEP_UP_PROXY = 'advanced';
    /**
     * Router mode only (Ujeebu's render router picks the route, proxy_type does not): a block or a failed render on a
     * host that would have been stepped up gets one plain retry, with no proxy_type. false: that block is final.
     */
    public const ROUTER_RETRY_ON_BLOCK = true;
    /** Router mode: unrecovered retries in a row on one host before it is not retried again in the pass (blocked, or unreadable). */
    public const ROUTER_MAX_UNRECOVERED = 2;
    /** @var array<string,array{tried:int,recovered:int,streak:int}> router mode, per host in this pass: retries tried, recovered, and unrecovered in a row */
    private array $routerRetries = [];
    /** @var array<string,true> router mode: hosts whose retry notice was already given in this pass */
    private array $routerNoticed = [];
    /** @var array<string,true> hosts whose plain markdown call failed: later pages go with js */
    private array $jsHosts = [];
    /** @var array<string,true> unknown hosts that blocked or failed to render: later pages go with a stronger proxy */
    private array $proxyHosts = [];
    /**
     * @var array<string,true> hosts that blocked a read on the stronger proxy too, in this pass: no further read
     * of them is paid for in it. A host the saved pages remember as blocked (an earlier pass) gets one read, with no step-up.
     */
    private array $blockedHosts = [];
    /** @var array<string,true> hosts the saved pages remember as blocked: their one read this pass is not stepped up */
    private array $knownBlocked = [];
    /** @var array<string,true> hosts whose markdown hides contact details: their listings are read from the page HTML */
    private array $htmlHosts = [];
    /** @var array<string,true> hosts already tried from HTML without gain: not tried again */
    private array $htmlTried = [];
    /** @var array<string,true> hosts whose detail pages' markdown hides the wanted fields: their records are read from the page HTML */
    private array $htmlRecordHosts = [];
    /** @var array<string,int> "host field" => detail pages read from HTML that didn't give the field (without saved pages) */
    private array $htmlNoGain = [];
    /** Detail pages of a host read from HTML without giving a field before that field isn't looked for there any more (kept across passes). */
    public const HTML_RECORD_TRIES = 3;
    /** @var list<string> visible events of the current read (e.g. a proxy step-up) */
    private array $notices = [];
    /**
     * The parked switch of the read retries: a read that failed for a passing reason (TransientFailure) is read again once
     * after a pause, and a rendered page that is a JavaScript app's shell (AppShell) once with a wait.
     */
    public const RETRIES_SWITCH = 'read_retries';
    /** tryMarkdown()'s failure kind of a passing failure (with the retries on). */
    private const PASSING = 'passing';
    /** @var array<string,true> hosts whose read again after a passing failure was said, in this pass (one notice per host) */
    private array $retryNoticed = [];
    /** @var array<string,true> hosts whose read again with a wait was said, in this pass (one notice per host) */
    private array $shellNoticed = [];
    /** @var array<string,array<string,int|string>> hosts whose app shell rendered with a wait: their pages start with it (its options), in this pass */
    private array $waitHosts = [];
    /** @var array<string,true> hosts whose read with a wait was still a shell: no page of theirs is read with one again in this pass */
    private array $shellHosts = [];
    /** @var ?callable(int):void the pause before a retry, in ms (null: the process sleeps, except in an offline replay) */
    private $pause = null;
    /** @var int chunks the current read split its text into (1 when it fit one call) */
    private int $chunks = 1;
    /** @var ?callable():bool the current read's stop check (budget or deadline), from hints['stop'] */
    private $stop = null;
    /** What one row of the search is, for the read in progress (hints `entity`; '' when not said). */
    private string $entity = '';
    /** @var ?array{word: string, subject: string} the relation whose users the rows are, for the read in progress (hints `relation`, buyer_sources) */
    private ?array $relation = null;
    /** The search's saved pages: a fresh copy is read instead of paying for the page again. */
    private ?PageCache $cache = null;
    /** Whether the current read fetched anything from a provider (false: it was read from saved copies). */
    private bool $fetched = false;
    /** The layouts' learned recipes: a detail page read from its HTML goes to its layout's recipe before the LLM (null: always the LLM). */
    private ?LayoutRecipes $recipes = null;
    /** Whether the current read was answered by a learned recipe (no LLM call). */
    private bool $byRecipe = false;
    /** @var list<string> the fields the current read took from the page's own structured data (traced there, not in its text) */
    private array $ownData = [];
    /** The language of the page the current read read, when it is none of the search's (hints `languages`): its values are noted so. */
    private ?string $pageLang = null;

    /** Read through the search's page cache (null: every page is fetched). */
    public function useCache(?PageCache $cache): void
    {
        $this->cache = $cache;
    }

    /** The country each page is read from (PageCountry), sent with its calls and kept in its saved copies' keys (null: none). */
    private ?PageCountry $country = null;

    public function useCountry(?PageCountry $country): void
    {
        $this->country = $country;
    }

    public function useRecipes(?LayoutRecipes $recipes): void
    {
        $this->recipes = $recipes;
    }

    /** The pause before a read is tried again (ms; a test records it instead of sleeping). @param ?callable(int):void $pause */
    public function usePause(?callable $pause): void
    {
        $this->pause = $pause;
    }

    public function __construct(
        private readonly ?PageSource $pages,
        private readonly ?UjeebuKnowledge $knowledge,
        private readonly ?LlmExtractor $llm,
        private readonly RecipeFieldMapper $mapper,
        private readonly ?ScrapeProvider $scrape = null,
        private readonly ?CostMeter $meter = null,
        /** The run's LLM spend: once its cap is reached, no page is fetched for the reading LLM. */
        private readonly ?LlmMeter $llmMeter = null,
        /** Most chunks read from one long page (reading.max_chunks). */
        private readonly int $maxChunks = 8,
        /** Ujeebu's render router is on (ujeebu.router_mode): no automatic proxy_type step-up, hosts are not remembered as stepped up. */
        private readonly bool $routerMode = false,
    ) {}

    /**
     * A page that ran a worker out of memory twice in this search is not read (PageInProgress):
     * the read fails, as a page that could not be read does. While a page is read it is the
     * page in progress, so a worker that dies on it can say which page it was.
     */
    public function read(string $url, array $schema, string $mode, array $hints = []): array
    {
        if (PageInProgress::skip($url)) {
            throw new \RuntimeException('not read: this page ran out of memory twice before');
        }
        PageInProgress::enter($url);
        try {
            return $this->readPage($url, $schema, $mode, $hints);
        } finally {
            PageInProgress::leave();
        }
    }

    private function readPage(string $url, array $schema, string $mode, array $hints = []): array
    {
        $start = $this->meter?->total() ?? 0;
        $this->notices = [];
        $this->chunks = 1;
        $this->fetched = false;
        $this->byRecipe = false;
        $this->ownData = [];
        $this->pageLang = null;
        $this->stop = is_callable($hints['stop'] ?? null) ? $hints['stop'] : null;
        $this->entity = is_string($hints['entity'] ?? null) ? trim($hints['entity']) : '';
        // The rows are users or buyers of a subject (buyer_sources, parked): the reader quotes each one's evidence.
        $this->relation = is_array($hints['relation'] ?? null) && trim((string) ($hints['relation']['subject'] ?? '')) !== ''
            ? ['word' => trim((string) ($hints['relation']['word'] ?? '')), 'subject' => trim((string) $hints['relation']['subject'])] : null;
        $this->recallHost(strtolower((string) parse_url($url, PHP_URL_HOST)));
        $errors = [];
        $html = is_string($hints['html'] ?? null) ? $hints['html'] : null;

        if ($html !== null && $html !== '') {
            $entries = $this->structured($html, $schema, $mode);
            if ($entries !== []) {
                return $this->result($entries, $mode, 'structured', $start, null, self::htmlTitle($html), $html, $errors);
            }
        }

        if (is_string($hints['page_html'] ?? null)) {
            // The page as another fetch left it (a page reveal): read as it is, never fetched again.
            return $this->readGiven($url, $hints['page_html'], $schema, $mode, $hints, $start, $errors);
        }

        // Extra request settings for the host's access policy (e.g. auto_proxy), sent on every call; with them the country
        // the page is read from when it needs one (PageCountry), which also keys its saved copies (optionKey): a copy read
        // from one country is never served as another's, and a page that needs none keeps the keys it always had.
        $extra = is_array($hints['settings'] ?? null) ? $hints['settings'] : [];
        $extra = $this->country?->apply($url, $extra) ?? $extra;
        $recipe = $this->recipe($url, $hints);
        if ($recipe !== null && $this->pages !== null) {
            try {
                [$out, $cachedRecipe] = $this->cachedRecipe($url, $recipe, array_merge($recipe->settings, $extra));
                $entries = $this->mapper->map($recipe, $out, $schema, $mode);
                $items = count(RecipeFieldMapper::items($recipe, $out, $mode));
                // Items of another kind than one row of the search (videos for a search of channels)
                // make no rows: the page is read for the search's own entries instead.
                $kind = RecipeFieldMapper::itemsKey($recipe, $out, $mode) ?? '';
                $entity = is_string($hints['entity'] ?? null) ? trim($hints['entity']) : '';
                if ($items > 0 && !EntityType::same($kind, $entity, array_map('strval', (array) ($hints['entity_terms'] ?? [])))) {
                    $errors[] = ['stage' => 'recipe', 'error' => "recipe {$recipe->name} lists {$kind}, not {$entity}: its items make no rows"];
                    // Each item's own page names the entity it belongs to: those pages are followed, the list makes no rows.
                    $follow = self::itemLinks(RecipeFieldMapper::items($recipe, $out, $mode), $url);
                    if ($follow !== []) {
                        $credits = $cachedRecipe ? 0 : ($this->meter !== null ? null : $recipe->credits);
                        return ['follow' => $follow] + $this->result([], $mode, 'recipe', $start, null, null, null, $errors, $recipe->pageType, $credits);
                    }
                    $entries = [];
                    $items = -1;
                }
                if ($items >= 0 && ($entries !== [] || $items === 0)) {
                    // An answer with no items is final (an empty page, or the end of the list).
                    $credits = $cachedRecipe ? 0 : ($this->meter !== null ? null : $recipe->credits);
                    $answered = $this->result($entries, $mode, 'recipe', $start, self::nextUrl($out, $url), null, null, $errors, $recipe->pageType, $credits);
                    return $mode === 'record' && $entries !== [] ? $this->pastRecipe($url, $schema, $hints, $answered, $start) : $answered;
                }
                // Items came back but none fit the schema: the page itself may still hold the data.
                if ($items > 0) { $errors[] = ['stage' => 'recipe', 'error' => "recipe {$recipe->name}: {$items} items, none mapped to the schema"]; }
            } catch (\Throwable $e) {
                $errors[] = ['stage' => 'recipe', 'error' => $recipe->name . ': ' . $e->getMessage()];
            }
        }

        if (!empty($hints['recipe_only'])) {
            return $this->result([], $mode, 'none', $start, null, null, null, $errors, null);
        }

        // An article-shaped row read on its own page (hint `article`: the tool policy's /extract match): the article's own
        // text, title, author and date through /extract, read by the AI; the page's markdown only when it is no article.
        $articles = $this->pages instanceof \App\Lib\Harvester\Provider\ArticleSource ? $this->pages
            : ($this->pages instanceof \App\Lib\Harvester\Provider\FallbackPageSource ? $this->pages->articles() : null);
        if ($mode === 'record' && !empty($hints['article']) && $articles !== null && $this->llm !== null && !$this->llmMeter?->overBudget()) {
            try {
                $a = $articles->article($url);
                if ($a !== null) {
                    $entries = $this->chunked($url, $a['text'], 'record', array_keys(RecipeFieldMapper::fields($schema)), $schema);
                    if ($entries !== []) {
                        return $this->result($entries, $mode, 'extract-llm', $start, null, $a['title'] !== '' ? $a['title'] : null, null, $errors, 'detail', null, $a['text']);
                    }
                }
            } catch (\Throwable $e) {
                $errors[] = ['stage' => 'extract', 'error' => $e->getMessage()];
            }
        }
        if ($this->llm === null) {
            throw new \RuntimeException(self::failure($errors, 'no LLM configured to read the page'));
        }
        if ($this->llmMeter?->overBudget()) {
            // The LLM could not read what we fetch: don't pay for the page.
            return ['stopped' => 'llm_budget'] + $this->result([], $mode, 'none', $start, null, null, null, $errors, null);
        }

        // A page whose address names another language than the search's ("/es/blog/..." for a
        // search in English) is read in the search's language instead when it has its own version
        // in it: one its HTML declares (hreflang), or the same address without the language that
        // answers in the search's language (its own lang). Never an address the page does not
        // declare or that does not answer so; without one the page is read as it is, its language
        // noted on its values (`lang`).
        $languages = array_values(array_filter(array_map(static fn($l): string => is_scalar($l) ? PageLanguage::primary((string) $l) : '', (array) ($hints['languages'] ?? []))));
        $named = $languages !== [] && !isset($hints['version_of']) && $this->scrape !== null ? PageLanguage::ofAddress($url) : null;
        if ($named !== null && !in_array($named, $languages, true)) {
            [$version, $lang] = $this->versionIn($url, $languages, $extra, $errors);
            if ($version !== null) {
                $notices = $this->notices;
                $paid = $this->fetched;
                try {
                    $r = $this->readPage($version[1], $schema, $mode, ['version_of' => $url] + $hints);
                    $r['read_url'] = $version[1];
                    $r['notices'] = [...$notices, "Read {$version[1]} instead of {$url}: the page's own version in the search's language ({$version[0]}; the page is in {$lang})", ...(array) $r['notices']];
                    $r['fetched'] = ($r['fetched'] ?? false) || $paid;
                    if ($this->meter !== null && !isset($r['stopped'])) { $r['credits'] = max(0, $this->meter->total() - $start); }
                    return $r;
                } catch (\Throwable $e) {
                    // Its version could not be read: the page is read as it is.
                    $errors[] = ['stage' => 'version', 'error' => $version[1] . ': ' . $e->getMessage()];
                    [$this->notices, $this->fetched] = [$notices, $paid];
                }
            }
            $this->pageLang = in_array($lang, $languages, true) ? null : $lang;
        }

        $fields = array_keys(RecipeFieldMapper::fields($schema));
        $title = null;
        $fetched = null;
        $via = 'markdown-llm';
        $entries = null;
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        // A listing read again for its entries' links to their own pages (hints['links']): read
        // from the page HTML, which keeps them, and never from a saved copy without them.
        $keepLinks = $mode === 'listing' && !empty($hints['links']);
        try {
            if ($this->pages !== null) {
                if ($mode === 'record' && $this->scrape !== null && isset($this->htmlRecordHosts[$host])) {
                    // This host's detail pages hid the wanted fields in their text view.
                    [$entries, $text, $fetched] = $this->readFromHtml($url, $fields, $extra, $schema, $host, 'record');
                    $title = self::htmlTitle($fetched);
                    $via = 'html-llm';
                } elseif ($mode === 'listing' && $this->scrape !== null && (isset($this->htmlHosts[$host]) || $keepLinks)) {
                    // This host's markdown hid contact details on an earlier page: no second payment.
                    [$entries, $text, $fetched] = $this->readFromHtml($url, $fields, $extra, $schema, null, 'listing', $keepLinks);
                    $title = self::htmlTitle($fetched);
                    $via = 'html-llm';
                } else {
                    // A listing is read for every entry's contact details, which the filtered markdown drops,
                    // and, when a url column is to be filled, with the page's links, which it drops too.
                    $listingOpts = ['prefer_full_markdown' => true] + (in_array('url', SchemaFields::types($schema), true) ? ['with_links' => true] : []);
                    // A record read for the page's own links too (hints['site_links']: an entity's home page, whose links lead
                    // to the page an empty column is on, Engine\Fill\ColumnFill): its full markdown with its link list, which
                    // the filtered one drops (the same /markdown answer).
                    $recordOpts = $mode === 'record' && !empty($hints['site_links']) ? ['prefer_full_markdown' => true, 'with_links' => true] : [];
                    $text = $this->cachedMarkdown($url, !empty($hints['js']), $mode === 'listing' ? $extra + $listingOpts : $extra + $recordOpts, $keepLinks, $mode);
                    $title = self::markdownTitle($text);
                    if ($mode === 'listing') {
                        $entries = $this->chunked($url, $text, 'listing', $fields, $schema);
                    }
                    $mdChunks = $this->chunks;
                    if ($entries !== null && $this->hidesContacts($entries, $schema) && $this->canTryHtml($host)) {
                        $this->htmlTried[$host] = true;
                        try {
                            [$htmlEntries, $htmlText, $html] = $this->readFromHtml($url, $fields, $extra, $schema, $host);
                            $htmlCells = $this->contactCells($htmlEntries, $schema);
                            $mdCells = $this->contactCells($entries, $schema);
                            $moreLinks = $htmlCells === $mdCells && self::detailLinks($htmlEntries) > self::detailLinks($entries);
                            if ($htmlCells < $mdCells || ($htmlCells === $mdCells && !$moreLinks)) {
                                $this->chunks = $mdChunks;
                            } else {
                                $this->htmlHosts[$host] = true;
                                $this->rememberHost($host);
                                $this->notices[] = "Reading {$host} from the page HTML: its text view hides "
                                    . ($moreLinks ? "the links to its entries' own pages." : 'contact details.');
                                [$entries, $text, $fetched, $title, $via] = [$htmlEntries, $htmlText, $html, self::htmlTitle($html) ?? $title, 'html-llm'];
                            }
                        } catch (\Throwable $e) {
                            $errors[] = ['stage' => 'html', 'error' => $e->getMessage()];
                        }
                    }
                    $want = array_values(array_intersect(array_map('strval', (array) ($hints['want'] ?? [])), $fields));
                    if ($mode === 'record' && $want !== []) {
                        $entries = $this->chunked($url, $text, 'record', $fields, $schema);
                        // Each wanted field the text view lacks is looked for in the page HTML
                        // at once, while that field hasn't come out empty there too often.
                        $tryFor = array_values(array_filter($want, fn(string $f): bool =>
                            !self::hasAny($entries, [$f]) && $this->htmlNoGain($host, $f) < self::HTML_RECORD_TRIES));
                        if ($tryFor !== [] && $this->scrape !== null && !$this->llmMeter?->overBudget()) {
                            $mdChunks = $this->chunks;
                            try {
                                [$htmlEntries, $htmlText, $html] = $this->readFromHtml($url, $fields, $extra, $schema, $host, 'record');
                                $triedHtml = $html;
                                $gained = array_values(array_filter($tryFor, static fn(string $f): bool => self::hasAny($htmlEntries, [$f])));
                                // A website the entity's own record in the page's inline data gives (the address a
                                // "Visit website" button is rendered from) is gained too: the HTML is the copy that
                                // holds it, kept with the read for its own check (Enrich\TargetedReader, Read\InlineRecord).
                                $name = self::identityValue($entries, $schema);
                                foreach (array_diff($tryFor, $gained) as $f) {
                                    if (in_array($f, \App\Lib\Harvester\Entity\Normalizer::websiteFieldNames($schema), true) && $name !== ''
                                        && is_string($html) && InlineRecord::website($html, $name) !== null) {
                                        $gained[] = $f;
                                    }
                                }
                                foreach (array_diff($tryFor, $gained) as $f) {
                                    $this->noteHtmlNoGain($host, $f);
                                }
                                if ($gained !== []) {
                                    $this->htmlRecordHosts[$host] = true;
                                    $this->rememberHost($host);
                                    $this->notices[] = "Reading {$host}'s detail pages from the page HTML: their text view hides " . implode(', ', $gained) . '.';
                                    // The HTML read, with what only the text view gave kept.
                                    $merged = ($htmlEntries[0] ?? []) + array_filter($entries[0] ?? [], [self::class, 'filled']);
                                    [$entries, $text, $fetched, $title, $via] = [[$merged], $htmlText, $html, self::htmlTitle($html) ?? $title, 'html-llm'];
                                } else {
                                    $this->chunks = $mdChunks;
                                }
                            } catch (\Throwable $e) {
                                $errors[] = ['stage' => 'html', 'error' => $e->getMessage()];
                            }
                        }
                    }
                }
                // A requested range's value the entity's own page did not give from the copy read
                // (the filtered markdown drops a dateline) is looked for in the page's full copy,
                // then in its structured data when the page HTML is in hand.
                $ranges = array_values(array_intersect(array_map('strval', (array) ($hints['ranges'] ?? [])), $fields));
                if ($mode === 'record' && $ranges !== []) {
                    $entries ??= $this->chunked($url, $text, 'record', $fields, $schema);
                    [$entries, $text] = $this->rangeValues($url, $entries, $text, $ranges, $via, $fetched ?? $triedHtml ?? null, !empty($hints['js']), $extra, $schema, $fields,
                        array_values(array_intersect(array_map('strval', (array) ($hints['range_fields'] ?? [])), $fields)),
                        array_values(array_intersect(array_map('strval', (array) ($hints['range_years'] ?? [])), $ranges)), empty($hints['ranges_in_hand']));
                }
            } elseif ($this->scrape !== null) {
                // A page read with JavaScript run, as Ujeebu reads it (hosted, and a self-hosted page role that starts on
                // Ujeebu); a page role that starts on the built-in fetcher (Settings\Routing) reads it plainly first, and a page
                // that needs its JavaScript goes on to the JavaScript pages role (Provider\FallbackScrapeProvider, NeedsJavaScript).
                $read = ['js' => empty($hints['js']) && \App\Lib\Settings\Routing::current()?->pagesStartPlain() ? 0 : 1];
                $fetched = $this->cachedHtml($url, $this->country?->apply($url, $read) ?? $read);
                $entries = $this->structured($fetched, $schema, $mode);
                if ($entries !== []) {
                    return $this->result($entries, $mode, 'structured', $start, null, self::htmlTitle($fetched), $fetched, $errors);
                }
                $entries = null;
                $text = LlmExtractor::htmlToText($fetched, $url, $schema);
                $title = self::htmlTitle($fetched);
            } else {
                throw new \RuntimeException('no provider can fetch the page');
            }
            $entries ??= $this->chunked($url, $text, $mode, $fields, $schema);
        } catch (\Throwable $e) {
            // With the retries on, what the read tried on its way (a retry, a wait) reaches the run's events with its failure.
            throw self::retries() ? new ReadFailed(self::failure($errors, $e->getMessage()), $this->notices, $e)
                : new \RuntimeException(self::failure($errors, $e->getMessage()), 0, $e);
        }
        if ($this->pageLang === null && $languages !== [] && is_string($fetched) && ($own = PageLanguage::ofHtml($fetched)) !== null && !in_array($own, $languages, true)) {
            $this->pageLang = $own;   // read from its HTML, which declares another language than the search's
        }
        return $this->result($entries, $mode, $via, $start, null, $title, $fetched, $errors, '', null, $fetched === null || $via === 'html-llm' ? $text : null);
    }

    /**
     * A page HTML handed in (hints `page_html`): its structured data when that holds a wanted
     * field (or none is named), else the page text read by the LLM as an HTML read is (HtmlText,
     * which keeps hidden content and the inline data block), with what the structured data gave
     * kept for a record.
     *
     * @param list<array{stage:string,error:string}> $errors
     */
    private function readGiven(string $url, string $html, array $schema, string $mode, array $hints, int $start, array $errors): array
    {
        $title = self::htmlTitle($html);
        $structured = $html !== '' ? $this->structured($html, $schema, $mode) : [];
        $fields = array_keys(RecipeFieldMapper::fields($schema));
        $want = array_values(array_intersect(array_map('strval', (array) ($hints['want'] ?? [])), $fields));
        if ($structured !== [] && ($want === [] || self::hasAny($structured, $want))) {
            return $this->result($structured, $mode, 'structured', $start, null, $title, $html, $errors);
        }
        if ($this->llm === null || $html === '' || $this->llmMeter?->overBudget()) {
            return $this->result($structured, $mode, $structured !== [] ? 'structured' : 'none', $start, null, $title, $html, $errors);
        }
        $text = HtmlText::from($html, $url, HtmlText::DEFAULT_MAX_CHARS, intdiv($this->llm->maxInputChars(), 2), $schema);
        $entries = $this->chunked($url, $text, $mode, $fields, $schema);
        if ($mode === 'record' && $structured !== []) {
            $entries = [($entries[0] ?? []) + array_filter($structured[0], [self::class, 'filled'])];
        }
        return $this->result($entries, $mode, 'html-llm', $start, null, $title, $html, $errors, '', null, $text);
    }

    /**
     * The page text read by the LLM: in one call when it fits the extractor's input cap, else in
     * overlapping chunks (at most max_chunks), their entries combined and de-duplicated by the
     * identity value. A listing stops early when the LLM budget is spent or the run's stop check
     * is true; a record stops at the first chunk that yields an identity value. Sets $this->chunks
     * to the number of chunks read.
     * @param list<string> $fields
     * @return list<array<string,mixed>>
     */
    private function chunked(string $url, string $text, string $mode, array $fields, array $schema): array
    {
        // The AI reads a listing's entries: the slow part of a page's read, said as it starts (StepStarted).
        if ($mode === 'listing') { \App\Lib\Harvester\Campaign\StepStarted::entries($url); }
        // A page's link list (PageLinkList) is spread over its parts: each part gets its own entries' links.
        [$body, $links] = PageLinkList::split($text);
        $cap = $this->llm->maxInputChars();
        $all = $links === [] || mb_strlen($text) <= $cap ? TextChunker::split($text, $cap)
            : PageLinkList::spread(TextChunker::split($body, max(1, intdiv($cap * 3, 4))), $links);
        $chunks = array_slice($all, 0, max(1, $this->maxChunks));
        if (count($chunks) < count($all)) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            $this->notices[] = 'Read the first ' . count($chunks) . " parts of {$host}'s page; the rest was skipped.";
        }
        $identity = null;
        foreach (RecipeFieldMapper::fields($schema) as $name => $f) {
            if ($f['role'] === 'identity') {
                $identity = $name;
                break;
            }
        }
        // The conditions the request requires of every row (parked: condition_columns): the reader is told each, to answer it as stated.
        $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($schema);
        $entries = [];
        $seen = [];
        $read = 0;
        $this->otherKind = [];
        foreach ($chunks as $i => $chunk) {
            // The first chunk is never gated: read() checked the budget before fetching, and a page
            // that was fetched and paid for is read at least once.
            if ($i > 0 && ($this->llmMeter?->overBudget() || ($this->stop !== null && ($this->stop)()))) {
                $this->notices[] = "Read {$read} of " . count($chunks) . ' parts of a long page: stopped on the budget or deadline.';
                break;
            }
            $read++;
            if ($mode === 'record') {
                $rec = $this->llm->record($chunk, $fields, $url, $this->entity, $conditions, $this->relation);
                $named = $identity === null || self::filled($rec[$identity] ?? null);
                if ($rec !== [] && ($named || $entries === [])) {
                    $entries = [$rec];
                }
                if ($rec !== [] && $named) {
                    break;
                }
                continue;
            }
            foreach ($this->llm->rows($chunk, $fields, $url, $this->entity, $conditions, $this->relation) as $row) {
                // An entry of another kind than one row (a video naming its channel) is followed to its
                // own page, as a recipe list of another kind is: never a row of its own.
                $other = $row['_other_kind'] ?? null;
                unset($row['_other_kind']);
                if (($other === true || (is_string($other) && in_array(strtolower(trim($other)), ['true', 'yes', '1'], true))) && \App\Lib\Harvester\Strictness::on('entity_kind')) {
                    $abs = is_string($row['_detail_url'] ?? null) && trim($row['_detail_url']) !== ''
                        ? (PageLinks::links('[x](' . trim($row['_detail_url']) . ')', '', $url)[0][0] ?? null) : null;
                    if ($abs !== null && !in_array($abs, $this->otherKind, true) && count($this->otherKind) < self::FOLLOW_MAX) { $this->otherKind[] = $abs; }
                    continue;
                }
                $key = $identity !== null && self::filled($row[$identity] ?? null)
                    ? mb_strtolower(trim((string) $row[$identity]))
                    : null;
                if ($key !== null) {
                    // The same entry seen again in the chunk overlap: only a copy whose every
                    // shared field agrees. A namesake with a differing value is another entry,
                    // kept for the entity resolver to decide.
                    $copyOf = null;
                    foreach ($seen[$key] ?? [] as $at) {
                        if (self::overlapCopy($entries[$at], $row)) { $copyOf = $at; break; }
                    }
                    if ($copyOf !== null) {
                        // Fill the kept copy's gaps, and keep the full value of one cut short.
                        foreach ($row as $f => $v) {
                            $cur = $entries[$copyOf][$f] ?? null;
                            if (self::filled($v) && (!self::filled($cur)
                                    || (is_scalar($v) && is_scalar($cur) && mb_strlen(self::norm($v)) > mb_strlen(self::norm($cur))))) {
                                $entries[$copyOf][$f] = $v;
                            }
                        }
                        continue;
                    }
                    $seen[$key][] = count($entries);
                }
                $entries[] = $row;
            }
        }
        $this->chunks = $read;
        return $entries;
    }

    /**
     * Two reads of one entry from overlapping chunks: every field both have agrees, after
     * folding case, spacing and punctuation. A value cut short at a chunk edge agrees with its
     * full form (one is a prefix of the other, at least MIN_PREFIX characters).
     */
    private static function overlapCopy(array $a, array $b): bool
    {
        foreach ($b as $f => $v) {
            $w = $a[$f] ?? null;
            if (!self::filled($v) || !self::filled($w)) { continue; }
            if (!is_scalar($v) || !is_scalar($w)) {
                if ($v != $w) { return false; }
                continue;
            }
            [$x, $y] = [self::norm($v), self::norm($w)];
            if ($x === $y) { continue; }
            [$short, $long] = mb_strlen($x) <= mb_strlen($y) ? [$x, $y] : [$y, $x];
            if (mb_strlen($short) < self::MIN_PREFIX || !str_starts_with($long, $short)) { return false; }
        }
        return true;
    }

    /** Shortest cut-off value still taken as the start of a longer one. */
    private const MIN_PREFIX = 4;

    private static function norm(mixed $v): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim((string) $v)));
    }

    /** @return list<string> hosts whose listings are read from the page HTML (their markdown hides contact details) */
    public function htmlHosts(): array
    {
        return array_keys($this->htmlHosts);
    }

    /** The hint of a read of the page's own text past its recipe (pastRecipe()): no recipe answers it. */
    private const PAST_RECIPE = 'past_recipe';

    /**
     * A record read its site's recipe answered, for the wanted fields (hints `want`) the answer leaves out: a recipe gives
     * what its site's structured data holds (a job post's company, city and dates; a repository's stars and update date),
     * never a job's requirements and salary or a repository's licence, which the page's own text writes. Those fields are
     * read from the page's text (its markdown, then its HTML as any record read: the recipe skipped), the recipe's values
     * kept first; a field the text did not give on HTML_RECORD_TRIES of a host's pages (counted with the saved pages, so
     * across passes) is not looked for past its recipe there again. Battery run 1: 15 Go job posts read on their LinkedIn,
     * RemoteOK and Dice pages gave no requirements, 20 libraries no licence. Without the LLM, or once its budget is spent,
     * the recipe's answer stands.
     *
     * @param array<string,mixed> $answered the recipe's read (result())
     * @return array<string,mixed>
     */
    private function pastRecipe(string $url, array $schema, array $hints, array $answered, int $start): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $fields = array_keys(RecipeFieldMapper::fields($schema));
        $have = is_array($answered['entries'][0] ?? null) ? $answered['entries'][0] : [];
        $missing = array_values(array_filter(array_intersect(array_map('strval', (array) ($hints['want'] ?? [])), $fields),
            fn(string $f): bool => !self::filled($have[$f] ?? null) && $this->recipeNoGain($host, $f) < self::HTML_RECORD_TRIES));
        if ($missing === [] || $this->llm === null || $this->llmMeter?->overBudget() || !empty($hints[self::PAST_RECIPE])) {
            return $answered;
        }
        $notices = $this->notices;
        $fetched = $this->fetched;
        $own = array_keys(array_filter($have, [self::class, 'filled']));
        try {
            $page = $this->readPage($url, $schema, 'record', [self::PAST_RECIPE => true, 'want' => $missing] + $hints);
        } catch (\Throwable $e) {
            $this->notices = $notices;
            $this->fetched = $fetched;
            $answered['errors'][] = ['stage' => 'past_recipe', 'error' => $e->getMessage()];
            return $answered;
        }
        if (!empty($page['stopped'])) {
            $this->notices = $notices;
            return $answered;
        }
        $read = is_array($page['entries'][0] ?? null) ? $page['entries'][0] : [];
        foreach ($missing as $f) {
            if (!self::filled($read[$f] ?? null)) { $this->noteRecipeNoGain($host, $f); }
        }
        // The recipe's values first (the site's own data), the text's for the rest; the recipe's fields traced to it.
        $entry = array_filter($have, [self::class, 'filled']) + $read;
        return ['entries' => [$entry], 'page_type' => $answered['page_type'] ?? 'detail', 'via' => (string) ($page['via'] ?? 'markdown-llm'),
            'credits' => $this->meter !== null ? max(0, $this->meter->total() - $start) : (int) ($answered['credits'] ?? 0) + (int) ($page['credits'] ?? 0),
            'fetched' => $fetched || !empty($page['fetched']), 'notices' => [...$notices, ...(array) ($page['notices'] ?? [])],
            'own_data' => array_values(array_unique([...array_map('strval', (array) ($answered['own_data'] ?? [])), ...$own]))] + $page;
    }

    /** Detail pages of $host whose text, read past their recipe, didn't give $field: kept with the saved pages, so across passes. */
    private function recipeNoGain(string $host, string $field): int
    {
        return $this->cache !== null ? $this->cache->hostCount($host, 'recipe_no_gain:' . $field) : ($this->htmlNoGain[$host . ' recipe ' . $field] ?? 0);
    }

    private function noteRecipeNoGain(string $host, string $field): void
    {
        if ($this->cache !== null) {
            $this->cache->bumpHostCount($host, 'recipe_no_gain:' . $field);
            return;
        }
        $this->htmlNoGain[$host . ' recipe ' . $field] = ($this->htmlNoGain[$host . ' recipe ' . $field] ?? 0) + 1;
    }

    /** Detail pages of $host read from HTML that didn't give $field: kept with the saved pages, so across passes. */
    private function htmlNoGain(string $host, string $field): int
    {
        return $this->cache !== null ? $this->cache->hostCount($host, 'html_no_gain:' . $field) : ($this->htmlNoGain[$host . ' ' . $field] ?? 0);
    }

    private function noteHtmlNoGain(string $host, string $field): void
    {
        if ($this->cache !== null) {
            $this->cache->bumpHostCount($host, 'html_no_gain:' . $field);
            return;
        }
        $this->htmlNoGain[$host . ' ' . $field] = ($this->htmlNoGain[$host . ' ' . $field] ?? 0) + 1;
    }

    /** True when an entry holds one of $fields. @param list<string> $fields */
    private static function hasAny(array $entries, array $fields): bool
    {
        foreach ($entries as $e) {
            foreach ($fields as $f) {
                if (self::filled($e[$f] ?? null)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The HTML re-read costs a scrape and an LLM call: once per host, and only while the LLM budget lasts. */
    private function canTryHtml(string $host): bool
    {
        return $this->scrape !== null && !isset($this->htmlTried[$host]) && !$this->llmMeter?->overBudget();
    }

    /**
     * A record's values for the requested ranges ($ranges: the wanted range columns its read did
     * not give yet), looked for where the copy read may have dropped them: a markdown read with no
     * page HTML in hand looks in the page's full copy (the filtered one drops a dateline), read as a record once more and
     * kept only for those columns, its text then the read's text (the values are traced to it); a
     * read with the page HTML in hand takes the date the page's own entity carries in its structured
     * data (StructuredData::ownDate) for the one date column of the search's ranges (hints
     * `range_fields`), and for a year column of them the read left empty (hints `range_years`) the
     * year of that date. Every other read keeps its copy: the full copy is fetched only for a range
     * value missing, and never for a read that looks only in what it has in hand (hints
     * `ranges_in_hand`: a page followed as an entity's own page).
     *
     * @param list<array<string,mixed>> $entries
     * @param list<string> $ranges
     * @param list<string> $fields
     * @return array{0: list<array<string,mixed>>, 1: string} the entries and the read's text
     */
    private function rangeValues(string $url, array $entries, string $text, array $ranges, string $via, ?string $html, bool $js, array $extra, array $schema, array $fields, array $rangeFields = [], array $years = [], bool $fetch = true): array
    {
        $missing = array_values(array_filter($ranges, static fn(string $f): bool => !self::hasAny($entries, [$f])));
        if ($fetch && $missing !== [] && $via === 'markdown-llm' && ($html === null || $html === '') && $this->llm !== null && !$this->llmMeter?->overBudget()) {
            $chunks = $this->chunks;
            $full = $this->cachedMarkdown($url, $js, $extra + ['prefer_full_markdown' => true]);
            if (trim($full) !== '' && trim($full) !== trim($text) && !PageCache::looksBlocked($full)) {
                $fromFull = $this->chunked($url, $full, 'record', $fields, $schema);
                $gained = array_values(array_filter($missing, static fn(string $f): bool => self::hasAny($fromFull, [$f])));
                if ($gained !== []) {
                    $entries = [($entries[0] ?? []) + array_intersect_key($fromFull[0] ?? [], array_flip($gained))];
                    $text = $full;
                    $missing = array_values(array_diff($missing, $gained));
                } else {
                    $this->chunks = $chunks;
                }
            }
        }
        $types = array_map(static fn(array $f): string => (string) $f['type'], RecipeFieldMapper::fields($schema));
        $dates = array_values(array_filter($rangeFields !== [] ? $rangeFields : $ranges, static fn(string $f): bool => ($types[$f] ?? '') === 'date'));
        $name = self::identityValue($entries, $schema);
        // The date of the entity's own node in the page's structured data (datePublished of an article)
        // wins over the date the reader took (an updated date) for the one date the row lacks.
        if ($html !== null && $html !== '' && count($dates) === 1 && in_array($dates[0], $ranges, true) && $name !== ''
            && ($own = StructuredData::ownDate($html, $name)) !== null) {
            $entry = $entries[0] ?? [];
            $entry[$dates[0]] = preg_match('/^\d{4}-\d{2}-\d{2}(?=T|\s|$)/', $own, $m) ? $m[0] : $own;
            $entries = [$entry];
            $this->ownData[] = $dates[0];
        }
        // A year column under a requested range ($years: RequestRanges::yearFields) the read left empty
        // takes the year of the date the entity's own node carries (a paper's datePublished): never
        // another node's, never a date the page shows elsewhere, never over a year the read gave.
        $missingYears = array_values(array_filter($years, static fn(string $f): bool => !self::hasAny($entries, [$f])));
        if ($missingYears !== [] && $html !== null && $html !== '' && $name !== ''
            && ($own = StructuredData::ownDate($html, $name)) !== null && preg_match('/^((?:1[89]|2[01])\d{2})(?=-|$|T|\s)/', $own, $m)) {
            $entry = $entries[0] ?? [];
            foreach ($missingYears as $f) {
                $entry[$f] = $m[1];
                $this->ownData[] = $f;
            }
            $entries = [$entry];
        }
        return [$entries, $text];
    }

    /** The record's identity value ('' when it has none). @param list<array<string,mixed>> $entries */
    private static function identityValue(array $entries, array $schema): string
    {
        $f = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($schema);
        $v = $f !== null ? ($entries[0][$f] ?? null) : null;
        return is_scalar($v) ? trim((string) $v) : '';
    }

    /**
     * The page HTML (through the scrape provider, with the host's access settings and proxy step-up)
     * as text that keeps hidden content and contact targets, read by the same listing extraction.
     * @param list<string> $fields
     * @return array{0:list<array<string,mixed>>,1:string,2:string} rows, text, html
     */
    private function readFromHtml(string $url, array $fields, array $extra, array $schema, ?string $host = null, string $mode = 'listing', bool $keepLinks = false): array
    {
        $host ??= strtolower((string) parse_url($url, PHP_URL_HOST));
        $opts = ['js' => 1] + $extra;
        if (!$this->routerMode && isset($this->proxyHosts[$host]) && !isset($opts['proxy_type'])) {
            $opts['proxy_type'] = self::STEP_UP_PROXY;
        }
        $html = $this->cachedHtml($url, $opts, $keepLinks);
        // The inline data block stays within the first chunk the LLM reads.
        $text = HtmlText::from($html, $url, HtmlText::DEFAULT_MAX_CHARS, intdiv($this->llm->maxInputChars(), 2), $schema);
        $learned = $this->recipes?->read($url, $html, $schema, $mode);
        if ($learned !== null) {
            // The layout's learned recipe read the page: no LLM call.
            $this->byRecipe = true;
            $this->chunks = 0;
            return [$learned, $text, $html];
        }
        try {
            $entries = $this->chunked($url, $text, $mode, $fields, $schema);
        } catch (\Throwable $e) {
            $this->recipes?->abandon($url);   // no LLM read to check the recipe against
            throw $e;
        }
        $this->recipes?->observe($url, $html, $schema, $mode, $entries);
        return [$entries, $text, $html];
    }

    /** @return list<string> names of the schema fields a contact detail is read into */
    private static function contactFields(array $schema): array
    {
        $out = [];
        foreach (RecipeFieldMapper::fields($schema) as $name => $f) {
            if (in_array($f['type'], ['phone', 'email'], true) || $f['role'] === 'contact'
                || ($f['type'] === 'url' && ($f['role'] === 'website' || strtolower($name) === 'website'))) {
                $out[] = $name;
            }
        }
        return $out;
    }

    private static function filled(mixed $v): bool
    {
        return is_scalar($v) && trim((string) $v) !== '';
    }

    /** Rows that link their own detail page. */
    private static function detailLinks(array $rows): int
    {
        $n = 0;
        foreach ($rows as $row) {
            $n += self::filled($row['_detail_url'] ?? $row['detail_url'] ?? null) ? 1 : 0;
        }
        return $n;
    }

    /** Non-empty contact cells across the rows. */
    private function contactCells(array $rows, array $schema): int
    {
        $n = 0;
        foreach ($rows as $row) {
            foreach (self::contactFields($schema) as $f) {
                $n += self::filled($row[$f] ?? null) ? 1 : 0;
            }
        }
        return $n;
    }

    /** At least 3 rows, a schema with contact fields, and those fields empty on 80% or more of the rows. */
    private function hidesContacts(array $rows, array $schema): bool
    {
        $contact = self::contactFields($schema);
        if ($contact === [] || count($rows) < 3) {
            return false;
        }
        $empty = 0;
        foreach ($rows as $row) {
            $any = false;
            foreach ($contact as $f) {
                $any = $any || self::filled($row[$f] ?? null);
            }
            $empty += $any ? 0 : 1;
        }
        return $empty / count($rows) >= 0.8;
    }

    /**
     * A recipe's answer for the page: the saved copy when fresh, else fetched and saved.
     * @return array{0: array<mixed>, 1: bool} the answer, and whether it came from the cache
     */
    private function cachedRecipe(string $url, \App\Lib\Harvester\Knowledge\Recipe $recipe, array $settings): array
    {
        $mode = 'recipe:' . $recipe->name . self::optionKey($settings);
        $hit = $this->cache?->get($url, $mode);
        $saved = $hit !== null ? json_decode($hit['body'], true) : null;
        if (is_array($saved)) {
            return [$saved, true];
        }
        $before = $this->meter?->total() ?? 0;
        $this->fetched = true;
        $out = $this->pages->scrapeRecipe($url, $recipe->name, $settings);
        $this->cache?->put($url, $mode, (string) json_encode($out), $this->meter !== null ? $this->meter->total() - $before : $recipe->credits, 'recipe');
        return [$out, false];
    }

    /**
     * The page markdown: the saved copy when fresh (a record may be read from a saved full
     * copy), else fetched (markdown()) and saved, keyed `markdown-full` for a listing's full
     * markdown and `markdown` otherwise, with the fetch options the call starts with (js, proxy
     * tier) that change what the page holds. A block or captcha page is not saved. With
     * $keepLinks a saved copy without its entries' links (hasEntryLinks) is passed over (fetched again). $readMode: the read
     * the page is fetched for (listing, record), checked for an app shell (markdown()); null: a second copy, not checked.
     */
    private function cachedMarkdown(string $url, bool $js, array $extra, bool $keepLinks = false, ?string $readMode = null): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        // The copy fetched with the host's step-ups first, then one fetched before the host
        // needed them (a saved copy is never a block page, so it is as good).
        $kind = !empty($extra['prefer_full_markdown']) ? 'markdown-full' : 'markdown';
        foreach (self::lookupModes($kind, [$this->markdownKey($url, $host, $js, $extra), $this->markdownKey($url, $host, $js, $extra, false)]) as $k) {
            $hit = $this->cache?->get($url, $k);
            if ($hit !== null && (!$keepLinks || self::hasEntryLinks($hit['body'], $url))) {
                return $hit['body'];
            }
        }
        $before = $this->meter?->total() ?? 0;
        $this->fetched = true;
        // A call that had to step up (js, a stronger proxy) got the page with those options: the
        // copy is saved under them, and the host is remembered (even when the stepped-up call
        // failed too), so the next read of this page or host, in this pass or a later one, starts
        // there and looks up the same key instead of paying again.
        try {
            $md = $this->markdown($url, $js, $extra, $readMode);
        } finally {
            $this->rememberHost($host);
        }
        if (!PageCache::looksBlocked($md)) {
            $this->cache?->put($url, $this->markdownKey($url, $host, $js, $extra), $md, ($this->meter?->total() ?? 0) - $before, 'markdown');
        }
        return $md;
    }

    /**
     * The cache mode of a page's markdown: its kind and the fetch options it is read with now
     * (js, proxy tier), with the host's step-ups ($stepUps) or without them.
     */
    private function markdownKey(string $url, string $host, bool $js, array $extra, bool $stepUps = true): string
    {
        $opts = $extra;
        if ($js || ($stepUps && isset($this->jsHosts[$host])) || !empty($this->knowledge?->site($url)?->settings['js'])) {
            $opts['js'] = 1;
        }
        if (!$this->routerMode && $stepUps && !isset($opts['proxy_type']) && isset($this->proxyHosts[$host])) {
            $opts['proxy_type'] = self::STEP_UP_PROXY;
        }
        return (!empty($extra['prefer_full_markdown']) ? 'markdown-full' : 'markdown') . self::optionKey($opts);
    }

    /**
     * The saved copies a markdown read looks up, in order: for each key, the key itself, and for
     * a record also the listing's full copy with the same options.
     *
     * @param list<string> $keys
     * @return list<string>
     */
    private static function lookupModes(string $kind, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $suffix = substr($key, strcspn($key, ';'));
            $out[] = $kind . $suffix;
            if ($kind === 'markdown') { $out[] = 'markdown-full' . $suffix; }
        }
        return array_values(array_unique($out));
    }

    /**
     * The saved copies a record read of a page serves from, given what the saved pages remember
     * about its host (PageCache::hostOptions) — what a fill estimate checks (PageCache::has) to
     * tell a page it won't pay for. Request settings and site-guide js are not known there; a
     * page saved with them only reads as not saved (the estimate stays on the high side). $country: the country the
     * page is read from (PageCountry::of), part of its copies' keys.
     *
     * @param array<string, true> $hostOptions
     * @return list<string>
     */
    public static function recordCacheModes(array $hostOptions, bool $routerMode = false, ?string $country = null): array
    {
        $own = $country !== null && $country !== '' ? [PageCountry::PARAM => $country] : [];
        $stepped = [];
        if (isset($hostOptions['js'])) { $stepped['js'] = 1; }
        if (!$routerMode && isset($hostOptions['proxy'])) { $stepped['proxy_type'] = self::STEP_UP_PROXY; }
        if (isset($hostOptions['html_record'])) {
            // The host's records are read from the page HTML (with js, and its proxy step-up).
            return ['html-text' . self::optionKey(['js' => 1] + array_diff_key($stepped, ['js' => 1]) + $own)];
        }
        return self::lookupModes('markdown', ['markdown' . self::optionKey($stepped + $own), 'markdown' . self::optionKey($own)]);
    }

    /** Start from what the saved pages remember about the host: it needs js, or a stronger proxy. */
    private function recallHost(string $host): void
    {
        foreach ($this->cache?->hostOptions($host) ?? [] as $k => $_) {
            if ($k === 'js') { $this->jsHosts[$host] = true; }
            if ($k === 'proxy' && !$this->routerMode) { $this->proxyHosts[$host] = true; }
            if ($k === 'html') { $this->htmlHosts[$host] = true; }
            if ($k === 'html_record') { $this->htmlRecordHosts[$host] = true; }
            if ($k === 'blocked') { $this->knownBlocked[$host] = true; }
        }
    }

    /** Router mode: a retry of the host's read was tried; $kind is what it met (blocked or render). Two unrecovered in a row end the host's retries for the pass. */
    private function routerRetried(string $host, bool $recovered, string $kind): void
    {
        $l = $this->routerRetries[$host] ?? ['tried' => 0, 'recovered' => 0, 'streak' => 0];
        $l['tried']++;
        if ($recovered) {
            $l['recovered']++;
            $l['streak'] = 0;
        } elseif (++$l['streak'] === self::ROUTER_MAX_UNRECOVERED) {
            if ($kind === 'blocked') {
                $this->blocked($host);
            } else {
                $this->notices[] = "{$host}: unreadable after {$l['streak']} retries in a row: one read per page, no retry, in this pass";
            }
        }
        $this->routerRetries[$host] = $l;
    }

    /** Router mode: the host's retries are over for this pass. */
    private function routerStopped(string $host): bool
    {
        return ($this->routerRetries[$host]['streak'] ?? 0) >= self::ROUTER_MAX_UNRECOVERED;
    }

    /** A host that blocks our reads on the stronger proxy too: skipped for the rest of the pass, remembered with the saved pages. */
    private function blocked(string $host): void
    {
        if (isset($this->blockedHosts[$host])) { return; }
        $this->blockedHosts[$host] = true;
        $this->notices[] = $this->routerMode
            ? "{$host}: blocks our reads, also on retries: not read again in this pass"
            : "{$host}: blocks our reads, also on the higher proxy tier: not read again in this pass";
        $this->cache?->rememberHost($host, ['blocked']);
    }

    /** Keep this host's step-ups with the saved pages (see recallHost). */
    private function rememberHost(string $host): void
    {
        if ($this->cache === null) {
            return;
        }
        $now = array_keys(array_filter(['js' => isset($this->jsHosts[$host]), 'proxy' => isset($this->proxyHosts[$host]),
            'html' => isset($this->htmlHosts[$host]), 'html_record' => isset($this->htmlRecordHosts[$host])]));
        $new = array_values(array_diff($now, array_keys($this->cache->hostOptions($host))));
        if ($new !== []) {
            $this->cache->rememberHost($host, $new);
        }
    }

    /**
     * The page HTML (read as text), from the saved copy when fresh, else fetched and saved. With
     * $keepLinks a saved copy without its entries' links (hasEntryLinks) is passed over (fetched again).
     */
    private function cachedHtml(string $url, array $opts, bool $keepLinks = false): string
    {
        $mode = 'html-text' . self::optionKey($opts);
        $hit = $this->cache?->get($url, $mode);
        if ($hit !== null && (!$keepLinks || self::hasEntryLinks($hit['body'], $url))) {
            return $hit['body'];
        }
        // The same page HTML saved by another read of this search (the enrichment's rendered fetch, a read with other
        // options): served from it, never paid again (one fetch per page per search). A read with js takes a rendered copy only,
        // and one read from a country a copy read from the same country only.
        $js = !empty($opts['js']);
        $country = is_scalar($opts[PageCountry::PARAM] ?? null) ? (string) $opts[PageCountry::PARAM] : null;
        $hit = $this->cache?->getAccepted($url, static fn(string $m): bool => $m !== $mode && self::servesHtmlRead($m, $js, $country));
        if ($hit !== null && (!$keepLinks || self::hasEntryLinks($hit['body'], $url))) {
            return $hit['body'];
        }
        $before = $this->meter?->total() ?? 0;
        $this->fetched = true;
        $html = $this->scrape->fetch($url, $opts);
        if (!PageCache::looksBlocked($html)) {
            $this->cache?->put($url, $mode, $html, ($this->meter?->total() ?? 0) - $before, 'html');
        }
        return $html;
    }

    /**
     * True when a page's copy saved under $mode holds the page HTML a read of it asks for: the enrichment's fetch (rendered
     * with js) or another HTML read; a read with js ($js) takes a rendered copy only (a static one may lack what js draws),
     * and a read from a country ($country, PageCountry) a copy read from that same country only (none: a copy read with none).
     */
    public static function servesHtmlRead(string $mode, bool $js, ?string $country = null): bool
    {
        if (PageCountry::ofMode($mode) !== ($country !== null && trim($country) !== '' ? strtoupper(trim($country)) : null)) { return false; }
        if (explode(';', $mode, 2)[0] === \App\Lib\Harvester\RowEnricher::CACHE_MODE) { return true; }
        if (!str_starts_with($mode, 'html-text')) { return false; }
        return !$js || in_array('js', array_slice(explode(';', $mode), 1), true);
    }

    /** Fewest entry-like links (PageLinks::entryLinks) a saved copy holds to serve a read that keeps links. */
    private const MIN_ENTRY_LINKS = 2;

    /** True when a saved page holds its entries' links to their own pages (not only navigation). */
    private static function hasEntryLinks(string $body, string $url): bool
    {
        return PageLinks::entryLinks($body, $url) >= self::MIN_ENTRY_LINKS;
    }

    /**
     * The fetch options that change a page's content, as a cache mode suffix (e.g. `;js;proxy_type=advanced`), the country
     * the page is read from last (`;proxy_country=GB`, PageCountry::modeSuffix): a page read with none keeps its keys.
     */
    private static function optionKey(array $opts): string
    {
        $key = '';
        if (!empty($opts['js'])) {
            $key .= ';js';
        }
        foreach (['proxy_type', 'premium_proxy', PageCountry::PARAM] as $k) {
            if (isset($opts[$k]) && $opts[$k] !== '' && $opts[$k] !== 0 && $opts[$k] !== false) {
                $key .= ';' . $k . '=' . (is_scalar($opts[$k]) ? (string) $opts[$k] : md5((string) json_encode($opts[$k])));
            }
        }
        return $key;
    }

    /**
     * Markdown with js when asked, when the site guide renders with js, or after a plain call that
     * failed to render (HTTP 5xx or an empty page). On a host the site guides do not know, a call
     * that still fails to render, or is blocked (HTTP 401/403/407/451, or Ujeebu's 400 saying the
     * site answered 400, 429 or one of those), is stepped up once to a
     * higher /markdown proxy tier (STEP_UP_PROXY, which costs more), visibly; later pages of that
     * host start there; a block the stepped-up call meets too is reported as the site blocking the
     * read. Without a failure proxy_type stays unset: /markdown picks it itself. Rate limits, pauses and budget
     * errors are not retried: neither js nor a proxy would help, and both cost more.
     *
     * With the parked read_retries on, a read that failed for a passing reason (TransientFailure: the site did not answer,
     * a bare "could not be fetched", a timeout, a connection reset) is read again once after a pause (reads.retry_pause_ms)
     * with the same options, said once per host; failed again, the read fails. And a page read for a listing or a record
     * ($readMode) that is a JavaScript app's shell (AppShell) is read again once with a wait (readWithWait()). With the parked
     * fail_fast_reads on too (FailFast; never in router mode): a timeout of our own transport, which sent the call twice already,
     * is not read again, and a host whose read again failed (reads.fail_fast_retry_failures) gets no more of them in the pass.
     */
    private function markdown(string $url, bool $js, array $extra = [], ?string $readMode = null): string
    {
        if (!self::retries()) {
            return $this->markdownRead($url, $js, $extra);
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        // A host whose shell rendered with a wait starts there (a later page of it in this pass).
        $waited = isset($this->waitHosts[$host]) ? array_merge($extra, $this->waitHosts[$host]) : $extra;
        $md = $this->markdownRead($url, $js, $waited, true);
        if ($readMode === null || !AppShell::is($md, null, $readMode !== 'record')) {
            return $md;
        }
        return $this->readWithWait($url, $extra, $readMode, $host);
    }

    /**
     * A page whose read is a JavaScript app's shell (AppShell), read again once with js and a wait: reads.shell_wait_ms, or
     * the site guide's own wait (wait_for in ms) when longer, and the guide's selector (wait_for, not a number) waited for
     * (wait_for_selector). Said once per host, and costs a read. When it renders, the host's later pages start with the
     * wait; still a shell, the read fails as an app shell (Engine\Access\ReadError::APP_SHELL), and no page of the host is
     * read with a wait again in this pass. A host already read with a wait fails at once.
     */
    private function readWithWait(string $url, array $extra, string $readMode, string $host): string
    {
        if (isset($this->shellHosts[$host]) || isset($this->waitHosts[$host])) {
            $this->shellHosts[$host] = true;
            throw new \RuntimeException(\App\Lib\Engine\Access\ReadError::APP_SHELL_SAID . ' in its /markdown read (read with a wait earlier in this pass, '
                . $host . "'s pages stayed shells)");
        }
        $guide = $this->knowledge?->site($url)?->settings['wait_for'] ?? null;
        $ms = max(0, (int) Thresholds::get('reads.shell_wait_ms'));
        $wait = ['js' => 1, 'wait' => is_numeric($guide) ? max($ms, (int) $guide) : $ms];
        if (is_string($guide) && trim($guide) !== '' && !is_numeric($guide)) { $wait['wait_for_selector'] = trim($guide); }
        $said = 'waiting ' . self::seconds((int) $wait['wait']) . ' for it to load' . (isset($wait['wait_for_selector']) ? ' and for ' . $wait['wait_for_selector'] : '');
        if (!isset($this->shellNoticed[$host])) {
            $this->shellNoticed[$host] = true;
            $this->notices[] = "{$host}: the page is a JavaScript app that showed only its chrome (menus, a language picker, a cookie banner); read again once, {$said} (costs a read)";
        }
        $md = $this->markdownRead($url, true, array_merge($extra, $wait), true);
        if (!AppShell::is($md, null, $readMode !== 'record')) {
            $this->waitHosts[$host] = $wait;
            return $md;
        }
        $this->shellHosts[$host] = true;
        throw new \RuntimeException(\App\Lib\Engine\Access\ReadError::APP_SHELL_SAID . ' in its /markdown read, also after ' . $said);
    }

    /** "5 s", "1.5 s": a wait in plain words. */
    private static function seconds(int $ms): string
    {
        return rtrim(rtrim(number_format($ms / 1000, 1, '.', ''), '0'), '.') . ' s';
    }

    /** True when the parked read_retries is on. */
    private static function retries(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::RETRIES_SWITCH);
    }

    /**
     * One markdown read with its step-ups (markdown()): js after a failed render, the stronger proxy on an unknown host that
     * blocks. $passing (the retries on): a read that failed for a passing reason is read again once after a pause first.
     */
    private function markdownRead(string $url, bool $js, array $extra = [], bool $passing = false): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $js = $js || isset($this->jsHosts[$host]) || !empty($this->knowledge?->site($url)?->settings['js']);
        $opts = $js ? array_merge($extra, ['js' => 1]) : $extra;
        if (isset($this->blockedHosts[$host])) {
            // Blocked on the stronger proxy already in this pass: nothing more is paid for this host.
            throw new \RuntimeException("{$host} blocked our reads earlier in this pass, also on " . ($this->routerMode ? 'retries' : 'the higher proxy tier') . ': not read again');
        }
        $canStepUp = !isset($extra['proxy_type']) && $this->knowledge?->site($url) === null && !isset($this->knownBlocked[$host]);
        if ($canStepUp && !$this->routerMode && isset($this->proxyHosts[$host])) {
            $opts['proxy_type'] = self::STEP_UP_PROXY;
            $canStepUp = false;
        }
        // Parked (fail_fast_reads): a host whose reads again failed in this pass gets no more of them.
        $passing = $passing && !$this->retriesOver($host);
        [$md, $failure, $error] = $this->tryMarkdown($url, $opts, $passing);
        if ($failure === self::PASSING) {
            // The read failed for a passing reason: read again once, after a pause, with the same options (a second
            // passing failure is thrown as it is: final for this page; a render failure or a block goes on as below).
            if (!isset($this->retryNoticed[$host])) {
                $this->retryNoticed[$host] = true;
                $this->notices[] = "{$host}: " . (TransientFailure::said($error?->getMessage() ?? '') ?? 'the read failed')
                    . '; read again once after a pause of ' . self::seconds(max(0, (int) Thresholds::get('reads.retry_pause_ms'))) . ', with the same options';
            }
            $this->pauseBeforeRetry();
            try {
                [$md, $failure, $error] = $this->tryMarkdown($url, $opts);
            } catch (\Throwable $e) {
                $this->retryFailed($host);
                throw $e;
            }
            if ($failure !== null) { $this->retryFailed($host); }
        }
        if ($failure === 'blocked' && (isset($this->knownBlocked[$host]) || isset($opts['proxy_type']))) {
            // A host an earlier pass found blocking, or one already on the stronger proxy, blocks again: skipped for the rest of the pass.
            $this->blocked($host);
        }
        $jsRetried = false;
        if ($failure === 'render' && !$js) {
            $this->jsHosts[$host] = true;
            $opts['js'] = 1;
            [$md, $failure, $error] = $this->tryMarkdown($url, $opts);
            $jsRetried = true;
            if ($this->routerMode && $canStepUp) {
                // In router mode this js retry is the host's retry for the read.
                $this->routerRetried($host, $failure === null, $failure ?? 'render');
            }
        }
        if ($failure !== null && $canStepUp && $this->routerMode) {
            // The render router picks the route: no proxy_type step-up, and the host is not remembered as stepped up.
            // One plain retry (same js choice as the step-up would have had), unless the js retry already was the retry,
            // the host's retries are over for the pass (ROUTER_MAX_UNRECOVERED), or a block is final (ROUTER_RETRY_ON_BLOCK).
            if (self::ROUTER_RETRY_ON_BLOCK) {
                if (!$jsRetried && !$this->routerStopped($host)) {
                    if (!isset($this->routerNoticed[$host])) {
                        $this->routerNoticed[$host] = true;
                        $this->notices[] = "{$host}: markdown " . ($failure === 'blocked' ? 'blocked' : 'did not render') . ', retried once per page (no proxy tier)';
                    }
                    [$md2, $failure2, $error2] = $this->tryMarkdown($url, $opts);
                    $this->routerRetried($host, $failure2 === null, $failure2 ?? $failure);
                    if ($failure2 === null) {
                        return $md2;
                    }
                    if ($error2 === null) {
                        return $md2;
                    }
                    throw $failure2 === 'blocked'
                        ? new \RuntimeException("{$host} blocked the read, also on a retry: " . $error2->getMessage(), 0, $error2)
                        : $error2;
                }
            } elseif ($failure === 'blocked') {
                $this->blocked($host);
            }
        } elseif ($failure !== null && $canStepUp) {
            $this->proxyHosts[$host] = true;
            $this->notices[] = "{$host}: markdown " . ($failure === 'blocked' ? 'blocked' : 'did not render')
                . ', stepped up to a higher proxy tier (proxy_type=' . self::STEP_UP_PROXY . ', costs more)';
            try {
                return $this->pages->markdown($url, array_merge($opts, ['proxy_type' => self::STEP_UP_PROXY]));
            } catch (\Throwable $e) {
                // Refused on the stronger proxy too: the site blocks our reads, said so.
                if ($failure === 'blocked') { $this->blocked($host); }
                throw $failure === 'blocked'
                    ? new \RuntimeException("{$host} blocked the read, also on the higher proxy tier: " . $e->getMessage(), 0, $e)
                    : $e;
            }
        }
        if ($error !== null) {
            throw $error;
        }
        return $md;
    }

    /** @var array<string,int> hosts whose read again failed in this pass, and how often (the parked fail_fast_reads) */
    private array $retriesFailed = [];

    /** A host's read again failed: counted (fail_fast_reads on); once its count reaches reads.fail_fast_retry_failures, said once. */
    private function retryFailed(string $host): void
    {
        if (!FailFast::on($this->routerMode)) { return; }
        $n = $this->retriesFailed[$host] = ($this->retriesFailed[$host] ?? 0) + 1;
        if ($n === FailFast::retryFailuresPerHost()) {
            $this->notices[] = "{$host}: its read again failed too: its other pages are read once, with no read again after a pause, for the rest of this pass";
        }
    }

    /** True when the host's reads again are over for this pass (fail_fast_reads on, reads.fail_fast_retry_failures of them failed). */
    private function retriesOver(string $host): bool
    {
        return isset($this->retriesFailed[$host]) && FailFast::on($this->routerMode) && $this->retriesFailed[$host] >= FailFast::retryFailuresPerHost();
    }

    /** The pause before a retry (reads.retry_pause_ms): the pause given (a test), else a sleep, none in an offline replay. */
    private function pauseBeforeRetry(): void
    {
        $ms = max(0, (int) Thresholds::get('reads.retry_pause_ms'));
        if ($this->pause !== null) {
            ($this->pause)($ms);
            return;
        }
        if ($ms > 0 && !(\App\Lib\Harvester\Llm\ActiveLlmTape::get() instanceof \App\Lib\Harvester\Llm\ReplayTape)) {
            usleep($ms * 1000);
        }
    }

    /**
     * One markdown call: [markdown, failure kind (render|blocked|null), the error to rethrow].
     * Errors that are neither a render failure nor a block are thrown at once; with $passing, a passing failure
     * (TransientFailure) is answered as the kind PASSING instead, for its one retry.
     * @return array{0:string,1:?string,2:?\Throwable}
     */
    private function tryMarkdown(string $url, array $opts, bool $passing = false): array
    {
        try {
            $md = $this->pages->markdown($url, $opts);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            // Ujeebu's own 400 names what the site answered its fetch ("the site answered 403", or a
            // bot verification page served in place of the content, with its error_code 403): a site
            // that refused the plain proxy is blocked. Any other failure it names is not retried.
            $kind = match (true) {
                (bool) preg_match('/\bHTTP 5\d\d\b/', $msg) => 'render',
                (bool) preg_match('/\bHTTP (401|403|407|451)\b/', $msg) => 'blocked',
                (bool) preg_match('/the site answered (400|401|403|407|429|451)\b/i', $msg) => 'blocked',
                (bool) preg_match('/bot verification page|"error_code"\s*:\s*(401|403|407|451)\b/i', $msg) => 'blocked',
                default => null,
            };
            // Parked (fail_fast_reads): our transport's own timeout was sent twice already (RetryingTransport): not read again.
            if ($kind === null && $passing && TransientFailure::is($msg) && !(FailFast::transportTimeout($msg) && FailFast::on($this->routerMode))) {
                return ['', self::PASSING, $e];
            }
            if ($kind === null) {
                throw $e;
            }
            return ['', $kind, $e];
        }
        return [$md, trim($md) === '' ? 'render' : null, null];
    }

    /**
     * The recipe to read the page with: the one the hints name (e.g. a site search's result
     * recipe), else the site's recipe whose url_pattern matches.
     */
    private function recipe(string $url, array $hints): ?\App\Lib\Harvester\Knowledge\Recipe
    {
        if (!empty($hints[self::PAST_RECIPE])) {
            return null;   // the page's own text, read for what its recipe's answer leaves out (pastRecipe())
        }
        $name = is_string($hints['recipe'] ?? null) ? $hints['recipe'] : '';
        if ($name !== '') {
            $named = $this->knowledge?->recipeNamed($name);
            if ($named !== null) {
                return $named;
            }
        }
        return $this->knowledge?->recipeFor($url);
    }

    /**
     * Entries from JSON-LD: an ItemList's items or several entity nodes (listing), or the page's
     * main entity (record).
     * @return list<array<string,mixed>>
     */
    private function structured(string $html, array $schema, string $mode): array
    {
        $nodes = StructuredData::jsonLdNodes($html);
        $items = [];
        foreach ($nodes as $n) {
            if (self::type($n) === 'itemlist') {
                foreach ((array) ($n['itemListElement'] ?? []) as $el) {
                    $it = is_array($el) && is_array($el['item'] ?? null) ? $el['item'] : $el;
                    if (is_array($it) && isset($it['name'])) {
                        $items[] = $it;
                    }
                }
            }
        }
        if ($items === []) {
            foreach ($nodes as $n) {
                if (isset($n['name']) && !StructuredData::isPageNode($n)) {
                    $items[] = $n;
                }
            }
        }
        if ($mode === 'record') {
            $items = array_slice($items, 0, 1);
        } elseif (count($items) < 2) {
            return [];   // one entity is not a listing
        }
        return $this->mapper->mapItems('structured-data', array_map([self::class, 'plainNode'], $items), $schema);
    }

    /** schema.org node → plain fields: @-keys dropped, a PostalAddress joined into one line. */
    private static function plainNode(array $n): array
    {
        $out = [];
        foreach ($n as $k => $v) {
            if (str_starts_with((string) $k, '@')) {
                continue;
            }
            if ($k === 'address' && is_array($v)) {
                $parts = [];
                foreach (['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry'] as $p) {
                    if (is_scalar($v[$p] ?? null) && trim((string) $v[$p]) !== '') {
                        $parts[] = trim((string) $v[$p]);
                    }
                }
                $v = implode(', ', $parts);
            }
            $out[$k] = $v;
        }
        return $out;
    }

    private static function type(array $n): string
    {
        $t = $n['@type'] ?? '';
        return strtolower(is_array($t) ? (string) ($t[0] ?? '') : (string) $t);
    }

    /** A next-page link a recipe answered with, when it is an absolute URL other than this page. */
    private static function nextUrl(array $out, string $url): ?string
    {
        $body = is_array($out['result'] ?? null) ? $out['result'] : $out;
        foreach (self::NEXT_KEYS as $k) {
            $v = $body[$k] ?? null;
            if (is_array($v)) {
                $v = $v['url'] ?? $v['href'] ?? null;
            }
            if (is_string($v) && preg_match('#^https?://#i', $v) && $v !== $url) {
                return $v;
            }
        }
        return null;
    }

    private static function markdownTitle(string $md): ?string
    {
        return preg_match('/^#\s+(.+)$/m', $md, $m) ? trim($m[1]) : null;
    }

    private static function htmlTitle(string $html): ?string
    {
        return preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)
            ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            : null;
    }

    /** @param list<array{stage:string,error:string}> $errors */
    private static function failure(array $errors, string $last): string
    {
        $parts = array_map(static fn($e) => $e['stage'] . ': ' . $e['error'], $errors);
        $parts[] = $last;
        return implode('; ', $parts);
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param list<array{stage:string,error:string}> $errors
     */
    /** @param ?string $text the page markdown the LLM read (so a caller can read it again without fetching) */
    /** Most pages of another kind's items followed from one list page. */
    public const FOLLOW_MAX = 10;

    /**
     * The items' own links (an item field named url, link or href, else one ending in url or
     * link), absolute, once each, at most FOLLOW_MAX.
     *
     * @param list<array<string,mixed>> $items
     * @return list<string>
     */
    private static function itemLinks(array $items, string $pageUrl): array
    {
        $out = [];
        foreach ($items as $it) {
            $link = null;
            foreach (['url', 'link', 'href'] as $k) {
                if (is_string($it[$k] ?? null) && trim($it[$k]) !== '') { $link = trim($it[$k]); break; }
            }
            if ($link === null) {
                foreach ($it as $k => $v) {
                    if (is_string($v) && preg_match('/(url|link)$/i', (string) $k) && trim($v) !== '') { $link = trim($v); break; }
                }
            }
            $abs = $link !== null ? (PageLinks::links('[x](' . $link . ')', '', $pageUrl)[0][0] ?? null) : null;
            if ($abs !== null && !in_array($abs, $out, true)) { $out[] = $abs; }
            if (count($out) >= self::FOLLOW_MAX) { break; }
        }
        return $out;
    }

    /** @var list<string> the own links of the entries of another kind the last LLM read found (followed, never rows) */
    private array $otherKind = [];

    private function result(array $entries, string $mode, string $via, int $start, ?string $next, ?string $title, ?string $html, array $errors, ?string $pageType = '', ?int $credits = null, ?string $text = null): array
    {
        $follow = $this->otherKind;
        $this->otherKind = [];
        if ($follow !== []) {
            return ['follow' => $follow] + $this->result($entries, $mode, $via, $start, $next, $title, $html, $errors, $pageType, $credits, $text);
        }
        if ($pageType === '') {
            // Without a recipe the page type is what the page turned out to hold.
            $pageType = $mode === 'record' ? ($entries !== [] ? 'detail' : null) : (count($entries) >= 2 ? 'listing' : null);
        }
        return [
            'entries' => $entries,
            'page_type' => $pageType,
            'via' => $this->byRecipe && $via === 'html-llm' ? 'learned-recipe' : $via,
            'credits' => $credits ?? max(0, ($this->meter?->total() ?? 0) - $start),
            'next_url' => $next,
            'title' => $title,
            'html' => $html,
            'text' => $text,
            'chunks' => $this->chunks,
            // false when every page this read used came from the search's saved copies (no fetch)
            'fetched' => $this->fetched,
            'errors' => $errors,
            'notices' => $this->notices,
            'own_data' => $this->ownData,
            // The page's language when it is none of the search's (hints `languages`): its values are in it.
            'lang' => $this->pageLang,
        ];
    }

    /**
     * The page's own version in one of the search's $languages (PageLanguage), from its HTML (a
     * plain fetch, saved like any page): the version its HTML declares in the first of them that
     * has one; else the same address without its language segment when that page's own HTML
     * declares one of them. [[language, address] or null, the page's language: what its HTML
     * declares, else what its address names]. A fetch that fails gives no version.
     *
     * @param list<string> $languages
     * @param array<string, mixed> $extra the host's access settings
     * @param list<array{stage:string,error:string}> $errors
     * @return array{0: array{0: string, 1: string}|null, 1: string}
     */
    private function versionIn(string $url, array $languages, array $extra, array &$errors): array
    {
        $named = (string) PageLanguage::ofAddress($url);
        $fetched = $this->fetched;
        try {
            $html = $this->cachedHtml($url, $extra);
        } catch (\Throwable $e) {
            $this->fetched = $fetched;
            $errors[] = ['stage' => 'version', 'error' => $e->getMessage()];
            return [null, $named];
        }
        $own = PageLanguage::ofHtml($html) ?? $named;
        if (in_array($own, $languages, true)) {
            return [null, $own];   // its address named another language; the page declares the search's
        }
        $declared = PageLanguage::pick(PageLanguage::alternates($html, $url), $languages, $url);
        if ($declared !== null) {
            return [$declared, $own];
        }
        $bare = PageLanguage::withoutAddressLanguage($url);
        if ($bare === null) {
            return [null, $own];
        }
        $fetched = $this->fetched;
        try {
            $lang = PageLanguage::ofHtml($this->cachedHtml($bare, $extra));
        } catch (\Throwable $e) {
            $this->fetched = $fetched;
            $errors[] = ['stage' => 'version', 'error' => $bare . ': ' . $e->getMessage()];
            return [null, $own];
        }
        return [$lang !== null && in_array($lang, $languages, true) ? [$lang, $bare] : null, $own];
    }
}
