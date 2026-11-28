<?php
namespace App\Lib\Harvester\Provider\Crawl;

/**
 * The body of a crawl job (POST /crawl, POST /crawl/quote), checked against the API's limits
 * before anything is sent, so a request out of range fails here and not after a call:
 *
 * - 1 to 20 start addresses, http or https;
 * - scope: allowed_hosts, include_subdomains, include and exclude patterns (paths, starting with
 *   "/"), max_depth 0 to 20 (default 3), max_pages 1 to 1,000 (default 100; it counts the pages
 *   scheduled, failed ones included);
 * - mode `crawl` or `sitemap` (the in-scope addresses of the site's sitemaps, no page call, no
 *   credit), use_sitemap (crawl mode: start from the sitemap's addresses too);
 * - format `markdown` (filter fit, raw, or bm25 with a query) or `html`;
 * - page: js, proxy_type, proxy_country (html only), wait_for, timeout (any other key is refused);
 * - max_credits: the hard cap. A crawl-mode job is never started without one (start() refuses);
 * - concurrency 1 to 5 (default 2).
 *
 * No webhook: a pass polls its job (docs/crawl-tool.md). An unknown field is refused here as the
 * API refuses it, so a typo in a limit never goes unnoticed.
 */
final class CrawlRequest
{
    public const MAX_URLS = 20;
    public const MAX_PAGES = 2000;   // Ujeebu raised it from 1,000 on 2026-11-17 15:44 UTC
    public const MAX_DEPTH = 20;
    public const MAX_CONCURRENCY = 5;
    public const DEFAULT_PAGES = 100;
    public const DEFAULT_DEPTH = 3;
    public const DEFAULT_CONCURRENCY = 2;

    private const MODES = ['crawl', 'sitemap'];
    private const FORMATS = ['markdown', 'html'];
    private const FILTERS = ['fit', 'raw', 'bm25'];
    private const PAGE_KEYS = ['js', 'proxy_type', 'proxy_country', 'wait_for', 'timeout'];
    private const BODY_KEYS = ['urls', 'url', 'scope', 'mode', 'use_sitemap', 'format', 'markdown', 'page', 'max_credits', 'concurrency'];
    private const SCOPE_KEYS = ['allowed_hosts', 'include_subdomains', 'include', 'exclude', 'max_depth', 'max_pages'];

    /**
     * @param list<string> $urls
     * @param list<string> $allowedHosts
     * @param list<string> $include
     * @param list<string> $exclude
     * @param array<string,mixed> $page
     */
    public function __construct(
        public readonly array $urls,
        public readonly int $maxPages = self::DEFAULT_PAGES,
        public readonly int $maxDepth = self::DEFAULT_DEPTH,
        public readonly ?int $maxCredits = null,
        public readonly string $mode = 'crawl',
        public readonly string $format = 'markdown',
        public readonly string $filter = 'fit',
        public readonly ?string $query = null,
        public readonly array $include = [],
        public readonly array $exclude = [],
        public readonly array $allowedHosts = [],
        public readonly bool $includeSubdomains = false,
        public readonly bool $useSitemap = false,
        public readonly array $page = [],
        public readonly int $concurrency = self::DEFAULT_CONCURRENCY,
    ) {
        $n = count($urls);
        if ($n < 1 || $n > self::MAX_URLS) { throw new \InvalidArgumentException("a crawl takes 1 to " . self::MAX_URLS . " start addresses, not {$n}"); }
        foreach ($urls as $u) {
            if (!is_string($u) || !preg_match('#^https?://[^/\s]+#i', $u)) { throw new \InvalidArgumentException('a start address is an http or https address'); }
        }
        if ($maxPages < 1 || $maxPages > self::MAX_PAGES) { throw new \InvalidArgumentException('max_pages is 1 to ' . self::MAX_PAGES . ", not {$maxPages}"); }
        if ($maxDepth < 0 || $maxDepth > self::MAX_DEPTH) { throw new \InvalidArgumentException('max_depth is 0 to ' . self::MAX_DEPTH . ", not {$maxDepth}"); }
        if ($maxCredits !== null && $maxCredits < 1) { throw new \InvalidArgumentException('max_credits is a positive number of credits'); }
        if (!in_array($mode, self::MODES, true)) { throw new \InvalidArgumentException("mode is crawl or sitemap, not {$mode}"); }
        if (!in_array($format, self::FORMATS, true)) { throw new \InvalidArgumentException("format is markdown or html, not {$format}"); }
        if (!in_array($filter, self::FILTERS, true)) { throw new \InvalidArgumentException("markdown.filter is fit, raw or bm25, not {$filter}"); }
        if ($filter === 'bm25' && trim((string) $query) === '') { throw new \InvalidArgumentException('markdown.filter bm25 needs a query'); }
        foreach ([...$include, ...$exclude] as $p) {
            if (!is_string($p) || !str_starts_with($p, '/')) { throw new \InvalidArgumentException('an include or exclude pattern is a path starting with "/"'); }
        }
        if (($bad = array_diff(array_keys($page), self::PAGE_KEYS)) !== []) { throw new \InvalidArgumentException('page does not take ' . implode(', ', $bad)); }
        if (isset($page['proxy_country']) && $format !== 'html') { throw new \InvalidArgumentException('page.proxy_country is for the html format only'); }
        if ($concurrency < 1 || $concurrency > self::MAX_CONCURRENCY) { throw new \InvalidArgumentException('concurrency is 1 to ' . self::MAX_CONCURRENCY . ", not {$concurrency}"); }
    }

    /**
     * A request from a POST body (as ScourJet writes it, or a record keeps it); unknown fields
     * refused. Not the status answer's `request`: that is the service's own form (seeds, flat
     * scope keys, markdown_filter), kept as given in CrawlJob::$request.
     * @param array<string,mixed> $b
     */
    public static function fromArray(array $b): self
    {
        if (($bad = array_diff(array_keys($b), self::BODY_KEYS)) !== []) { throw new \InvalidArgumentException('a crawl body does not take ' . implode(', ', $bad)); }
        $scope = (array) ($b['scope'] ?? []);
        if (($bad = array_diff(array_keys($scope), self::SCOPE_KEYS)) !== []) { throw new \InvalidArgumentException('scope does not take ' . implode(', ', $bad)); }
        $md = (array) ($b['markdown'] ?? []);
        if (($bad = array_diff(array_keys($md), ['filter', 'query'])) !== []) { throw new \InvalidArgumentException('markdown does not take ' . implode(', ', $bad)); }
        $urls = isset($b['urls']) ? array_values((array) $b['urls']) : (isset($b['url']) ? [(string) $b['url']] : []);
        $list = static fn(mixed $v): array => array_values(array_map('strval', (array) ($v ?? [])));
        return new self(
            urls: $urls,
            maxPages: (int) ($scope['max_pages'] ?? self::DEFAULT_PAGES),
            maxDepth: (int) ($scope['max_depth'] ?? self::DEFAULT_DEPTH),
            maxCredits: isset($b['max_credits']) ? (int) $b['max_credits'] : null,
            mode: (string) ($b['mode'] ?? 'crawl'),
            format: (string) ($b['format'] ?? 'markdown'),
            filter: (string) ($md['filter'] ?? 'fit'),
            query: isset($md['query']) ? (string) $md['query'] : null,
            include: $list($scope['include'] ?? []),
            exclude: $list($scope['exclude'] ?? []),
            allowedHosts: $list($scope['allowed_hosts'] ?? []),
            includeSubdomains: (bool) ($scope['include_subdomains'] ?? false),
            useSitemap: (bool) ($b['use_sitemap'] ?? false),
            page: (array) ($b['page'] ?? []),
            concurrency: (int) ($b['concurrency'] ?? self::DEFAULT_CONCURRENCY),
        );
    }

    /** The sitemap-only listing of the same scope: the in-scope addresses, no page call, no credit. */
    public function sitemap(): self
    {
        return $this->with(['mode' => 'sitemap', 'maxCredits' => null, 'useSitemap' => false]);
    }

    /** The same request, capped at $credits (the lower of its own cap and the pass's budget). */
    public function cappedAt(int $credits): self
    {
        return $this->with(['maxCredits' => $this->maxCredits === null ? $credits : min($this->maxCredits, $credits)]);
    }

    public function isSitemap(): bool { return $this->mode === 'sitemap'; }

    /** The host a job reads: the first start address's, without www. (as the API counts it). */
    public function host(): string
    {
        $h = strtolower((string) parse_url($this->urls[0], PHP_URL_HOST));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /** The API body: every limit stated, so the job runs what was decided here and its record says so. @return array<string,mixed> */
    public function toArray(): array
    {
        $scope = array_filter([
            'allowed_hosts' => $this->allowedHosts ?: null,
            'include_subdomains' => $this->includeSubdomains ?: null,
            'include' => $this->include ?: null,
            'exclude' => $this->exclude ?: null,
        ], static fn($v): bool => $v !== null) + ['max_depth' => $this->maxDepth, 'max_pages' => $this->maxPages];
        $body = ['urls' => $this->urls, 'scope' => $scope, 'mode' => $this->mode];
        if ($this->mode === 'crawl') {
            if ($this->useSitemap) { $body['use_sitemap'] = true; }
            $body['format'] = $this->format;
            if ($this->format === 'markdown') {
                $body['markdown'] = ['filter' => $this->filter] + ($this->query !== null && $this->filter === 'bm25' ? ['query' => $this->query] : []);
            }
            if ($this->page !== []) { $body['page'] = $this->page; }
            if ($this->maxCredits !== null) { $body['max_credits'] = $this->maxCredits; }
            $body['concurrency'] = $this->concurrency;
        }
        return $body;
    }

    /**
     * One id for what a job reads: its addresses, scope, depth, mode, format and page settings
     * (keys sorted). How much it may read (max_pages, max_credits) and how fast (concurrency) are
     * left out: a later pass with another budget still finds the job and reads the pages already
     * paid for, then decides on its own whether more are worth starting.
     */
    public function fingerprint(): string
    {
        $b = $this->toArray();
        unset($b['max_credits'], $b['concurrency'], $b['scope']['max_pages']);
        return substr(hash('sha256', (string) json_encode(self::sorted($b), JSON_UNESCAPED_SLASHES)), 0, 24);
    }

    /** @param array<string,mixed> $changes */
    private function with(array $changes): self
    {
        $args = get_object_vars($this);
        foreach ($changes as $k => $v) { $args[$k] = $v; }
        return new self(...$args);
    }

    private static function sorted(mixed $v): mixed
    {
        if (!is_array($v)) { return $v; }
        if (!array_is_list($v)) { ksort($v); }
        return array_map([self::class, 'sorted'], $v);
    }
}
