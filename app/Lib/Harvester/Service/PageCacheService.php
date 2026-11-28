<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Read\PageCache;

/**
 * The pages each search reads, saved on this server (one directory per dataset) so none is paid
 * for twice. With no directory, pages aren't saved.
 */
final class PageCacheService
{
    private int $ttlDays;
    private int $maxMb;
    private ?int $maxTotalMb;

    /** Sizes follow harvester.yml cache.ttl_days / cache.max_mb / cache.max_total_mb. */
    public function __construct(private readonly ?string $dir = null, int $ttlDays = 7, int $maxMb = 200, ?int $maxTotalMb = null)
    {
        $this->ttlDays = max(1, $ttlDays);
        $this->maxMb = max(1, $maxMb);
        $this->maxTotalMb = $maxTotalMb !== null ? max(1, $maxTotalMb) : null;
    }

    /** Days a saved page stays fresh unless a search's Limits set their own. */
    public function ttlDays(): int { return $this->ttlDays; }

    /**
     * The dataset's saved pages as its current search reads them: fresh for the search's
     * freshness (Setup, Limits), and for a search that exists to find changes (Find more, a
     * scheduled repeat) only the pages it fetched itself. Null when pages aren't saved.
     */
    public function pageCache(Dataset $ds): ?PageCache
    {
        if ($this->dir === null || !preg_match('/^[A-Za-z0-9_-]+$/', $ds->id)) {
            return null;
        }
        $ttl = (int) ($ds->budget['cache_ttl_days'] ?? 0);
        $started = !empty($ds->search['freshReads']) ? strtotime((string) ($ds->search['startedAt'] ?? ''), Clock::now()) : false;
        return new PageCache($this->dir . '/' . $ds->id, $ttl > 0 ? $ttl : $this->ttlDays, $this->maxMb,
            $started !== false ? $started : null, null, $this->maxTotalMb);
    }

    /** Remove a dataset's saved pages. */
    public function clearPageCache(string $datasetId): void
    {
        if ($this->dir !== null && preg_match('/^[A-Za-z0-9_-]+$/', $datasetId)) {
            PageCache::clear($this->dir . '/' . $datasetId);
        }
    }
}
