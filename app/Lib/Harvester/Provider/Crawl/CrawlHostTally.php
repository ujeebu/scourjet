<?php
namespace App\Lib\Harvester\Provider\Crawl;

/**
 * What a crawl's pages say about each host, for the host knowledge: an honest outcome, so a site
 * that refused the crawl is never counted as a site with nothing on it.
 *
 * Verdicts, first that applies:
 * - `read`: at least one page was read. Whether the host has the rows is for the reading and the
 *   extraction to say, never for the crawl.
 * - `listed`: sitemap mode: addresses listed, none read (by design).
 * - `refused`: no page read, and the site refused (blocked: 401, 403, 429, 503, a bot check) or its
 *   robots.txt disallows the pages. Never empty: the host is out of reach for this tool, not barren.
 * - `timeout`: no page read, and pages did not load in time.
 * - `missing`: no page read, and the addresses were not found (404, 410): the start address is wrong.
 * - `failed`: no page read, for another reason (error).
 * - `unread`: no page read for reasons of the job, not the site (stopped by a limit, busy, duplicate,
 *   still pending or in progress, a state not known here). It says nothing about the host.
 */
final class CrawlHostTally
{
    public const READ = 'read';
    public const LISTED = 'listed';
    public const REFUSED = 'refused';
    public const TIMEOUT = 'timeout';
    public const MISSING = 'missing';
    public const FAILED = 'failed';
    public const UNREAD = 'unread';

    /** @var array<string, array<string, float|int>> host => counts by state or error class, and credits */
    private array $hosts = [];

    /** @param iterable<CrawlPage> $pages */
    public static function of(iterable $pages): self
    {
        $t = new self();
        foreach ($pages as $p) { $t->add($p); }
        return $t;
    }

    public function add(CrawlPage $p): void
    {
        $h = $p->host();
        $this->hosts[$h] ??= ['pages' => 0, 'credits' => 0.0];
        $this->hosts[$h]['pages']++;
        $this->hosts[$h]['credits'] += $p->credits;
        // A page not read yet (pending, in progress) or in a state not known here says nothing about the host.
        $key = match (true) {
            in_array($p->state, [CrawlPage::DONE, CrawlPage::LISTED], true) => $p->state,
            in_array($p->state, CrawlPage::UNSETTLED, true) => CrawlPage::PENDING,
            $p->errorClass !== null => $p->errorClass,
            in_array($p->state, [CrawlPage::FAILED, CrawlPage::SKIPPED], true) => 'error',
            default => 'unknown',
        };
        $this->hosts[$h][$key] = ($this->hosts[$h][$key] ?? 0) + 1;
    }

    /** @return array<string, float|int> pages, credits, and a count per state (done, listed, pending) or error class */
    public function counts(string $host): array
    {
        return $this->hosts[$host] ?? ['pages' => 0, 'credits' => 0.0];
    }

    public function verdict(string $host): string
    {
        $c = $this->counts($host);
        $n = static fn(string ...$keys): int => (int) array_sum(array_map(static fn(string $k): int => (int) ($c[$k] ?? 0), $keys));
        return match (true) {
            $n('done') > 0 => self::READ,
            $n('listed') > 0 => self::LISTED,
            $n('blocked', 'robots') > 0 => self::REFUSED,
            $n('timeout') > 0 => self::TIMEOUT,
            $n('not_found') > 0 => self::MISSING,
            $n('error') > 0 => self::FAILED,
            default => self::UNREAD,
        };
    }

    /** @return array<string,string> host => verdict */
    public function verdicts(): array
    {
        $out = [];
        foreach (array_keys($this->hosts) as $h) { $out[$h] = $this->verdict($h); }
        return $out;
    }
}
