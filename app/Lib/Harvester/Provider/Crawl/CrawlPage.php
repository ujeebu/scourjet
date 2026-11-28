<?php
namespace App\Lib\Harvester\Provider\Crawl;

/**
 * One page record of a crawl job (GET /crawl/{id}/pages), as a typed value.
 *
 * State: `done` (read; its content is markdown or html, or a signed content_url for a page over
 * 2 MB), `failed` (error_class says why), `skipped` (robots, duplicate, stopped...), `pending`,
 * `in_progress` (being read: seen live, not in the note's list), or `listed` (sitemap mode: an
 * address, never read). A state the client does not know is kept as given. Why a page has no content, by error_class:
 * blocked (the site refused: 401, 403, 429, 503, a bot check), not_found (404, 410), timeout,
 * robots (robots.txt disallows it; never fetched, no credit), duplicate (the same document as
 * another page), busy (the API kept answering 429), stopped (the job ended before it), error.
 */
final class CrawlPage
{
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';
    public const PENDING = 'pending';
    public const IN_PROGRESS = 'in_progress';
    public const LISTED = 'listed';
    public const STATES = [self::DONE, self::FAILED, self::SKIPPED, self::PENDING, self::IN_PROGRESS, self::LISTED];
    /** States of a page that is not final yet: it will change while the job runs. */
    public const UNSETTLED = [self::PENDING, self::IN_PROGRESS];

    /** Why a page has no content: the site's answer (it refused, the page is missing, it is too slow, robots.txt). */
    public const SITE_CLASSES = ['blocked', 'not_found', 'timeout', 'robots'];
    /** Why a page has no content that says nothing about the site: the job's or the API's side. */
    public const JOB_CLASSES = ['duplicate', 'busy', 'stopped', 'error'];

    /** @param list<string> $links */
    public function __construct(
        public readonly int $seq,
        public readonly string $url,
        public readonly string $state,
        public readonly ?string $finalUrl = null,
        public readonly ?string $canonicalUrl = null,
        public readonly ?string $duplicateOf = null,
        public readonly int $depth = 0,
        public readonly ?string $foundOn = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $errorClass = null,
        public readonly ?string $error = null,
        public readonly float $credits = 0.0,
        public readonly ?int $elapsedMs = null,
        public readonly ?int $bytes = null,
        public readonly ?string $title = null,
        public readonly array $links = [],
        public readonly ?int $linksTotal = null,
        public readonly ?string $sha256 = null,
        public readonly ?string $markdown = null,
        public readonly ?string $html = null,
        public readonly ?string $contentUrl = null,
        public readonly bool $contentExpired = false,
    ) {}

    /** @param array<string,mixed> $p one record of the answer's `pages` */
    public static function fromArray(array $p): self
    {
        if (!is_numeric($p['seq'] ?? null) || !is_string($p['url'] ?? null) || $p['url'] === '') {
            throw new CrawlError(CrawlError::UNAVAILABLE, 'GET /crawl/{id}/pages: a page record without seq or url');
        }
        $state = strtolower((string) ($p['state'] ?? ''));
        $str = static fn(string $k): ?string => is_string($p[$k] ?? null) && $p[$k] !== '' ? $p[$k] : null;
        $int = static fn(string $k): ?int => is_numeric($p[$k] ?? null) ? (int) $p[$k] : null;
        return new self(
            seq: (int) $p['seq'],
            url: (string) $p['url'],
            state: $state !== '' ? $state : self::PENDING,
            finalUrl: $str('final_url'),
            canonicalUrl: $str('canonical_url'),
            duplicateOf: is_scalar($p['duplicate_of'] ?? null) && (string) $p['duplicate_of'] !== '' ? (string) $p['duplicate_of'] : null,
            depth: (int) ($p['depth'] ?? 0),
            foundOn: $str('discovered_from'),
            httpStatus: $int('http_status'),
            errorClass: $str('error_class') !== null ? strtolower((string) $p['error_class']) : null,
            error: $str('error'),
            credits: is_numeric($p['credits'] ?? null) ? (float) $p['credits'] : 0.0,
            elapsedMs: $int('elapsed_ms'),
            bytes: $int('bytes'),
            title: $str('title'),
            links: self::links($p['links'] ?? []),
            linksTotal: $int('links_total'),
            sha256: $str('sha256'),
            markdown: is_string($p['markdown'] ?? null) ? $p['markdown'] : null,
            html: is_string($p['html'] ?? null) ? $p['html'] : null,
            contentUrl: $str('content_url'),
            contentExpired: (bool) ($p['content_expired'] ?? false),
        );
    }

    /** The address the page was read at in the end (after redirects). */
    public function address(): string { return $this->finalUrl ?? $this->url; }

    public function isDone(): bool { return $this->state === self::DONE; }

    /**
     * True when the record is final: not pending or in progress, and, for a state the client does
     * not know, once the job has finished (while it runs such a record may still change).
     */
    public function isSettled(bool $jobFinished): bool
    {
        if (in_array($this->state, self::UNSETTLED, true)) { return false; }
        return in_array($this->state, self::STATES, true) || $jobFinished;
    }

    /** True when the page was read and its content is in this record. */
    public function hasContent(): bool { return $this->markdown !== null || $this->html !== null; }

    /** True when the page was read but its content must be fetched from its signed link (a page over 2 MB). */
    public function contentElsewhere(): bool { return $this->contentUrl !== null && !$this->hasContent() && !$this->contentExpired; }

    /** The page's content as read (markdown or html; null: not in this record). */
    public function content(): ?string { return $this->markdown ?? $this->html; }

    /** The same page with its content (fetched from its link). */
    public function withContent(string $content, string $format): self
    {
        $args = get_object_vars($this);
        $args[$format === 'html' ? 'html' : 'markdown'] = $content;
        return new self(...$args);
    }

    /** The host a page belongs to, without www. */
    public function host(): string
    {
        $h = strtolower((string) parse_url($this->url, PHP_URL_HOST));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }

    /**
     * The page's links as addresses: the record gives them as strings, or as objects with a url
     * (or href). At most 300 are given; links_total says how many the page had.
     * @return list<string>
     */
    private static function links(mixed $links): array
    {
        $out = [];
        foreach (is_array($links) ? $links : [] as $l) {
            $u = is_string($l) ? $l : (is_array($l) ? ($l['url'] ?? $l['href'] ?? null) : null);
            if (is_string($u) && $u !== '') { $out[] = $u; }
        }
        return $out;
    }
}
