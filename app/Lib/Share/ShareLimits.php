<?php

namespace App\Lib\Share;

use App\Lib\Account\AttemptLimiter;
use App\Lib\Engine\Thresholds;

/**
 * The share links' limits (design section 4): links created per workspace in a day, and share pages viewed per client in a
 * minute. Counted in sliding windows (AttemptLimiter): the key, a workspace or a client's address, is never a file name,
 * only its keyed hash.
 */
final class ShareLimits
{
    private readonly AttemptLimiter $creates;
    private readonly AttemptLimiter $views;

    public function __construct(string $dir, private readonly int $linksPerDay, private readonly int $viewsPerMinute)
    {
        $this->creates = new AttemptLimiter($dir . '/create', 86400);
        $this->views = new AttemptLimiter($dir . '/view', 60);
    }

    /** Under the install's share files, with thresholds.json share.links_per_day and share.views_per_minute. */
    public static function installed(): self
    {
        return new self(ShareStore::installed()->root() . '/limits', (int) Thresholds::get('share.links_per_day'), (int) Thresholds::get('share.views_per_minute'));
    }

    public function mayCreate(string $workspaceId): bool
    {
        return $this->creates->blockedFor('ws:' . $workspaceId, $this->linksPerDay) === 0;
    }

    public function created(string $workspaceId): void
    {
        $this->creates->hit('ws:' . $workspaceId);
    }

    /** Counts a view by $client and answers 0, or, past the limit, the seconds before it may view again (not counted). */
    public function viewWait(string $client): int
    {
        $key = 'client:' . $client;
        $wait = $this->views->blockedFor($key, $this->viewsPerMinute);
        if ($wait === 0) { $this->views->hit($key); }
        return $wait;
    }
}
