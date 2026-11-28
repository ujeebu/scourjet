<?php
namespace App\Lib\Harvester\Provider\Crawl;

/**
 * One answer of GET /crawl/{id}/pages: page records in a stable order, and where the next read
 * starts (next_after) and whether there is more (has_more). An answer carries at most 8 MB of
 * content and stops before a page that would pass it, so fewer pages than asked never means the
 * end: has_more does. A reader stops anywhere and resumes from next_after later.
 *
 * While a job runs, a record may still be pending or in progress, and next_after already points
 * past it (seen live: one in-progress record, next_after 1, has_more false). A reader takes the
 * settled records only (the ones before the first unsettled record: settled()) and keeps
 * settledCursor() as where it resumes, so a page is never passed over while it is still being
 * read, nor handled twice.
 */
final class CrawlPageBatch
{
    /** @param list<CrawlPage> $pages */
    public function __construct(
        public readonly string $jobId,
        public readonly string $status,
        public readonly bool $finished,
        public readonly array $pages,
        public readonly int $nextAfter,
        public readonly bool $hasMore,
        public readonly int $after = 0,
    ) {}

    /** @param array<string,mixed> $j the answer @param int $after the cursor it was asked from */
    public static function fromArray(array $j, int $after): self
    {
        if (!is_array($j['pages'] ?? null)) {
            throw new CrawlError(CrawlError::UNAVAILABLE, 'GET /crawl/{id}/pages: no pages list in the answer');
        }
        $pages = [];
        foreach ($j['pages'] as $p) {
            if (is_array($p)) { $pages[] = CrawlPage::fromArray($p); }
        }
        // next_after is the API's; without it, the last record's seq (never behind where it was asked from).
        $next = is_numeric($j['next_after'] ?? null) ? (int) $j['next_after'] : ($pages !== [] ? end($pages)->seq : $after);
        return new self(
            jobId: (string) ($j['job_id'] ?? ''),
            status: (string) ($j['status'] ?? ''),
            finished: (bool) ($j['finished'] ?? false),
            pages: $pages,
            nextAfter: max($after, $next),
            hasMore: (bool) ($j['has_more'] ?? false),
            after: $after,
        );
    }

    /** The records before the first unsettled one (pending, in progress): final, to be handled now. @return list<CrawlPage> */
    public function settled(): array
    {
        $out = [];
        foreach ($this->pages as $p) {
            if (!$p->isSettled($this->finished)) { break; }
            $out[] = $p;
        }
        return $out;
    }

    /** Where a reader resumes: after the last settled record (next_after when every record is settled). */
    public function settledCursor(): int
    {
        $settled = $this->settled();
        if (count($settled) === count($this->pages)) { return $this->nextAfter; }
        return $settled === [] ? $this->after : end($settled)->seq;
    }

    /**
     * True when nothing more will come: no more records now and the job has finished. A job
     * still running has no more records yet (has_more false) but will list more later.
     */
    public function isLast(): bool
    {
        return !$this->hasMore && $this->finished;
    }
}
