<?php
namespace App\Lib\Harvester\Frontier;

use App\Lib\Harvester\Discovery\DiscoveryInput;

/**
 * One walkable source in the frontier: a seed URL, a listing found by a SERP query, a SERP
 * query (web, maps or jobs) or a site search. It remembers where its walk stands (the next URL
 * and page), what it yielded (pages, new entities, merges, credits), its last error and a hash
 * of its first page, so a later pass resumes it and Find more can tell whether it changed.
 *
 * States: open (more to read), exhausted (no next page, or a page added nothing the source had
 * not already returned), dead (pages that added nothing to the dataset, see Discoverer) and
 * blocked (MAX_FAILURES failed reads in a row, or a host that may not be read). A read the AI
 * provider could not serve is not the source's failure and never counts (Discoverer).
 */
final class Cursor
{
    public const SEED_URL = 'seed_url';
    public const LISTING = 'listing';
    public const SERP_QUERY = 'serp_query';
    public const MAPS_QUERY = 'maps_query';
    public const JOBS_QUERY = 'jobs_query';
    public const SITE_SEARCH = 'site_search';
    /** A data API's records for one query (Engine\DataApi\DataApiTool, the parked data_apis): no host's pages are read. */
    public const DATA_API = 'data_api';

    public const OPEN = 'open';
    public const EXHAUSTED = 'exhausted';
    public const DEAD = 'dead';
    public const BLOCKED = 'blocked';

    /** Where a root cursor came from: the plan (pruned when a plan version drops it) or the evaluator. */
    public const FROM_PLAN = 'plan';
    public const FROM_EVALUATOR = 'evaluator';
    /** A root the tool policy added (Discovery\ToolPolicy): not the plan's, so a new plan version never prunes it. */
    public const FROM_POLICY = 'policy';

    /** Entry signatures kept per cursor (enough to see a source serve an earlier page again). */
    private const SEEN_CAP = 2000;

    /** Failed reads in a row (across passes) before a cursor is blocked. */
    public const MAX_FAILURES = 3;

    public string $state = self::OPEN;
    /** The URL of the next page to read (null: the start URL). */
    public ?string $next = null;
    /** The number of the next page to read (1 = not started). */
    public int $page = 1;
    public int $pagesRead = 0;
    /** Detail pages read after this cursor's listing pages (discovery reads; not walk position). */
    public int $detailPages = 0;
    public int $newEntities = 0;
    public int $merged = 0;
    public float $credits = 0.0;
    public ?string $lastError = null;
    /** Failed reads (or searches) in a row; any successful read resets it. */
    public int $failures = 0;
    /**
     * Opened again once by Frontier::fromArray after it was blocked by failures that were the AI provider's (its last error
     * said so, Llm\AiProviderFailure: written before such a failure stopped counting against a source); never again.
     */
    public bool $aiReopened = false;
    /** Hash of the entry names on page 1 (for a query: of its result links). */
    public ?string $page1Hash = null;
    /** Reopened by Find more: page 1 is read again and the cursor closes if it is unchanged. */
    public bool $recheck = false;
    /** Pages still to read again from page 1 to give earlier rows their detail links (0: none). */
    public int $relinkLeft = 0;
    /** The state the cursor goes back to once those pages are read again. */
    public ?string $relinkState = null;
    /** The search that last read its pages again for detail links, and its host's link share then. */
    public ?string $relinkSearch = null;
    public ?float $relinkShare = null;
    /** Pages the walk had read before its first re-read for links: what any re-read reads at most. */
    public ?int $extent = null;
    /** The furthest page of the walk read so far (1 = its first): how far a refresh reads it again. */
    public int $walked = 0;
    /**
     * Pages still to read again from page 1 for a refresh session (the parked refresh_core: Refresh\RefreshSessions): the
     * listing's rows are seen again, or found gone (0: none). The closing rules for pages that add nothing do not apply to
     * them; after them the cursor goes back to its state (refreshState), an open one walking on.
     */
    public int $refreshLeft = 0;
    public ?string $refreshState = null;
    /** The refresh session that last read the walk again. */
    public ?string $refreshSearch = null;
    /** Consecutive pages that added nothing to the dataset. */
    public int $emptyStreak = 0;
    /** @var array<string, true> signatures of the entries this source already returned, oldest first */
    public array $seen = [];
    /** Hash of the previous page's identity set (a repeated page ends the walk). */
    public ?string $prevIds = null;
    /**
     * @var array<string, true> the entry names this walk's earlier pages gave, oldest first: a
     * later page that gives none but these is the same page served again (knowsAll())
     */
    public array $names = [];
    /** New entities plus merges per page over the cursor's last round (its priority). */
    public float $lastYield = 0.0;

    // Per-round tallies (not persisted).
    public int $roundPages = 0;
    public int $roundNew = 0;
    public int $roundMerged = 0;
    /** True when the round's step only fanned out into new cursors (it adds no entities itself). */
    public bool $roundExpanded = false;
    /** True when the round's step read pages again for links (expected to add little: not dry). */
    public bool $roundRelinked = false;

    /**
     * @param string $kind one of the kind constants
     * @param string $value the start URL, the query text, or the site search label
     * @param string $host the host walked; '' for SERP queries (no host's pages are read)
     * @param array<string,mixed> $params SERP options for a query; {site, search} for a site search
     * @param ?string $parent the query cursor a listing came from
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $value,
        public readonly string $host = '',
        public readonly array $params = [],
        public readonly string $origin = self::FROM_PLAN,
        public readonly ?string $parent = null,
    ) {}

    /** A lead's follow-up: the read of an entry's own page (its link), or the search for it, queued to confirm the entry. */
    public function isLeadFollowUp(): bool
    {
        return is_string($this->params['lead'] ?? null) && $this->params['lead'] !== '';
    }

    public function id(): string
    {
        return self::idFor($this->kind, $this->value, $this->params);
    }

    /** One id per source: a URL is one source whether it is a seed or a search result. */
    public static function idFor(string $kind, string $value, array $params = []): string
    {
        $key = match ($kind) {
            self::SEED_URL, self::LISTING => 'url:' . $value,
            self::SITE_SEARCH             => 'site:' . json_encode(self::sorted($params)),
            default                       => 'q:' . $value . ($params !== [] ? ':' . json_encode(self::sorted($params)) : ''),
        };
        return substr(sha1($key), 0, 16);
    }

    /**
     * The root cursor for a discovery input. A query's kind follows its search type (maps and
     * jobs results are rows already); $serpOpts are the job's SERP options it runs with.
     */
    public static function forInput(DiscoveryInput $in, array $serpOpts = [], string $origin = self::FROM_PLAN): self
    {
        // A "query" that is already a URL is a seed listing page (walked, never searched).
        if ($in->kind === 'url' || ($in->kind === 'query' && preg_match('#^https?://#i', $in->value))) {
            return new self(self::SEED_URL, $in->value, self::hostOf($in->value), [], $origin);
        }
        if ($in->kind === 'site-search') {
            $site = strtolower((string) ($in->params['site'] ?? ''));
            return new self(self::SITE_SEARCH, $in->value, $site, $in->params, $origin);
        }
        $opts = array_merge($serpOpts, $in->params);
        $kind = match ((string) ($opts['search_type'] ?? '')) {
            'maps'  => self::MAPS_QUERY,
            'jobs'  => self::JOBS_QUERY,
            default => self::SERP_QUERY,
        };
        return new self($kind, $in->value, '', $in->params, $origin);
    }

    public function isQuery(): bool
    {
        return in_array($this->kind, [self::SERP_QUERY, self::MAPS_QUERY, self::JOBS_QUERY], true);
    }

    public function isOpen(): bool
    {
        return $this->state === self::OPEN;
    }

    /** Read at least once (for a query: searched once). */
    public function started(): bool
    {
        return $this->pagesRead > 0;
    }

    public function close(string $state, ?string $error = null): void
    {
        $this->state = $state;
        if ($error !== null) { $this->lastError = $error; }
        $this->relinkLeft = 0;   // a walk that ends ends a re-read too
        $this->relinkState = null;
        $this->refreshLeft = 0;
        $this->refreshState = null;
    }

    /** A search whose results are rows themselves: Maps places, job postings. */
    public function resultsAreRows(): bool
    {
        return in_array($this->kind, [self::MAPS_QUERY, self::JOBS_QUERY], true);
    }

    /** Being read again for a refresh session (reopenToRefresh), pages of it still to read. */
    public function refreshing(): bool
    {
        return $this->refreshLeft > 0 && $this->state === self::OPEN;
    }

    /**
     * Read the walk again from page 1 for refresh session $searchId (the parked refresh_core), as far as it was read
     * (walked; a walk recorded before that was kept: its extent, else its pages read), whatever its state but a host that
     * may not be read: its rows are seen again or found gone. Once a session. False when it is not reopened.
     */
    public function reopenToRefresh(string $searchId): bool
    {
        // Of the searches, only those whose results are rows (Maps places, job postings) are run again: their rows are seen
        // again there. A web search's results are pages, read as walks of their own.
        if (($this->isQuery() && !$this->resultsAreRows()) || $this->refreshSearch === $searchId) { return false; }
        if ($this->state === self::BLOCKED && !$this->blockedByFailures()) { return false; }
        $pages = $this->walked > 0 ? $this->walked : ($this->extent ?? $this->pagesRead);
        if ($pages <= 0) { return false; }
        $this->refreshLeft = $pages;
        $this->refreshSearch = $searchId;
        // Where it goes back to: a walk rewound only to recheck its page 1 (Find more) or blocked was done with; an open one walks on.
        $this->refreshState = $this->recheck || $this->state === self::BLOCKED ? self::EXHAUSTED : $this->state;
        $this->state = self::OPEN;
        $this->recheck = false;
        $this->relinkLeft = 0;
        $this->relinkState = null;
        $this->failures = 0;
        $this->next = null;
        $this->page = 1;
        $this->emptyStreak = 0;
        $this->seen = [];
        $this->prevIds = null;
        $this->names = [];
        return true;
    }

    /**
     * Every one of a page's entry names was given by this walk's earlier pages: a page that
     * names nothing new is an earlier page again (a site that ignores the page parameter, read
     * in other words by the reader), whatever values its entries are read with.
     *
     * @param list<string> $names the page's entry names, folded (CandidateRows::names)
     */
    public function knowsAll(array $names): bool
    {
        if ($names === []) { return false; }
        foreach ($names as $n) {
            if (!isset($this->names[$n])) { return false; }
        }
        return true;
    }

    /** @param list<string> $names a page's entry names, kept for knowsAll() */
    public function rememberNames(array $names): void
    {
        foreach ($names as $n) {
            unset($this->names[$n]);
            $this->names[$n] = true;
        }
        while (count($this->names) > self::SEEN_CAP) { unset($this->names[array_key_first($this->names)]); }
    }

    /** True when the entry signature is new for this source (and remembers it). */
    public function remember(string $sig): bool
    {
        if (isset($this->seen[$sig])) { return false; }
        $this->seen[$sig] = true;
        if (count($this->seen) > self::SEEN_CAP) { unset($this->seen[array_key_first($this->seen)]); }
        return true;
    }

    /**
     * A read (or search) failed: the cursor stays open and is skipped for the rest of the pass,
     * until MAX_FAILURES failures in a row block it.
     */
    public function failed(string $error): void
    {
        $this->lastError = $error;
        $this->failures++;
        if ($this->failures >= self::MAX_FAILURES) {
            $this->state = self::BLOCKED;
        }
    }

    /** A read (or search) answered: the failure streak is over. */
    public function succeeded(): void
    {
        $this->failures = 0;
    }

    /** Blocked after failed reads (not a host that may not be read): Find more tries it again. */
    public function blockedByFailures(): bool
    {
        return $this->state === self::BLOCKED && $this->failures >= self::MAX_FAILURES;
    }

    /**
     * True when the cursor may read its pages again for its rows' detail links in search
     * $searchId: it read pages, isn't blocked, wasn't re-read in that search, and its host's
     * rows' link share ($share) improved since its last re-read (none: any share).
     */
    public function canRelink(string $searchId, float $share): bool
    {
        return !$this->isQuery() && $this->pagesRead > 0 && $this->state !== self::BLOCKED && $this->relinkSearch !== $searchId
            && ($this->relinkShare === null || $share > $this->relinkShare);
    }

    /** The pages a re-read for links reads: the walk's extent before its first re-read. */
    public function relinkPages(): int
    {
        return $this->extent ?? $this->pagesRead;
    }

    /**
     * Read the walk's pages again, from page 1, whatever the cursor's state (see canRelink):
     * earlier rows from them lack their detail links. Closing rules for pages that add nothing
     * don't apply to those pages; after them the cursor goes back to its state (an open one
     * walks on). The re-read is marked with the search and the host's link share.
     */
    public function reopenToRelink(string $searchId, float $share): bool
    {
        // A walk being read again for a refresh is not read again for links meanwhile: after it, it may be.
        if ($this->refreshing() || !$this->canRelink($searchId, $share)) {
            return false;
        }
        $this->extent ??= $this->pagesRead;
        $this->relinkLeft = $this->extent;
        $this->relinkSearch = $searchId;
        $this->relinkShare = $share;
        // A cursor rewound only to recheck its page 1 (Find more) was exhausted.
        $this->relinkState = $this->recheck ? self::EXHAUSTED : $this->state;
        $this->state = self::OPEN;
        $this->recheck = false;
        $this->next = null;
        $this->page = 1;
        $this->emptyStreak = 0;
        $this->seen = [];
        $this->prevIds = null;
        $this->names = [];
        return true;
    }

    /** Back to page 1, keeping the counts and the page-1 hash (Find more's recheck). */
    public function rewind(): void
    {
        $this->state = self::OPEN;
        $this->recheck = true;
        $this->next = null;
        $this->page = 1;
        $this->emptyStreak = 0;
        $this->seen = [];
        $this->prevIds = null;
        $this->names = [];
    }

    public function beginRound(): void
    {
        $this->roundPages = 0;
        $this->roundNew = 0;
        $this->roundMerged = 0;
        $this->roundExpanded = false;
        $this->roundRelinked = false;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id(), 'kind' => $this->kind, 'value' => $this->value, 'host' => $this->host,
            'params' => $this->params, 'origin' => $this->origin, 'parent' => $this->parent,
            'state' => $this->state, 'next' => $this->next, 'page' => $this->page,
            'pages_read' => $this->pagesRead, 'detail_pages' => $this->detailPages, 'new_entities' => $this->newEntities, 'merged' => $this->merged,
            'credits' => $this->credits, 'last_error' => $this->lastError, 'page1_hash' => $this->page1Hash,
            'recheck' => $this->recheck, 'empty_streak' => $this->emptyStreak, 'seen' => array_keys($this->seen),
            'failures' => $this->failures,
            'prev_ids' => $this->prevIds, 'names' => array_keys($this->names), 'last_yield' => $this->lastYield,
            'relink_left' => $this->relinkLeft, 'relink_state' => $this->relinkState,
            'relink_search' => $this->relinkSearch, 'relink_share' => $this->relinkShare, 'extent' => $this->extent,
        ] + ($this->walked > 0 ? ['walked' => $this->walked] : [])
          + ($this->refreshSearch !== null ? ['refresh_left' => $this->refreshLeft, 'refresh_state' => $this->refreshState, 'refresh_search' => $this->refreshSearch] : [])
          + ($this->aiReopened ? ['ai_reopened' => true] : []);
    }

    public static function fromArray(array $a): self
    {
        $c = new self(
            (string) ($a['kind'] ?? self::SEED_URL), (string) ($a['value'] ?? ''), (string) ($a['host'] ?? ''),
            (array) ($a['params'] ?? []), (string) ($a['origin'] ?? self::FROM_PLAN),
            isset($a['parent']) ? (string) $a['parent'] : null,
        );
        $state = (string) ($a['state'] ?? self::OPEN);
        $c->state = in_array($state, [self::OPEN, self::EXHAUSTED, self::DEAD, self::BLOCKED], true) ? $state : self::OPEN;
        $c->next = isset($a['next']) ? (string) $a['next'] : null;
        $c->page = max(1, (int) ($a['page'] ?? 1));
        $c->pagesRead = (int) ($a['pages_read'] ?? 0);
        $c->detailPages = (int) ($a['detail_pages'] ?? 0);
        $c->newEntities = (int) ($a['new_entities'] ?? 0);
        $c->merged = (int) ($a['merged'] ?? 0);
        $c->credits = (float) ($a['credits'] ?? 0);
        $c->lastError = isset($a['last_error']) ? (string) $a['last_error'] : null;
        $c->page1Hash = isset($a['page1_hash']) ? (string) $a['page1_hash'] : null;
        $c->recheck = (bool) ($a['recheck'] ?? false);
        $c->emptyStreak = (int) ($a['empty_streak'] ?? 0);
        $c->seen = array_fill_keys(array_map('strval', (array) ($a['seen'] ?? [])), true);
        $c->failures = (int) ($a['failures'] ?? 0);
        $c->prevIds = isset($a['prev_ids']) ? (string) $a['prev_ids'] : null;
        $c->names = array_fill_keys(array_map('strval', (array) ($a['names'] ?? [])), true);
        $c->lastYield = (float) ($a['last_yield'] ?? 0);
        $c->relinkLeft = max(0, (int) ($a['relink_left'] ?? 0));
        $c->relinkState = isset($a['relink_state']) ? (string) $a['relink_state'] : null;
        $c->relinkSearch = isset($a['relink_search']) ? (string) $a['relink_search'] : null;
        $c->relinkShare = isset($a['relink_share']) ? (float) $a['relink_share'] : null;
        $c->extent = isset($a['extent']) ? (int) $a['extent'] : null;
        $c->walked = max(0, (int) ($a['walked'] ?? 0));
        $c->refreshLeft = max(0, (int) ($a['refresh_left'] ?? 0));
        $c->refreshState = isset($a['refresh_state']) ? (string) $a['refresh_state'] : null;
        $c->refreshSearch = isset($a['refresh_search']) ? (string) $a['refresh_search'] : null;
        $c->aiReopened = !empty($a['ai_reopened']);
        return $c;
    }

    public static function hostOf(string $url): string
    {
        return strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
    }

    private static function sorted(array $a): array
    {
        ksort($a);
        return $a;
    }
}
