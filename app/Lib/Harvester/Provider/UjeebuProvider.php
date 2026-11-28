<?php
namespace App\Lib\Harvester\Provider;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Http\HttpTransport;
use App\Lib\Harvester\Http\RetryingTransport;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use App\Lib\Harvester\Llm\SearchCall;
use App\Lib\Harvester\Money\{ActiveSpendGuard, WorstCost};
use App\Lib\Harvester\Read\PageSource;

/**
 * Ujeebu adapter: SERP, SCRAPE, recipes and markdown over one base URI (qa or prod). Self-reports
 * cost. /extract is article extraction only, so pages are never read through it.
 */
final class UjeebuProvider implements DeferredSerpProvider, ScrapeProvider, PageSource, ScriptedScrape, AnswerEngine, ArticleSource, ParallelScrape
{
    public function __construct(
        private readonly HttpTransport $http,
        private readonly CostMeter $meter,
        private readonly string $instance,
        private readonly string $baseUri,
        private readonly string $keyName = 'ApiKey',
        private readonly string $apiKey = '',
        private readonly float $usdPer1000Credits = 0.0,
        private readonly ?UjeebuKnowledge $knowledge = null,
        /**
         * Ujeebu's render router is on (ujeebu.router_mode): a second identical request is routed afresh, so a refused one is
         * sent again as asked (the parked fail_fast_reads keeps no refused requests).
         */
        private readonly bool $routerMode = false,
    ) {}

    /** search_type values the Ujeebu /serp API accepts (it 400s on anything else); used when no knowledge is loaded. */
    private const SEARCH_TYPES = ['search', 'images', 'news', 'videos', 'maps', 'jobs', 'job', 'ai'];
    /**
     * GET params of the page endpoints as the API description lists them; used when the knowledge
     * copy does not describe the endpoint. A param an endpoint does not list is not sent to it.
     */
    private const ENDPOINT_PARAMS = [
        '/chatgpt' => ['prompt', 'wait_for_load', 'timeout', 'enable_web_search', 'return_html'],
        '/gemini' => ['prompt', 'wait_for_load', 'timeout', 'proxy_type', 'proxy_country'],
        '/markdown' => ['url', 'filter', 'query', 'citations', 'js', 'proxy_type', 'proxy', 'proxy_country', 'wait', 'wait_for_selector', 'timeout', 'auto_captcha_solve', 'auto_captcha_solve_timeout'],
        '/scrape' => ['url', 'response_type', 'json', 'js', 'js_timeout', 'custom_js', 'wait_for', 'wait_for_timeout', 'timeout', 'useragent', 'cookies', 'device', 'window_width', 'window_height', 'screenshot_fullpage', 'screenshot_partial', 'scroll_down', 'scroll_wait', 'progressive_scroll', 'scroll_callback', 'scroll_to_selector', 'proxy_type', 'proxy_country', 'auto_proxy', 'proxy_session', 'custom_proxy', 'custom_proxy_username', 'custom_proxy_password', 'block_ads', 'block_resources', 'extract_rules', 'recipe', 'strip_tags', 'http_method', 'post_data', 'auto_captcha_solve', 'auto_captcha_solve_timeout'],
    ];
    /**
     * Params an endpoint takes that its API description may not list yet, sent whatever the synced copy says: /markdown's
     * proxy_country, the country a page is read from (Read\PageCountry). The API takes it and bills the read as without it
     * (it reads from its default exit until it honours the country), so a page that needs a country asks for it already.
     */
    private const ALSO_TAKEN = ['/markdown' => ['proxy_country']];
    /**
     * Engine access settings → the params that mean the same on an endpoint that does not take
     * them. /markdown has no auto_proxy and picks its proxy itself when proxy_type is unset, so
     * auto_proxy sends nothing there (a stronger tier is only the page reader's step-up after a
     * failure); premium_proxy is proxy_type=premium.
     */
    private const ACCESS_EQUIVALENTS = [
        'premium_proxy' => ['proxy_type' => 'premium'],   // first: the stronger setting wins
        'auto_proxy' => [],
    ];
    /** Wait before a resolve is tried again when the API names no retry_after (and the longest wait taken). */
    private const RESOLVE_RETRY_SECONDS = 30;
    /** Where a maps place's own page lives (the search provider's maps host). */
    private const MAPS_PLACE_BASE = 'https://maps.google.com/';
    /** Older config / LLM vocabulary → the API's own value. */
    private const SEARCH_TYPE_ALIASES = ['text' => 'search', 'web' => 'search', 'organic' => 'search', 'video' => 'videos', 'image' => 'images', 'shopping' => 'search'];

    public function search(string $query, array $opts = []): array
    {
        if (isset($opts['search_type'])) {
            $opts['search_type'] = $this->searchType((string) $opts['search_type']);
        }
        // Real URLs instead of Google redirect links (free; the answer is held ~30s for them).
        $opts['auto_resolve_goto'] = 1;
        $opts = self::withWebTab($query, $opts);
        $json = $this->get('/serp', array_merge(['search' => $query], $opts), 'serp')->json() ?? [];
        $type = $opts['search_type'] ?? 'search';
        if ($type === 'maps') {
            return self::mapsRecords($json);
        }
        if ($type === 'jobs') {
            return self::jobRecords($json);
        }
        // The results' list of any search type (organic, videos, news...) may hold redirect links.
        if (self::hasRedirectLinks(self::resultList($json))) {
            $json = $this->resolveRedirects($json);
        }
        return self::organicLinks($json);
    }

    /**
     * A web search that does not wait for Google redirect links: without auto_resolve_goto the
     * answer comes at once (auto_resolve_goto holds it until the results page is about 30 seconds
     * old), its top links already real. The results with redirect links come later from
     * resolveDeferred, which is quick once the answer is that old. Maps and jobs searches have no
     * redirect links to wait for: they are answered as by search().
     */
    public function searchDeferred(string $query, array $opts = []): array
    {
        $type = isset($opts['search_type']) ? $this->searchType((string) $opts['search_type']) : 'search';
        if (in_array($type, ['maps', 'jobs'], true)) {
            return ['links' => $this->search($query, $opts), 'pending' => null];
        }
        if (isset($opts['search_type'])) {
            $opts['search_type'] = $type;
        }
        unset($opts['auto_resolve_goto']);
        $opts = self::withWebTab($query, $opts);
        $json = $this->get('/serp', array_merge(['search' => $query], $opts), 'serp')->json() ?? [];
        $links = self::organicLinks($json);
        if (!self::hasRedirectLinks(self::resultList($json))) {
            return ['links' => $links, 'pending' => null];
        }
        return ['links' => self::realLinks($links), 'pending' => $json];
    }

    /**
     * Google often serves a limited results page that ignores a site: operator, so results come
     * from other hosts. extra_params=udm=14 (Google's Web results tab) makes it honoured, at the
     * same credits. Only a web search (search_type search or unset) whose query holds site: as an
     * operator (at the start, or after whitespace or an opening parenthesis) gets it; an existing
     * extra_params is kept and merged with & (a udm already in it is left alone).
     *
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function withWebTab(string $query, array $opts): array
    {
        if (($opts['search_type'] ?? 'search') !== 'search' || !preg_match('/(?:^|[\s(])site:/i', $query)) {
            return $opts;
        }
        $have = trim((string) ($opts['extra_params'] ?? ''), " &");
        if ($have === '') {
            $opts['extra_params'] = 'udm=14';
        } elseif (!preg_match('/(?:^|&)udm=/', $have)) {
            $opts['extra_params'] = $have . '&udm=14';
        }
        return $opts;
    }

    public function resolveDeferred(array $pending): array
    {
        try {
            $resolved = $this->post('/serp/resolve', (string) json_encode($pending), 'serp', optional: true)->json();
        } catch (\Throwable $e) {
            error_log('SJ ujeebu: /serp/resolve failed, to be tried again: ' . $e->getMessage());
            $resolved = null;
        }
        $answer = is_array($resolved) ? $resolved : $pending;
        $links = self::organicLinks($answer);
        $real = self::realLinks($links);
        $left = count($links) - count($real);
        $wait = is_numeric($answer['retry_after'] ?? null) ? (int) $answer['retry_after'] : self::RESOLVE_RETRY_SECONDS;
        return [
            'links' => is_array($resolved) ? $real : [],
            'pending' => $left > 0 ? $answer : null,
            'retry_after' => max(1, min(self::RESOLVE_RETRY_SECONDS, $wait)),
            'unresolved' => $left,
        ];
    }

    /** @return list<array{title:?string,link:?string,description:?string,position:?int}> */
    private static function organicLinks(array $json): array
    {
        $out = [];
        foreach (self::resultList($json) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $out[] = [
                'title' => $r['title'] ?? null,
                'link' => $r['link'] ?? $r['url'] ?? null,
                'description' => $r['description'] ?? null,
                'position' => isset($r['position']) ? (int) $r['position'] : null,
            ];
        }
        return $out;
    }

    /**
     * The answer's results: its organic results, else (a search of another type: videos, news,
     * images...) the list its answer gives them under, the first list of objects that carry a
     * link or url.
     *
     * @return list<array<string,mixed>>
     */
    private static function resultList(array $json): array
    {
        if (is_array($json['organic_results'] ?? null) && $json['organic_results'] !== []) {
            return array_values($json['organic_results']);
        }
        foreach ($json as $k => $v) {
            if (in_array($k, ['metadata', 'pagination', 'ai_overview', 'related_searches', 'related_questions'], true) || !is_array($v) || $v === [] || !array_is_list($v)) {
                continue;
            }
            $first = $v[0] ?? null;
            if (is_array($first) && (is_string($first['link'] ?? null) || is_string($first['url'] ?? null))) {
                return $v;
            }
        }
        return [];
    }

    /** The results whose link is not a redirect link. @param list<array<string,mixed>> $links */
    private static function realLinks(array $links): array
    {
        return array_values(array_filter($links, static fn(array $l): bool => !self::hasRedirectLinks([$l])));
    }

    /**
     * Page as LLM-ready markdown (GET /markdown): the filtered markdown when present, else the full
     * one. With the (local, never sent) option prefer_full_markdown the full markdown comes first:
     * the filter drops contact details, which a directory listing is read for.
     */
    public function markdown(string $url, array $opts = []): string
    {
        $full = !empty($opts['prefer_full_markdown']);
        $links = !empty($opts['with_links']);
        unset($opts['prefer_full_markdown'], $opts['with_links']);
        $params = $this->forEndpoint('/markdown', array_merge($opts, ['url' => $url]));
        // One answer holds both the filtered and the full markdown: a read of the other one of the same page with the same
        // options takes it from that answer, never paying for it again (one fetch per page). A read of a view the answer
        // served already is the caller's own fetch again (its saved copy was stale or set aside), and fetches.
        $key = sha1((string) json_encode($params));
        $view = $full ? 'full' : 'fit';
        $kept = $this->markdownAnswers[$key] ?? null;
        if ($kept !== null && !isset($kept['served'][$view])) {
            $json = $kept['json'];
            $this->markdownAnswers[$key]['served'][$view] = true;
        } else {
            $resp = $this->get('/markdown', $params, 'markdown');
            $json = $resp->json();
            if ($json === null) {
                return $resp->body;
            }
            unset($this->markdownAnswers[$key]);
            // Only an answer that holds a page (a failed render is asked again, with other options, by the reader's step-ups).
            if (array_filter([$json['markdown'] ?? null, $json['fit_markdown'] ?? null], static fn($v): bool => is_string($v) && trim($v) !== '') !== []) {
                $this->markdownAnswers = array_slice([$key => ['json' => $json, 'served' => [$view => true]]] + $this->markdownAnswers,
                    0, self::MARKDOWN_ANSWERS_KEPT, true);
            }
        }
        foreach ($full ? ['markdown', 'fit_markdown'] : ['fit_markdown', 'markdown'] as $k) {
            if (is_string($json[$k] ?? null) && $json[$k] !== '') {
                // With the (local, never sent) option with_links: the filtered markdown keeps no
                // link, so the page's links the answer lists (`references`, by label) follow it.
                return $links && !preg_match('/\]\(\s*https?:/i', $json[$k]) ? $json[$k] . self::linkList((string) ($json['references'] ?? ''), $url) : $json[$k];
            }
        }
        return '';
    }

    /**
     * The last /markdown answers, newest first, by their request, with the views (fit, full) each served (markdown()):
     * bounded, so a pass's memory stays flat.
     * @var array<string, array{json: array<string, mixed>, served: array<string, true>}>
     */
    private array $markdownAnswers = [];

    /** How many /markdown answers are kept for a read of the other markdown of the same page. */
    private const MARKDOWN_ANSWERS_KEPT = 4;

    /** Most links a page's link list carries. */
    private const MAX_LINKS = 400;

    /**
     * The `references` of a /markdown answer ("[n]: url \"label\"") as a markdown link list,
     * absolute, once each, javascript:, mailto: and fragment links left out ('' when none).
     */
    private static function linkList(string $references, string $pageUrl): string
    {
        if (!preg_match_all('/^\[\d+\]:\s*(\S+)(?:\s+"(.*)")?\s*$/m', $references, $m, PREG_SET_ORDER)) {
            return '';
        }
        $lines = [];
        foreach ($m as $x) {
            $u = \App\Lib\Harvester\Enrich\PageLinks::links('[x](' . $x[1] . ')', '', $pageUrl)[0][0] ?? null;
            if ($u === null || !preg_match('#^https?://#i', $u) || isset($lines[$u])) { continue; }
            $label = trim(str_replace(['[', ']'], ['(', ')'], (string) ($x[2] ?? '')));
            $lines[$u] = '- [' . ($label !== '' ? $label : $u) . '](' . $u . ')';
            if (count($lines) >= self::MAX_LINKS) { break; }
        }
        return $lines === [] ? '' : \App\Lib\Harvester\Read\PageLinkList::HEADING . implode("\n", $lines);
    }

    /**
     * Scrape a page with a named Ujeebu recipe (GET /scrape?recipe=…). $settings are extra /scrape
     * parameters (e.g. the recipe's settings from the knowledge base). Returns the JSON body.
     * @param array<string,mixed> $settings
     * @return array<mixed>
     */
    public function scrapeRecipe(string $url, string $recipe, array $settings = []): array
    {
        $resp = $this->get('/scrape', $this->forEndpoint('/scrape', array_merge(['url' => $url, 'recipe' => $recipe], array_diff_key($settings, ['url' => 1, 'recipe' => 1]))), 'scrape');
        $json = $resp->json();
        if ($json === null) {
            throw new \RuntimeException("Ujeebu /scrape recipe {$recipe} returned a non-JSON body: " . substr($resp->body, 0, 200));
        }
        return $json;
    }

    /**
     * A maps or jobs search's answer as the records search() gives (mapsRecords, jobRecords): for a run's recorded answers
     * read again offline (bin/evidence-audit.php: the records its rows' values came from). [] for another search type.
     *
     * @param array<mixed> $json the /serp answer
     * @return list<array<string,mixed>>
     */
    public static function rowRecords(string $searchType, array $json): array
    {
        return match ($searchType) {
            'maps' => self::mapsRecords($json),
            'jobs' => self::jobRecords($json),
            default => [],
        };
    }

    /**
     * Places of a maps search (`maps_results`) as records, with every field Ujeebu returns for a
     * place (phone and website included; the coordinates as latitude/longitude). `place_url` is
     * the place's own maps page (built from its cid, else its place id): the row's source, so a
     * maps row has a host like any listing's row.
     * @return list<array<string,mixed>>
     */
    private static function mapsRecords(array $json): array
    {
        $out = [];
        foreach (($json['maps_results'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $gps = is_array($r['gps_coordinates'] ?? null) ? $r['gps_coordinates'] : [];
            $out[] = [
                'title'         => $r['title'] ?? null,
                'address'       => $r['address'] ?? null,
                'phone'         => $r['phone'] ?? null,
                'website'       => $r['website'] ?? null,
                'category'      => $r['category'] ?? null,
                'description'   => $r['description'] ?? null,
                'rating'        => $r['rating'] ?? null,
                'reviews'       => $r['reviews'] ?? null,
                'price'         => $r['price'] ?? null,
                // Its weekly hours when the place gives them; never its status at read time ("Open · Closes 9 PM": OpeningHours).
                'opening_hours' => \App\Lib\Harvester\Read\OpeningHours::ofMapsPlace($r),
                'latitude'      => $gps['latitude'] ?? null,
                'longitude'     => $gps['longitude'] ?? null,
                'thumbnail'     => $r['thumbnail'] ?? null,
                'place_id'      => $r['place_id'] ?? null,
                'feature_id'    => $r['feature_id'] ?? null,
                'cid'           => $r['cid'] ?? null,
                'position'      => isset($r['position']) ? (int) $r['position'] : null,
                'place_url'     => self::placeUrl($r),
                'maps'          => true,
            ];
        }
        return $out;
    }

    /** The maps page of a place: by its cid, else its place id; null when it has neither. */
    private static function placeUrl(array $r): ?string
    {
        foreach (['link', 'place_link', 'url'] as $k) {
            if (is_string($r[$k] ?? null) && preg_match('#^https?://#i', $r[$k])) {
                return $r[$k];
            }
        }
        $cid = is_scalar($r['cid'] ?? null) ? trim((string) $r['cid']) : '';
        if ($cid !== '') {
            return self::MAPS_PLACE_BASE . '?cid=' . rawurlencode($cid);
        }
        $id = is_scalar($r['place_id'] ?? null) ? trim((string) $r['place_id']) : '';
        return $id !== '' ? self::MAPS_PLACE_BASE . '?q=place_id:' . rawurlencode($id) : null;
    }

    /**
     * Google Jobs listings (`jobs` array, swagger SerpJob) as records. `link` is the first apply
     * option, else the Google share link.
     * @return list<array<string,mixed>>
     */
    private static function jobRecords(array $json): array
    {
        $out = [];
        foreach (($json['jobs'] ?? []) as $j) {
            if (!is_array($j)) {
                continue;
            }
            $ext = is_array($j['detected_extensions'] ?? null) ? $j['detected_extensions'] : [];
            $apply = [];
            foreach ((array) ($j['apply_options'] ?? []) as $o) {
                if (is_array($o) && is_string($o['link'] ?? null) && $o['link'] !== '') {
                    $apply[] = ['title' => $o['title'] ?? null, 'link' => $o['link']];
                }
            }
            $location = $j['location'] ?? null;
            $remote = isset($ext['work_from_home'])
                ? (bool) $ext['work_from_home']
                : (is_string($location) && strcasecmp(trim($location), 'Anywhere') === 0 ? true : null);
            $out[] = [
                'title'           => $j['title'] ?? null,
                'company'         => $j['company_name'] ?? null,
                'location'        => $location,
                'link'            => $apply[0]['link'] ?? ($j['share_link'] ?? null),
                'posted'          => $ext['posted_at'] ?? null,
                'salary'          => $ext['salary'] ?? null,
                'remote'          => $remote,
                'employment_type' => $ext['schedule_type'] ?? null,
                'job_id'          => $j['job_id'] ?? null,
                'via'             => $j['via'] ?? null,
                'description'     => $j['description'] ?? null,
                'apply_links'     => $apply,
                'share_link'      => $j['share_link'] ?? null,
                'position'        => isset($j['position']) ? (int) $j['position'] : null,
                'jobs'            => true,
            ];
        }
        return $out;
    }

    /** The answer engines Ujeebu forwards a prompt to, and the parameters each is asked with (the API description's). */
    private const ANSWER_ENGINES = ['chatgpt' => ['enable_web_search' => 1], 'gemini' => [], 'ai' => []];

    /** @return list<string> */
    public function answerEngines(): array
    {
        return array_keys(self::ANSWER_ENGINES);
    }

    /**
     * An answer engine's reply to a prompt (GET /chatgpt with its web search on, or GET /gemini):
     * the last assistant (or model) message of the answer's conversation, else the answer's text,
     * as Ujeebu gives it. Kept with the run's recording like a search (a replay answers it from
     * there), metered as `answer`. Never a row: Discovery\AnswerCandidates reads names from it.
     */
    public function answer(string $engine, string $prompt): string
    {
        $engine = strtolower(trim($engine));
        if (!isset(self::ANSWER_ENGINES[$engine])) {
            throw new \InvalidArgumentException("no answer engine {$engine}");
        }
        if ($engine === 'ai') {
            // Google's AI mode: the prompt searched with search_type ai (a search's credits), its answer text read.
            $json = $this->get('/serp', ['search' => $prompt, 'search_type' => 'ai'], 'answer')->json() ?? [];
            return trim((string) ($json['ai_results']['answer_text'] ?? $json['ai_overview']['text'] ?? ''));
        }
        $path = '/' . $engine;
        $params = $this->forEndpoint($path, ['prompt' => $prompt] + self::ANSWER_ENGINES[$engine]);
        $url = rtrim($this->baseUri, '/') . $path . '?' . http_build_query($params);
        $send = fn(): HttpResponse => $this->http->get($url, [$this->keyName => $this->apiKey]);
        [$ticket, $hold, $worst] = $this->reserve($path, $params);
        $resp = $this->metered($path, 'answer', $this->sent($ticket, $hold, fn(): HttpResponse => SearchCall::through(new SearchCall($this->instance, 'GET', $path, $params), $send), $worst), $ticket, $hold);
        return self::answerText($resp->json() ?? [], $resp->body);
    }

    /** Least article text /extract must give for the page to be read from it (a shorter one is a page's teaser). */
    private const ARTICLE_MIN_CHARS = 200;
    /** Least article probability /extract must give (its is_article). */
    private const ARTICLE_MIN_PROBABILITY = 0.5;

    /**
     * An article page's own text through /extract (5 credits on rotating proxies, its billed rate),
     * as one text the reading AI reads: its title, author, publication date and publisher on lines
     * of their own, then its body. Null when /extract says it is no article, or its text is short.
     */
    public function article(string $url): ?array
    {
        $json = $this->get('/extract', $this->forEndpoint('/extract', ['url' => $url, 'js' => 'auto', 'text' => 1, 'html' => 0, 'images' => 0, 'author' => 1, 'pub_date' => 1, 'is_article' => 1]), 'extract')->json() ?? [];
        $a = is_array($json['article'] ?? null) ? $json['article'] : $json;
        $text = trim((string) ($a['text'] ?? ''));
        $p = is_numeric($a['is_article'] ?? null) ? (float) $a['is_article'] : null;
        if (mb_strlen($text) < self::ARTICLE_MIN_CHARS || ($p !== null && $p < self::ARTICLE_MIN_PROBABILITY)) { return null; }
        $title = trim((string) ($a['title'] ?? ''));
        $author = trim(is_array($a['author'] ?? null) ? implode(', ', array_map('strval', $a['author'])) : (string) ($a['author'] ?? ''));
        $published = trim((string) ($a['pub_date'] ?? $a['published'] ?? ''));
        $site = trim((string) ($a['site_name'] ?? $a['publisher'] ?? ''));
        $head = ($title !== '' ? "# {$title}\n\n" : '') . ($author !== '' ? "By {$author}\n" : '') . ($published !== '' ? "Published: {$published}\n" : '') . ($site !== '' ? "Publisher: {$site}\n" : '');
        return ['title' => $title, 'text' => $head . "\n" . $text, 'author' => $author, 'published' => $published, 'site' => $site, 'is_article' => $p];
    }

    /** The reply's text: the conversation's last assistant or model message, else a text field of the answer, else the body. */
    public static function answerText(array $json, string $body = ''): string
    {
        $messages = (array) ($json['conversation']['messages'] ?? $json['messages'] ?? []);
        foreach (array_reverse($messages) as $m) {
            if (is_array($m) && in_array($m['role'] ?? '', ['assistant', 'model'], true) && is_string($m['content'] ?? null) && trim($m['content']) !== '') {
                return trim($m['content']);
            }
        }
        foreach (['answer', 'response', 'text', 'reply', 'content', 'answer_text'] as $k) {
            if (is_string($json[$k] ?? null) && trim($json[$k]) !== '') { return trim($json[$k]); }
        }
        return $json === [] ? trim($body) : '';
    }

    /** True when any result link is still a Google redirect (google.<tld>/goto?… or /url?…). */
    private static function hasRedirectLinks(mixed $results): bool
    {
        foreach ((array) $results as $r) {
            $link = is_array($r) ? ($r['link'] ?? $r['url'] ?? null) : null;
            if (is_string($link) && preg_match('#^(?:https?:)?//(?:[a-z0-9-]+\.)*google\.[a-z.]+/(?:goto|url)\?#i', $link)) {
                return true;
            }
        }
        return false;
    }

    /**
     * POST the /serp answer to /serp/resolve (free). On failure the original answer is kept. The
     * call is optional: a 429 from it means "busy" and never pauses the API host for the pass.
     */
    private function resolveRedirects(array $json): array
    {
        try {
            $resolved = $this->post('/serp/resolve', (string) json_encode($json), 'serp', optional: true)->json();
            return is_array($resolved) ? $resolved : $json;
        } catch (\Throwable $e) {
            error_log('SJ ujeebu: /serp/resolve failed, keeping redirect links: ' . $e->getMessage());
            return $json;
        }
    }

    /** What every page scrape sends unless asked otherwise (EscalatingScrapeProvider sends no escalation that only repeats it). */
    public const FETCH_DEFAULTS = ['js' => 1, 'auto_proxy' => 1];

    public function fetch(string $url, array $opts = []): string
    {
        return $this->get('/scrape', $this->forEndpoint('/scrape', array_merge(['url' => $url], self::FETCH_DEFAULTS, $opts)), 'scrape')->body;
    }

    /**
     * fetch() for several pages side by side (ParallelScrape): the same request each, through the
     * transport's getEach (its pacing, slots and rate limits), each under the spend guard as get()
     * puts one (its worst reserved right before it goes out; one that does not fit is not sent and
     * gets no answer), billed and metered as it completes, and kept with the run's recording as a
     * page read is (a failed or block page read is recorded, so a replay answers it as the run did).
     * False when the transport cannot send side by side.
     */
    public function fetchEach(array $requests, int $max, callable $done, ?callable $stop = null): bool
    {
        if (!$this->http instanceof \App\Lib\Harvester\Http\ParallelTransport || ($this->http instanceof RetryingTransport && !$this->http->parallel())) {
            return false;
        }
        $sent = [];
        foreach ($requests as $i => $r) {
            $params = $this->forEndpoint('/scrape', array_merge(['url' => (string) $r['url']], self::FETCH_DEFAULTS, (array) ($r['opts'] ?? [])));
            foreach ($params as $k => $v) {
                if (is_array($v)) { $params[$k] = json_encode($v); }
            }
            $sent[$i] = ['url' => rtrim($this->baseUri, '/') . '/scrape?' . http_build_query($params), 'headers' => [$this->keyName => $this->apiKey], 'params' => $params];
        }
        // Parked (fail_fast_reads): a request the provider refused for good earlier in this pass is answered so at once, never
        // sent; the others go out, $order mapping the batch's numbers back to the requests'.
        $order = [];
        foreach ($sent as $i => $s) {
            $refused = $this->refusedBefore($s['url']);
            if ($refused === null) { $order[] = $i; continue; }
            $done($i, null, $refused);
        }
        $sent = array_map(static fn(int $i): array => $sent[$i] + ['i' => $i], $order);
        /** @var array<int, ?string> request => its open reservation (answered ones removed) */
        $tickets = [];
        /** @var array<int, ?int> request => its hold inside the pass's credit cap (answered ones removed) */
        $holds = [];
        $gate = function (int $i) use ($sent, &$tickets, &$holds): float {
            try {
                [$tickets[$i], $holds[$i]] = $this->reserve('/scrape', $sent[$i]['params']);
            } catch (\App\Lib\Harvester\Money\SpendRefused) {
                return -1.0;   // does not fit what is left: never sent
            }
            return 0.0;
        };
        $answer = function (int $i, HttpResponse|\Throwable $outcome) use ($sent, $done, &$tickets, &$holds): void {
            $ticket = $tickets[$i] ?? null;
            $hold = $holds[$i] ?? null;
            unset($tickets[$i], $holds[$i]);
            try {
                $resp = SearchCall::page(new SearchCall($this->instance, 'GET', '/scrape', $sent[$i]['params']),
                    static function () use ($outcome): HttpResponse { if ($outcome instanceof \Throwable) { throw $outcome; } return $outcome; });
            } catch (\Throwable $e) {
                ActiveSpendGuard::afterUnknown($ticket);   // the outcome is unknown: it may have been billed
                $this->meter->release($hold);
                $done($sent[$i]['i'], null, $e->getMessage());
                return;
            }
            try {
                $body = $this->metered('/scrape', 'scrape', $resp, $ticket, $hold)->body;
            } catch (\RuntimeException $e) {
                $this->noteRefused($sent[$i]['url'], $e->getMessage());
                $done($sent[$i]['i'], null, $e->getMessage());   // what the site answered, for its caller to tell a final 4xx (A1)
                return;
            }
            $done($sent[$i]['i'], $body, null);
        };
        try {
            $this->http->getEach(array_values(array_map(static fn(array $x): array => ['url' => $x['url'], 'headers' => $x['headers']], $sent)),
                $max, $gate, $answer, $stop);
        } finally {
            foreach ($tickets as $ticket) { ActiveSpendGuard::afterUnknown($ticket); }   // sent, never answered (an error stopped the batch)
            foreach ($holds as $hold) { $this->meter->release($hold); }
        }
        return true;
    }

    /**
     * A rendered scrape with its parameters in a JSON body (POST /scrape): the API wants that once
     * a script (custom_js) is longer than a query string holds. The params the GET form or the
     * POST schema lists are sent (forEndpoint, with the POST schema's fields allowed too).
     *
     * @param array<string,mixed> $params
     * @return array{body: string, credits: int}
     */
    public function scrapeScripted(string $url, array $params): array
    {
        $body = $this->forEndpoint('/scrape', array_merge(['js' => 1], $params, ['url' => $url]), $this->knowledge?->bodyParams('/scrape') ?? []);
        $resp = $this->post('/scrape', (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'scrape');
        return ['body' => $resp->body, 'credits' => self::billedCredits($resp)];
    }

    /** @param list<string> $params */
    public function accepts(array $params): bool
    {
        return $this->knowledge !== null
            ? $this->knowledge->accepts('/scrape', $params)
            : array_diff($params, self::ENDPOINT_PARAMS['/scrape']) === [];
    }

    /**
     * The params $path accepts: access settings it does not take become its equivalent (see
     * ACCESS_EQUIVALENTS), and anything else it does not list is dropped (logged).
     * @param array<string,mixed> $params
     * @param list<string> $alsoKnown more params taken (a POST body's fields)
     * @return array<string,mixed>
     */
    private function forEndpoint(string $path, array $params, array $alsoKnown = []): array
    {
        $known = $this->knowledge?->endpointParams($path) ?: (self::ENDPOINT_PARAMS[$path] ?? []);
        $known = $known === [] ? [] : array_values(array_unique(array_merge($known, $alsoKnown, self::ALSO_TAKEN[$path] ?? [])));
        if ($known === []) {
            return $params;
        }
        foreach (self::ACCESS_EQUIVALENTS as $from => $to) {
            if (!array_key_exists($from, $params) || in_array($from, $known, true)) {
                continue;
            }
            $on = !empty($params[$from]);
            unset($params[$from]);
            foreach ($on ? $to : [] as $k => $v) {
                if (in_array($k, $known, true) && !isset($params[$k])) {
                    $params[$k] = $v;
                }
            }
        }
        $dropped = array_diff(array_keys($params), $known);
        if ($dropped !== []) {
            error_log("SJ ujeebu: {$path} does not take " . implode(', ', $dropped) . '; not sent');
            $params = array_intersect_key($params, array_flip($known));
        }
        return $params;
    }

    /** Alias first, then the search types the knowledge base's swagger lists (built-in list without it). */
    private function searchType(string $type): string
    {
        $t = self::sentType($type, $this->knowledge?->serpParams()['search_types'] ?? []);
        if ($t === 'search' && !in_array(strtolower(trim($type)), ['search', ...array_keys(array_filter(self::SEARCH_TYPE_ALIASES, static fn(string $a): bool => $a === 'search'))], true)) {
            error_log("SJ ujeebu: search_type '{$type}' is not one the API accepts; using 'search'");
        }
        return $t;
    }

    /**
     * The search type a /serp call is sent with for $type: an accepted one as it is, an older or
     * planner word by its alias (shopping, web, text, organic: a web search; video, image), anything
     * else a web search. $known: the API's accepted types (the synced description), else the list above.
     *
     * @param list<string> $known
     */
    public static function sentType(string $type, array $known = []): string
    {
        $known = $known !== [] ? $known : self::SEARCH_TYPES;
        $t = strtolower(trim($type));
        $t = in_array($t, $known, true) ? $t : (self::SEARCH_TYPE_ALIASES[$t] ?? $t);
        return in_array($t, $known, true) ? $t : 'search';
    }

    /** The endpoints that read a page: a run's recording keeps the reads of them its saved pages will not hold. */
    private const PAGE_PATHS = ['/scrape', '/markdown', '/extract'];

    /** @param array<string,mixed> $params arrays are sent JSON-encoded (e.g. extract_rules) */
    private function get(string $path, array $params, string $endpoint): HttpResponse
    {
        foreach ($params as $k => $v) {
            if (is_array($v)) {
                $params[$k] = json_encode($v);
            }
        }
        $url = rtrim($this->baseUri, '/') . $path . '?' . http_build_query($params);
        $page = in_array($path, self::PAGE_PATHS, true);
        // Parked (fail_fast_reads): a page request the provider refused for good earlier in this pass is not sent again.
        if ($page && ($refused = $this->refusedBefore($url)) !== null) {
            throw new \RuntimeException($refused);
        }
        $send = fn(): HttpResponse => $this->http->get($url, [$this->keyName => $this->apiKey]);
        // The request's worst cost is held inside what the pass's credit cap leaves, and under a spend guard (a search with an
        // allowance) reserved in its allowance, first: one that does not fit either is never sent.
        [$ticket, $hold, $worst] = $this->reserve($path, $params);
        // A search's answer is kept with the run's recording, and a replay answers it from there; so is a page read
        // the search's saved pages will not hold (it failed, or gave a block page: SearchCall::page).
        $resp = $this->sent($ticket, $hold, fn(): HttpResponse => match (true) {
            str_starts_with($path, '/serp') => SearchCall::through(new SearchCall($this->instance, 'GET', $path, $params), $send),
            $page => SearchCall::page(new SearchCall($this->instance, 'GET', $path, $params), $send),
            default => $send(),
        }, $worst);
        try {
            return $this->metered($path, $endpoint, $resp, $ticket, $hold);
        } catch (\RuntimeException $e) {
            if ($page) { $this->noteRefused($url, $e->getMessage()); }
            throw $e;
        }
    }

    /**
     * The page requests of this pass (the provider is built per pass) the provider answered with a final failure
     * (Read\FailFast::final), by their URL (the key travels in a header): what they answered, the parked fail_fast_reads on.
     * Bounded, so a pass's memory stays flat.
     * @var array<string, string>
     */
    private array $refused = [];

    /** How many refused page requests a pass keeps. */
    private const REFUSED_KEPT = 2000;

    /** What a page request the provider refused for good earlier in this pass answered (fail_fast_reads on), else null. */
    private function refusedBefore(string $url): ?string
    {
        if ($this->refused === [] || !\App\Lib\Harvester\Read\FailFast::on($this->routerMode)) { return null; }
        $m = $this->refused[sha1($url)] ?? null;
        return $m === null ? null : $m . \App\Lib\Harvester\Read\FailFast::NOT_SENT_AGAIN;
    }

    /** A page request's failure, kept when it is final for the pass (fail_fast_reads on). */
    private function noteRefused(string $url, string $message): void
    {
        if (count($this->refused) >= self::REFUSED_KEPT || !\App\Lib\Harvester\Read\FailFast::on($this->routerMode) || !\App\Lib\Harvester\Read\FailFast::final($message)) { return; }
        $this->refused[sha1($url)] = $message;
    }

    private function post(string $path, string $body, string $endpoint, bool $optional = false): HttpResponse
    {
        $url = rtrim($this->baseUri, '/') . $path;
        $http = $optional && $this->http instanceof RetryingTransport ? $this->http->withoutPausing() : $this->http;
        $send = fn(): HttpResponse => $http->post($url, [$this->keyName => $this->apiKey, 'Content-Type' => 'application/json'], $body);
        $decoded = json_decode($body, true);
        [$ticket, $hold, $worst] = $this->reserve($path, is_array($decoded) ? $decoded : []);
        $resp = $this->sent($ticket, $hold, fn(): HttpResponse => match (true) {
            str_starts_with($path, '/serp') => SearchCall::through(new SearchCall($this->instance, 'POST', $path, [], $body), $send),
            in_array($path, self::PAGE_PATHS, true) => SearchCall::page(new SearchCall($this->instance, 'POST', $path, [], $body), $send),
            default => $send(),
        }, $worst);
        return $this->metered($path, $endpoint, $resp, $ticket, $hold);
    }

    /**
     * Before the request is sent: its worst cost (WorstCost::page; the dearest page read the catalog prices when it names
     * none) held inside what the pass's credit cap leaves (CostMeter::hold; the pass's scheduler sets the cap), and under the
     * process's spend guard (Money\ActiveSpendGuard) reserved in its allowance. Its guard ticket (null with no guard) and its
     * hold (0 or null with no cap). A request that does not fit the cap, or under a guard has no worst (WorstCost::page null)
     * or does not fit the allowance, is refused (Money\SpendRefused) and never sent.
     *
     * Through the Go transport (the parked go_transport) the request's ticket says so, and its reservation (the ticket, its
     * worst) travels with the request to the transport's ledger (Http\Go\CallReservation: the third value, its worst).
     *
     * @param array<string,mixed> $params
     * @return array{0: ?string, 1: ?int, 2: int}
     */
    private function reserve(string $path, array $params): array
    {
        $hold = null;
        $worst = 0;
        if (($left = $this->meter->left()) !== null) {
            $w = WorstCost::installed();
            $worst = $w->page($path, $params) ?? $w->maxPageRead();
            $hold = $this->meter->hold($worst);
            if ($hold === null) {
                throw new \App\Lib\Harvester\Money\SpendRefused("The pass's credit cap: a {$path} request's worst cost ({$worst} credits) does not fit the {$left} credits it leaves");
            }
        }
        $viaGo = $this->http instanceof RetryingTransport && $this->http->routesViaGo(rtrim($this->baseUri, '/') . $path);
        if (ActiveSpendGuard::get() === null) {
            if ($viaGo && $hold === null) {
                $w = WorstCost::installed();
                $worst = $w->page($path, $params) ?? $w->maxPageRead();
            }
            return [null, $hold, $worst];
        }
        try {
            $worst = WorstCost::installed()->page($path, $params);
            if ($worst === null) { throw ActiveSpendGuard::refuse("no worst price for {$path}", ActiveSpendGuard::UNPRICED); }
            return [ActiveSpendGuard::before('page', $worst, $viaGo ? 'go' : null), $hold, $worst];
        } catch (\Throwable $e) {
            $this->meter->release($hold);
            throw $e;
        }
    }

    /**
     * $send's answer; when it throws (the outcome is unknown: it may have been billed) a reservation counts in full, and the
     * hold inside the pass's cap is given back (the meter counts what Ujeebu billed; an unanswered request bills nothing on it).
     * A request the Go transport says it never sent (Http\Go\NotSent) cost nothing: its reservation is given back.
     * @param callable(): HttpResponse $send
     */
    private function sent(?string $ticket, ?int $hold, callable $send, int $worst = 0): HttpResponse
    {
        try {
            return \App\Lib\Harvester\Http\Go\CallReservation::during($ticket, $worst, ActiveSpendGuard::get()?->file(), $send);
        } catch (\App\Lib\Harvester\Http\Go\NotSent $e) {
            ActiveSpendGuard::release($ticket);
            $this->meter->release($hold);
            throw $e;
        } catch (\Throwable $e) {
            ActiveSpendGuard::afterUnknown($ticket);
            $this->meter->release($hold);
            throw $e;
        }
    }

    /** What Ujeebu billed a request (its Ujb-credits header), a fraction rounded up: never under it. */
    public static function billedCredits(HttpResponse $resp): int
    {
        $h = $resp->header('Ujb-credits');
        return is_numeric($h) ? max(0, (int) ceil((float) $h)) : 0;
    }

    private function metered(string $path, string $endpoint, HttpResponse $resp, ?string $ticket = null, ?int $hold = null): HttpResponse
    {
        $credits = self::billedCredits($resp);
        // What Ujeebu billed replaces the request's reservation (no-op without a guard) and its hold inside the pass's cap.
        ActiveSpendGuard::after($ticket, max(0, $credits));
        if ($credits > 0) {
            $this->meter->record($this->instance, $endpoint, $credits, $credits / 1000 * $this->usdPer1000Credits);
        }
        $this->meter->release($hold);
        if (!$resp->ok()) {
            throw new \RuntimeException("Ujeebu $path returned HTTP {$resp->status}: " . substr($resp->body, 0, 200));
        }
        return $resp;
    }
}
