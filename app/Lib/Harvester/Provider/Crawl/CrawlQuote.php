<?php
namespace App\Lib\Harvester\Provider\Crawl;

/**
 * What a job would cost before it starts (POST /crawl/quote, which creates nothing): the
 * credits a page costs at the price list, and the ceiling, credits_per_page x max_pages or
 * max_credits when lower. An estimate: max_credits is the hard bound. With sitemaps, the number
 * of in-scope sitemap addresses (and, in sitemap mode, how many a listing would give).
 */
final class CrawlQuote
{
    /** @param list<string> $sitemapErrors @param array<string,mixed> $raw */
    public function __construct(
        public readonly string $mode,
        public readonly string $format,
        public readonly ?bool $js,
        public readonly float $creditsPerPage,
        public readonly int $maxPages,
        public readonly int $maxDepth,
        public readonly ?int $maxCredits,
        public readonly float $creditsCeiling,
        public readonly string $note = '',
        public readonly ?int $sitemapUrls = null,
        public readonly ?int $sitemapFiles = null,
        public readonly bool $sitemapTruncated = false,
        public readonly array $sitemapErrors = [],
        public readonly ?int $wouldList = null,
        public readonly array $raw = [],
    ) {}

    /** @param array<string,mixed> $j the answer */
    public static function fromArray(array $j): self
    {
        if (!is_numeric($j['credits_per_page'] ?? null) || !is_numeric($j['credits_ceiling'] ?? null)) {
            throw new CrawlError(CrawlError::UNAVAILABLE, 'POST /crawl/quote: no credits_per_page or credits_ceiling in the answer');
        }
        $s = is_array($j['sitemap'] ?? null) ? $j['sitemap'] : null;
        $errors = [];
        foreach ((array) ($s['errors'] ?? []) as $e) { $errors[] = is_string($e) ? $e : (string) json_encode($e); }
        return new self(
            mode: (string) ($j['mode'] ?? 'crawl'),
            format: (string) ($j['format'] ?? 'markdown'),
            js: isset($j['js']) ? (bool) $j['js'] : null,
            creditsPerPage: (float) $j['credits_per_page'],
            maxPages: (int) ($j['max_pages'] ?? 0),
            maxDepth: (int) ($j['max_depth'] ?? 0),
            maxCredits: is_numeric($j['max_credits'] ?? null) ? (int) $j['max_credits'] : null,
            creditsCeiling: (float) $j['credits_ceiling'],
            note: (string) ($j['note'] ?? ''),
            sitemapUrls: is_numeric($s['in_scope_urls'] ?? null) ? (int) $s['in_scope_urls'] : null,
            sitemapFiles: is_numeric($s['files_read'] ?? null) ? (int) $s['files_read'] : null,
            sitemapTruncated: (bool) ($s['truncated'] ?? false),
            sitemapErrors: $errors,
            wouldList: is_numeric($s['would_list'] ?? null) ? (int) $s['would_list'] : null,
            raw: $j,
        );
    }

    /** The most pages the job can read within its ceiling (its max_pages, or fewer when max_credits binds). */
    public function pagesWithinCeiling(): int
    {
        if ($this->creditsPerPage <= 0) { return $this->maxPages; }
        return (int) min($this->maxPages, floor($this->creditsCeiling / $this->creditsPerPage + 1e-9));
    }
}
