<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Account\Edition;
use App\Lib\Harvester\HarvesterConfig;

/**
 * How long a search's saved pages are reused and when they are deleted (harvester.yml cache.ttl_days and
 * cache.delete_after_days, the search's Limits: cache_ttl_days):
 *
 * - Reused: for the search's own days (Setup, Limits), else ttl_days. Hosted, never longer than delete_after_days, so a
 *   page is never reused past the day it is deleted (the privacy notice: "deleted 30 days after they were read").
 * - Deleted: delete_after_days after the page was read, by the daily retention sweep, in every search whether or not it
 *   runs again. Self-hosted, a search whose Limits reuse pages longer keeps them as long as it reuses them.
 *
 * Hosted or not is read when asked (Edition::isHosted).
 */
final class PageRetention
{
    /** The most days the Limits can set, self-hosted. */
    public const MAX_SETTING = 365;

    public function __construct(
        private readonly int $ttlDays = 7,
        private readonly int $deleteAfterDays = 30,
        private readonly ?bool $hosted = null,
    ) {}

    public static function fromConfig(HarvesterConfig $cfg, ?bool $hosted = null): self
    {
        return new self($cfg->cacheTtlDays(), $cfg->cacheDeleteAfterDays(), $hosted);
    }

    /** Days a saved page of a search with this budget (Dataset::$budget) is reused. @param array<string, mixed> $budget */
    public function reuseDays(array $budget = []): int
    {
        $own = (int) ($budget['cache_ttl_days'] ?? 0);
        $days = max(1, $own > 0 ? $own : $this->ttlDays);
        return $this->hosted() ? min($days, $this->deleteAfter()) : $days;
    }

    /** Days after it was read that a saved page of a search with this budget is deleted. @param array<string, mixed> $budget */
    public function deleteAfterDays(array $budget = []): int
    {
        return $this->hosted() ? $this->deleteAfter() : max($this->deleteAfter(), $this->reuseDays($budget));
    }

    /** The most days Setup, Limits lets a search reuse its pages: hosted, delete_after_days. */
    public function maxSetting(): int
    {
        return $this->hosted() ? min(self::MAX_SETTING, $this->deleteAfter()) : self::MAX_SETTING;
    }

    private function deleteAfter(): int
    {
        return max(1, $this->deleteAfterDays);
    }

    /** Whether this install is the hosted edition (the constructor's answer, else the edition's). */
    public function hosted(): bool
    {
        return $this->hosted ?? Edition::isHosted();
    }
}
