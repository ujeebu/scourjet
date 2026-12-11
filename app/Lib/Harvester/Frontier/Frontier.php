<?php
namespace App\Lib\Harvester\Frontier;

use App\Lib\Clock;

/**
 * A search's sources, walked in rounds (breadth before depth).
 *
 * Each round runs at most `queries_per_round` SERP queries not searched yet, then reads the
 * other open cursors in priority order: cursors on lowered hosts last (lower(): deprioritised,
 * never blocked), then cursors not yet started first, then by their recent yield. Listings
 * found by the round's queries (or by earlier ones) are read in the same round, so listings
 * never wait behind a long queue of queries. Every host gets at most
 * `pages_per_round` pages a round, however many cursors point at it; its pages are spread over
 * its cursors. SERP queries read no host's pages and are not host-limited (one search each).
 *
 * The frontier belongs to one search. Loaded for another search (Find more), it rolls over:
 * open cursors keep their place, exhausted ones are rewound to recheck page 1 (they stay closed
 * when it is unchanged), cursors blocked by failed reads are reopened, dead ones and hosts that
 * may not be read stay closed. Loaded for any search, a cursor blocked by failures that were the AI
 * provider's (its last error says so: Llm\AiProviderFailure::said; written before such a failure
 * stopped counting against a source) is reopened where it stood, once (reopenedAfterAi()).
 *
 * Per host, the frontier also learns which wanted fields the host's listings leave empty while
 * their entries link a detail page (learnFields): those fields are read from the detail pages as
 * part of discovery. That is learned per search (a rolled-over frontier starts it over; the
 * cross-search knowledge is HostKnowledge).
 */
final class Frontier
{
    /** @var array<string, Cursor> id => cursor, in the order they joined */
    private array $cursors = [];
    /** @var array<string, true> cursors visited this round */
    private array $visited = [];
    /** The last step was a lead's follow-up: the next one is another source's, when there is one. */
    private bool $lastWasLead = false;
    /** @var array<string, int> host => pages read this round */
    private array $hostPages = [];
    /** New SERP queries run this round. */
    private int $roundQueries = 0;
    /** New searches picked this round that were typed searches, and plain ones (nextStep's $typed: alternation). */
    private int $roundTyped = 0;
    private int $roundPlain = 0;
    /** @var array<string, int> an added tool's steps picked this round (nextStep's $added: its own share, outside the plan's) */
    private array $roundAdded = [];
    /** @var array<string, true> cursors picked this round as an added tool's (their searches take none of the plan's queries) */
    private array $addedPicks = [];
    /**
     * host => what its listing pages yielded this search: rows, rows with a detail link, rows
     * without each wanted field, and the fields learned as held on its detail pages; what its
     * detail pages gave per field (pages read for it, pages that filled it), and the fields
     * dropped because they gave (almost) nothing; the fields a host qualified for relinking with
     * (relink), and those held on its detail pages once its rows gained their links (held).
     * @var array<string, array{rows:int, detail:int, missing:array<string,int>, detail_fields:list<string>, yield:array<string,array{0:int,1:int}>, dropped:list<string>, noted:list<string>, relink:list<string>, held:list<string>}>
     */
    private array $hosts = [];

    /**
     * Hosts read after the others in every round (deprioritised, never blocked), each with why:
     * a reason per owner (location relevance, the planner's self-check), so each owner lowers and
     * raises only its own. Kept when the frontier rolls over to a later search.
     * @var array<string, list<string>> bare host => reasons
     */
    private array $lowered = [];

    /** How long a drop holds in the later searches a frontier rolls over to (sites change). */
    public const DROP_TTL = 30 * 86400;

    /** True when this frontier was carried over from an earlier search (Find more). */
    public bool $rolledOver = false;

    /** @var list<array{id:string, host:string, value:string, error:string}> the cursors fromArray reopened after the AI provider's failures */
    private array $reopenedAfterAi = [];

    public function __construct(
        public readonly string $searchId = '',
        public readonly ?string $epoch = null,
    ) {}

    /**
     * The stored frontier for $searchId (a stored one of an earlier search rolls over, keeping
     * only its hosts' drops made within DROP_TTL of $now).
     */
    public static function fromArray(array $stored, string $searchId, ?int $now = null): self
    {
        $now ??= Clock::now();
        $f = new self($searchId, isset($stored['epoch']) ? (string) $stored['epoch'] : null);
        $carried = isset($stored['search_id']) && (string) $stored['search_id'] !== $searchId;
        $f->rolledOver = $carried;
        foreach ((array) ($stored['cursors'] ?? []) as $a) {
            if (!is_array($a)) { continue; }
            $c = Cursor::fromArray($a);
            if ($c->state === Cursor::BLOCKED && !$c->aiReopened && $c->lastError !== null && \App\Lib\Harvester\Llm\AiProviderFailure::said($c->lastError)) {
                // Blocked by failures the AI provider caused, not the source: open again where it stood, once.
                $f->reopenedAfterAi[] = ['id' => $c->id(), 'host' => $c->host, 'value' => $c->value, 'error' => $c->lastError];
                $c->state = Cursor::OPEN;
                $c->failures = 0;
                $c->lastError = null;
                $c->aiReopened = true;
            } elseif ($carried && $c->state === Cursor::EXHAUSTED) {
                $c->rewind();
            } elseif ($carried && $c->blockedByFailures()) {
                $c->state = Cursor::OPEN;   // failures may have been passing: try it again
                $c->failures = 0;
            }
            $f->add($c);
        }
        foreach ((array) ($stored['lowered'] ?? []) as $host => $why) {
            foreach ((array) $why as $w) { $f->lower((string) $host, (string) $w); }
        }
        foreach ((array) ($stored['hosts'] ?? []) as $host => $h) {
            if (!is_array($h)) { continue; }
            if ($carried) {
                // A later search starts afresh but keeps the recent drops: the detail pages that
                // seldom or never gave a field are not probed for it again until DROP_TTL passed
                // (a drop without a date is not kept).
                $at = array_filter(array_map('intval', (array) ($h['dropped_at'] ?? [])), static fn(int $t): bool => $t > 0 && $now - $t <= self::DROP_TTL);
                $dropped = array_values(array_intersect(array_map('strval', (array) ($h['dropped'] ?? [])), array_map('strval', array_keys($at))));
                if ($dropped !== []) {
                    $f->hosts[(string) $host] = ['dropped' => $dropped, 'dropped_at' => array_intersect_key($at, array_flip($dropped))] + self::newHost();
                }
                continue;
            }
            $f->hosts[(string) $host] = [
                'rows' => (int) ($h['rows'] ?? 0), 'detail' => (int) ($h['detail'] ?? 0),
                'missing' => array_map('intval', (array) ($h['missing'] ?? [])),
                'detail_fields' => array_values(array_map('strval', (array) ($h['detail_fields'] ?? []))),
                'yield' => array_map(static fn($y): array => [(int) ($y[0] ?? 0), (int) ($y[1] ?? 0)], (array) ($h['yield'] ?? [])),
                'dropped' => array_values(array_map('strval', (array) ($h['dropped'] ?? []))),
                'dropped_at' => array_map('intval', (array) ($h['dropped_at'] ?? [])),
                'noted' => array_values(array_map('strval', (array) ($h['noted'] ?? []))),
                'relink' => array_values(array_map('strval', (array) ($h['relink'] ?? []))),
                'held' => array_values(array_map('strval', (array) ($h['held'] ?? []))),
            ];
        }
        return $f;
    }

    /** @return list<array{id:string, host:string, value:string, error:string}> the cursors loading reopened after the AI provider's failures (their old error) */
    public function reopenedAfterAi(): array
    {
        return $this->reopenedAfterAi;
    }

    public function toArray(): array
    {
        return [
            'search_id' => $this->searchId,
            'epoch' => $this->epoch,
            'cursors' => array_values(array_map(static fn(Cursor $c) => $c->toArray(), $this->cursors)),
            'hosts' => $this->hosts,
        ] + ($this->lowered !== [] ? ['lowered' => $this->lowered] : []);
    }

    /**
     * The pages that ran a worker out of memory in this dataset's searches, with how many times
     * (FrontierService::noteCrash), those noted within DROP_TTL of $now: the next pass reads
     * such a page light, then skips it (Read\PageInProgress).
     *
     * @return array<string,int> page => times
     */
    public static function crashedPages(array $stored, ?int $now = null): array
    {
        $now ??= Clock::now();
        $out = [];
        foreach ((array) ($stored['crashed'] ?? []) as $url => $c) {
            if (!is_array($c) || (int) ($c['count'] ?? 0) <= 0 || $now - (int) ($c['at'] ?? 0) > self::DROP_TTL) { continue; }
            $out[(string) $url] = (int) $c['count'];
        }
        return $out;
    }

    /** Read $host after the other hosts in every round, for $why (one reason per owner). */
    public function lower(string $host, string $why): void
    {
        $host = self::bare($host);
        if ($host === '' || $why === '' || in_array($why, $this->lowered[$host] ?? [], true)) { return; }
        $this->lowered[$host][] = $why;
    }

    /** Take back $why's lowering of $host (null: every reason); a host with no reason left is read as any other. */
    public function raise(string $host, ?string $why = null): void
    {
        $host = self::bare($host);
        $left = $why === null ? [] : array_values(array_diff($this->lowered[$host] ?? [], [$why]));
        if ($left === []) { unset($this->lowered[$host]); } else { $this->lowered[$host] = $left; }
    }

    /** @return array<string, list<string>> the lowered hosts (bare) with why */
    public function lowered(): array
    {
        return $this->lowered;
    }

    /**
     * Tally a listing page's rows for its host and answer the wanted fields its detail pages
     * hold. Once the host's listings yielded at least $learnAfter rows, a wanted field is
     * detail-held when at least $missingShare of those rows lack it and at least as large a share
     * links its own detail page.
     *
     * @param list<array{fields: array<string,mixed>, detail: bool}> $rows
     * @param list<string> $wanted
     * @return list<string> the host's detail-held fields
     */
    public function learnFields(string $host, array $rows, array $wanted, int $learnAfter, float $missingShare): array
    {
        $host = self::bare($host);
        if ($host === '') { return []; }
        $h = $this->hosts[$host] ?? self::newHost();
        foreach ($rows as $r) {
            $h['rows']++;
            $h['detail'] += !empty($r['detail']) ? 1 : 0;
            foreach ($wanted as $f) {
                $v = $r['fields'][$f] ?? null;
                if ($v === null || $v === [] || (is_scalar($v) && trim((string) $v) === '')) {
                    $h['missing'][$f] = ($h['missing'][$f] ?? 0) + 1;
                }
            }
        }
        if ($h['rows'] >= max(1, $learnAfter)) {
            $fields = [];
            if ($h['detail'] / $h['rows'] >= $missingShare) {
                foreach ($wanted as $f) {
                    if (($h['missing'][$f] ?? 0) / $h['rows'] >= $missingShare) { $fields[] = $f; }
                }
            }
            $h['detail_fields'] = $fields;
        }
        $this->hosts[$host] = $h;
        return $this->detailFields($host);
    }

    /** @return array{rows:int, detail:int, missing:array<string,int>, detail_fields:list<string>, yield:array<string,array{0:int,1:int}>, dropped:list<string>, noted:list<string>, relink:list<string>, held:list<string>} */
    private static function newHost(): array
    {
        return ['rows' => 0, 'detail' => 0, 'missing' => [], 'detail_fields' => [], 'yield' => [], 'dropped' => [], 'dropped_at' => [], 'noted' => [], 'relink' => [], 'held' => []];
    }

    /**
     * Tally what a host's detail pages gave per field ($byField: field => [pages read for it,
     * pages that filled it]). A field read on $learnAfter pages or more that filled it on fewer
     * than $minFillRate of them is dropped for the host for the rest of the search, whoever said
     * its detail pages hold it, and stays dropped in the later searches this frontier rolls over to.
     *
     * @param array<string, array{0:int, 1:int}> $byField
     * @return list<string> the fields dropped now
     */
    public function noteDetailYield(string $host, array $byField, int $learnAfter, float $minFillRate = 0.1): array
    {
        $host = self::bare($host);
        if ($host === '' || $byField === []) { return []; }
        $h = $this->hosts[$host] ?? self::newHost();
        $dropped = [];
        foreach ($byField as $f => [$reads, $filled]) {
            $y = [($h['yield'][$f][0] ?? 0) + $reads, ($h['yield'][$f][1] ?? 0) + $filled];
            $h['yield'][$f] = $y;
            if ($y[0] >= max(1, $learnAfter) && $y[1] < $minFillRate * $y[0] && !in_array($f, $h['dropped'], true)) {
                $h['dropped'][] = (string) $f;
                $h['dropped_at'][(string) $f] = Clock::now();
                $dropped[] = (string) $f;
            }
        }
        $this->hosts[$host] = $h;
        return $dropped;
    }

    /** The fields this search told the host knowledge about (noteNoted), so a drop can take that back too. @param list<string> $fields */
    public function noteNoted(string $host, array $fields): void
    {
        $host = self::bare($host);
        if ($host === '') { return; }
        $h = $this->hosts[$host] ?? self::newHost();
        $h['noted'] = array_values(array_unique(array_merge($h['noted'], $fields)));
        $this->hosts[$host] = $h;
    }

    /** The fields a host qualified for relinking with: its rows lack their links and these fields. @param list<string> $fields */
    public function noteRelinkFields(string $host, array $fields): void
    {
        $host = self::bare($host);
        if ($host === '' || $fields === []) { return; }
        $h = $this->hosts[$host] ?? self::newHost();
        $h['relink'] = array_values(array_unique(array_merge($h['relink'], $fields)));
        $this->hosts[$host] = $h;
    }

    /** @return list<string> the fields the host qualified for relinking with this search */
    public function relinkFields(string $host): array
    {
        return $this->hosts[self::bare($host)]['relink'] ?? [];
    }

    /**
     * The host's rows gained links to their own pages: the fields it qualified for relinking with
     * are held on its detail pages for the rest of the search (dropped ones stay dropped).
     *
     * @return list<string> the fields held anew
     */
    public function holdRelinkFields(string $host): array
    {
        return $this->holdFields($host, $this->relinkFields($host));
    }

    /**
     * Hold $fields on the host's detail pages for the rest of the search (learned from the
     * dataset's stored rows, or from a relink); dropped ones stay dropped.
     *
     * @param list<string> $fields
     * @return list<string> the fields held anew
     */
    public function holdFields(string $host, array $fields): array
    {
        $host = self::bare($host);
        if ($host === '' || $fields === []) { return []; }
        $h = $this->hosts[$host] ?? self::newHost();
        $new = array_values(array_diff($fields, $h['held'], $h['detail_fields'], $h['dropped']));
        $h['held'] = array_values(array_unique(array_merge($h['held'], $new)));
        $this->hosts[$host] = $h;
        return $new;
    }

    /** @return list<string> the fields this search told the host knowledge its detail pages hold */
    public function notedFields(string $host): array
    {
        return $this->hosts[self::bare($host)]['noted'] ?? [];
    }

    /** True when the host's detail pages filled one of $fields at least once this search. @param list<string> $fields */
    public function detailYielded(string $host, array $fields): bool
    {
        foreach ($fields as $f) {
            if ((int) ($this->hosts[self::bare($host)]['yield'][$f][1] ?? 0) > 0) { return true; }
        }
        return false;
    }

    /** @return list<string> the fields dropped for the host this search (its detail pages seldom or never gave them) */
    public function droppedFields(string $host): array
    {
        return $this->hosts[self::bare($host)]['dropped'] ?? [];
    }

    /**
     * The listing cursors on $hosts (bare host => its rows' link share) that found entities and
     * may read their pages again in search $searchId to give those rows their detail links (see
     * Cursor::canRelink; null: a search not started yet).
     *
     * @param array<string, float> $hosts
     * @return list<Cursor>
     */
    public function relinkCursors(array $hosts, ?string $searchId = null): array
    {
        $out = [];
        foreach ($this->cursors as $c) {
            $host = self::bare($c->host);
            if (in_array($c->kind, [Cursor::LISTING, Cursor::SEED_URL], true) && isset($hosts[$host])
                && $c->newEntities + $c->merged > 0 && $c->canRelink($searchId ?? "\0new", (float) $hosts[$host])) {
                $out[] = $c;
            }
        }
        return $out;
    }

    /** @return list<string> the hosts whose listing pages were read again for links in some search */
    public function relinkedHosts(): array
    {
        $out = [];
        foreach ($this->cursors as $c) {
            if ($c->relinkSearch !== null) { $out[self::bare($c->host)] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /** @return list<string> the fields this search learned the host's detail pages hold (dropped ones left out) */
    public function detailFields(string $host): array
    {
        $h = $this->hosts[self::bare($host)] ?? null;
        return $h === null ? [] : array_values(array_diff(array_unique(array_merge($h['detail_fields'], $h['held'])), $h['dropped']));
    }

    /** @return list<string> the hosts this search learned to read detail pages on */
    public function detailHosts(): array
    {
        return array_values(array_map('strval', array_keys(array_filter($this->hosts, static fn(array $h) => array_diff(array_merge($h['detail_fields'], $h['held']), $h['dropped']) !== []))));
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** Adds a cursor; false when that source is already in the frontier. */
    public function add(Cursor $c): bool
    {
        $id = $c->id();
        if (isset($this->cursors[$id])) { return false; }
        $this->cursors[$id] = $c;
        if ($c->refreshLeft > 0) { $this->refreshes = true; }
        return true;
    }

    /** A walk of this frontier is or was read again for a refresh this pass: refreshPending looks (none: it never does). */
    private bool $refreshes = false;

    public function get(string $id): ?Cursor
    {
        return $this->cursors[$id] ?? null;
    }

    /** @return list<Cursor> */
    public function all(): array
    {
        return array_values($this->cursors);
    }

    /**
     * Bring the frontier in line with the plan's inputs: roots for new inputs join as new
     * cursors; plan roots no longer in the plan are pruned, with the listings they found.
     * Evaluator queries are not the plan's and stay.
     *
     * @param list<Cursor> $roots
     */
    public function syncRoots(array $roots): void
    {
        $keep = [];
        foreach ($roots as $r) {
            $keep[$r->id()] = true;
            $this->add($r);
        }
        $pruned = [];
        foreach ($this->cursors as $id => $c) {
            if ($c->parent === null && $c->origin === Cursor::FROM_PLAN && !isset($keep[$id])) {
                $pruned[$id] = true;
            }
        }
        if ($pruned === []) { return; }
        foreach ($this->cursors as $id => $c) {
            if (isset($pruned[$id]) || ($c->parent !== null && isset($pruned[$c->parent]))) {
                unset($this->cursors[$id]);
            }
        }
    }

    /**
     * A refresh session's first pass (the parked refresh_core: Refresh\RefreshSessions): every walk of a page that gave the
     * search rows (a listing, a seed page, a site's own search, a lead's own page) is read again from its first page, as far
     * as it was read (Cursor::reopenToRefresh), so its rows are seen again or found gone; so is a search whose results are
     * rows (Maps places, job postings), page by page. Web searches are not: the frontier's roll-over runs them again (they
     * are discovery), and crawl jobs and data API actions keep their own steps.
     *
     * @return list<Cursor> the walks reopened
     */
    public function reopenToRefresh(string $searchId): array
    {
        $out = [];
        foreach ($this->cursors as $c) {
            if (($c->isQuery() && !$c->resultsAreRows()) || $c->kind === Cursor::DATA_API || is_string($c->params['crawl'] ?? null)) { continue; }
            if ($c->newEntities + $c->merged <= 0) { continue; }
            if ($c->reopenToRefresh($searchId)) { $out[] = $c; }
        }
        if ($out !== []) { $this->refreshes = true; }
        return $out;
    }

    /**
     * A walk is still to be read again for the refresh, and may be now ($readable: not held for the rest of the pass): the
     * pass's other sources wait for it (CampaignStepper::eligible), so a refresh reads its proven sources first.
     *
     * @param callable(Cursor):bool $readable
     */
    public function refreshPending(callable $readable): bool
    {
        // No refresh in this pass (every pass that is no refresh session): nothing to look through, every step.
        if (!$this->refreshes) { return false; }
        foreach ($this->cursors as $c) {
            if ($c->refreshing() && $readable($c)) { return true; }
        }
        return false;
    }

    public function beginRound(): void
    {
        $this->visited = [];
        $this->hostPages = [];
        $this->roundQueries = 0;
        $this->roundTyped = 0;
        $this->roundPlain = 0;
        $this->roundAdded = [];
        $this->addedPicks = [];
        foreach ($this->cursors as $c) { $c->beginRound(); }
    }

    /**
     * The next cursor to read this round and how many pages it may read, or null when the
     * round is over. $eligible says whether an open cursor may be read in this pass (its host
     * not paused). New queries come first, at most $queriesPerRound of them a round; then the
     * listings, the new ones among them first.
     *
     * $typed (null: none) tells the plan's typed searches (a jobs, news or maps search of another
     * type than the search's own, a site search). They take turns with the plain web searches from
     * the round's first new query on (typed, plain, typed, plain... while both wait), so a plan
     * whose typed searches come after many web searches still runs them in its first rounds; and a
     * site search not read yet goes before the pages the searches found. Without $typed the order
     * is as it always was.
     *
     * $added (null: none; the tool policy's ToolPolicy::share) tells the steps of a tool added to the
     * plan: its new searches and the lead follow-ups under it (an answer engine's names). They run
     * alongside the plan's searches, never instead of them: on the tool's own share of each round
     * (`share` steps), never on the plan's $queriesPerRound; a tool that earned it (`ahead`: it
     * gave more right rows per credit than the plan's tools for the kind) takes turns with the plain
     * web searches as a typed one; any other waits for the plan's own work of the round (its new
     * searches and the pages they found) and runs only when none is left; with $holdBehind (the
     * plan's searches still have links to resolve) it is not given at all, so the round resolves
     * them first. One whose share of the pass's steps is due (`due`: a round can last the whole
     * pass, and the end of the plan's round then never comes) runs after the round's new searches,
     * before the plan's other pages, outside its share of the round.
     *
     * @param callable(Cursor):bool $eligible
     * @param ?callable(Cursor):bool $typed
     * @param ?callable(Cursor, Frontier):?array{tool: string, share: int, ahead: bool, due?: bool} $added
     * @return ?array{0: Cursor, 1: int}
     */
    public function nextStep(int $pagesPerRound, callable $eligible, int $queriesPerRound = PHP_INT_MAX, ?callable $typed = null, ?callable $added = null, bool $holdBehind = false): ?array
    {
        // Whose turn the round's next new search is: a typed one's while the round ran no more typed than plain ones.
        $typedTurn = $this->roundTyped <= $this->roundPlain;
        $pagesPerRound = max(1, $pagesPerRound);
        $queriesLeft = $this->roundQueries < max(1, $queriesPerRound);
        $order = 0;
        $candidates = [];
        $leads = [];
        $waiting = [];   // host => unvisited eligible cursors on it
        $tools = [];     // cursor id => the added tool it is a step of
        foreach ($this->cursors as $id => $c) {
            $order++;
            if (!$c->isOpen() || isset($this->visited[$id]) || !$eligible($c)) { continue; }
            // With $added (the tool policy's): a new search of a tool added to the plan (a search of another type, a site's own
            // search), or a lead's follow-up under one (an answer's names), runs on that tool's own share of the round, never on
            // the plan's queries; ahead or after the plan's own new searches as its share says (earned by its learned yield
            // against the plan's tools). A site's own search is a search too: unread, it was ranked as the plan's own site
            // searches are (before the pages the round's searches found), so one the policy only explored ran first.
            // A crawl job's steps and the pages it handed on (parked crawl_tool) run on the crawl's own share the same way.
            $crawl = is_string($c->params['crawl'] ?? null);
            $share = $added !== null && ($c->isLeadFollowUp() || $c->isQuery() || $c->kind === Cursor::SITE_SEARCH || $crawl) && !$c->started() ? $added($c, $this) : null;
            // An added tool that has not earned it but whose share of the pass's steps is due (`due`, ToolPolicy::due: a round
            // can last the whole pass) is not held to its share of the round.
            $due = $share !== null && !$share['ahead'] && !empty($share['due']);
            if ($share !== null) {
                if (!$due && ($this->roundAdded[$share['tool']] ?? 0) >= (int) $share['share']) { continue; }   // its share of the round is used
                $tools[$id] = $share['tool'];
            }
            // An added tool that has not earned it (exploring, or worse than the plan's searches): its steps wait for the
            // plan's own work of the round, its searches and the pages they found, never ahead of them.
            if ($share !== null && !$share['ahead']) {
                // Held while the plan's searches still have links to resolve: those pages are the plan's work of the round too.
                if ($holdBehind) { continue; }
                // Due on its share of the pass's steps: after the round's new searches, before the plan's other pages.
                if ($due) { $candidates[] = [1, 0, 0, 0, 0.0, $order, $c, false]; continue; }
                // Among them, as leads are followed: a lead's own page before another search for a lead.
                $candidates[] = [2, $c->isLeadFollowUp() && $c->isQuery() ? 1 : 0, 0, 0, 0.0, $order, $c, false];
                continue;
            }
            // A lead's follow-up (one read of its own page, else one search for it) waits for no round share:
            // the cheapest first (its link before a search for it), in the order the leads came.
            if ($c->isLeadFollowUp() && !$c->started()) { $leads[] = [$c->isQuery() ? 1 : 0, $order, $c]; continue; }
            $newQuery = $c->isQuery() && !$c->started();
            if ($newQuery && !$queriesLeft && $share === null) { continue; }   // the round's share of new queries is used
            // A page a crawl handed on is read from its saved copy: it takes none of its host's pages a round, nor waits on them.
            if ($c->host !== '' && !$c->isQuery() && !$crawl) {
                if (($this->hostPages[$c->host] ?? 0) >= $pagesPerRound) { continue; }
                $waiting[$c->host] = ($waiting[$c->host] ?? 0) + 1;
            }
            $low = $c->host !== '' && isset($this->lowered[self::bare($c->host)]) ? 1 : 0;
            // With $typed: a new search of the kind whose turn it is first; a site search not read yet before other pages.
            // An added tool's new search that earned it takes turns as a typed one.
            $isTyped = $share !== null ? true : ($typed !== null && $typed($c));
            $turn = $typed === null && $added === null ? 0 : ($newQuery ? ($isTyped === $typedTurn ? 0 : 1) : ($isTyped && !$c->started() ? 0 : 1));
            // A seller's customer-page search (buyer_sources: Discoverer::vendorSearches) follows up the search that found the seller:
            // it goes before the plan's other new searches, as a search's pages are read before the next search.
            if ($newQuery && is_string($c->params['vendor'] ?? null) && $c->params['vendor'] !== '') { $turn = -1; }
            $candidates[] = [$newQuery ? 0 : 1, $turn, $low, $c->started() ? 1 : 0, -$c->lastYield, $order, $c, $isTyped];
        }
        if ($candidates === [] && $leads === []) { return null; }
        // Leads are followed early: a lead follow-up after each other step, so confirming them never waits for the pass end.
        if ($leads !== [] && ($candidates === [] || !$this->lastWasLead)) {
            usort($leads, static fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $c = $leads[0][2];
            $this->visited[$c->id()] = true;
            $this->lastWasLead = true;
            $this->pickedAdded($c, $tools);
            return [$c, 1];
        }
        $this->lastWasLead = false;
        usort($candidates, static fn($a, $b) => array_slice($a, 0, 6) <=> array_slice($b, 0, 6));
        $c = $candidates[0][6];
        $this->visited[$c->id()] = true;
        $this->pickedAdded($c, $tools);
        if (($typed !== null || $added !== null) && $candidates[0][0] === 0) {
            if ($candidates[0][7]) { $this->roundTyped++; } else { $this->roundPlain++; }
        }
        if ($c->host === '' || $c->isQuery()) {
            return [$c, 1];
        }
        // A lead's own page under an added tool takes one page, as a lead's follow-up does; so does a crawl's page.
        if (isset($tools[$c->id()]) && ($c->isLeadFollowUp() || is_string($c->params['crawl'] ?? null))) { return [$c, 1]; }
        $left = $pagesPerRound - ($this->hostPages[$c->host] ?? 0);
        return [$c, max(1, intdiv($left, max(1, $waiting[$c->host] ?? 1)))];
    }

    /** A cursor that may step again this round (a crawl job still running, polled again when its turn comes). */
    public function again(Cursor $c): void
    {
        unset($this->visited[$c->id()]);
    }

    /** A step picked as an added tool's counts toward that tool's share of the round. @param array<string, string> $tools */
    private function pickedAdded(Cursor $c, array $tools): void
    {
        $tool = $tools[$c->id()] ?? null;
        if ($tool === null) { return; }
        $this->roundAdded[$tool] = ($this->roundAdded[$tool] ?? 0) + 1;
        $this->addedPicks[$c->id()] = true;
    }

    /** Lead follow-ups not read yet. @param callable(Cursor):bool|null $eligible */
    public function openLeads(?callable $eligible = null): int
    {
        $n = 0;
        foreach ($this->cursors as $c) {
            if ($c->isOpen() && $c->isLeadFollowUp() && !$c->started() && ($eligible === null || $eligible($c))) { $n++; }
        }
        return $n;
    }

    /**
     * Record what a step read: the pages count toward its host's share of the round, and a new
     * query that was searched counts toward the round's queries (a failed search does not).
     */
    public function stepped(Cursor $c, int $pages): void
    {
        // An added tool's search ran on its own share (nextStep's $added): none of the plan's queries.
        if ($c->isQuery() && $pages > 0 && $c->pagesRead === $pages && !isset($this->addedPicks[$c->id()])) {
            $this->roundQueries++;
        }
        $c->roundPages += $pages;
        // A lead's follow-up takes nothing of its host's round share (it waits for none: nextStep); nor does a crawl's page (a saved copy).
        if ($c->host !== '' && !$c->isQuery() && !$c->isLeadFollowUp() && !is_string($c->params['crawl'] ?? null)) {
            $this->hostPages[$c->host] = ($this->hostPages[$c->host] ?? 0) + $pages;
        }
        $c->lastYield = ($c->roundNew + $c->roundMerged) / max(1, $c->roundPages);
    }

    /**
     * The cursors this round read, for the plateau check. A query that only fanned out into
     * new cursors is left out: its listings answer for it; so is a cursor that read its pages
     * again for links.
     *
     * @return list<Cursor>
     */
    public function roundCursors(): array
    {
        $out = [];
        foreach ($this->visited as $id => $_) {
            $c = $this->cursors[$id] ?? null;
            if ($c !== null && $c->roundPages > 0 && !$c->roundExpanded && !$c->roundRelinked) { $out[] = $c; }
        }
        return $out;
    }

    /**
     * A stored frontier's cursors added up per host, most entities first: pages read (listing and
     * detail pages), new entities, merges, credits, and the host's state — open when any cursor on it is open, else
     * exhausted, dead or blocked, in that order. `adding` says an open cursor on it still found
     * entities in its last round; `error` is the last error of a blocked host. Searches (SERP
     * queries, which read no host's pages) are one entry with host '' once they ran.
     *
     * @return list<array{host:string, state:string, pages:int, new:int, merged:int, credits:float, adding:bool, error:?string}>
     */
    public static function hostTotals(array $stored): array
    {
        $rank = [Cursor::OPEN => 0, Cursor::EXHAUSTED => 1, Cursor::DEAD => 2, Cursor::BLOCKED => 3];
        $out = [];
        foreach ((array) ($stored['cursors'] ?? []) as $a) {
            if (!is_array($a)) { continue; }
            $c = Cursor::fromArray($a);
            $host = $c->isQuery() ? '' : $c->host;
            $h = $out[$host] ?? ['host' => $host, 'state' => Cursor::BLOCKED, 'pages' => 0, 'new' => 0, 'merged' => 0, 'credits' => 0.0, 'adding' => false, 'error' => null];
            if ($rank[$c->state] < $rank[$h['state']]) { $h['state'] = $c->state; }
            $h['pages'] += $c->pagesRead + $c->detailPages;
            $h['new'] += $c->newEntities;
            $h['merged'] += $c->merged;
            $h['credits'] += $c->credits;
            $h['adding'] = $h['adding'] || ($c->isOpen() && $c->lastYield > 0);
            if ($c->state === Cursor::BLOCKED && $c->lastError !== null) { $h['error'] = $c->lastError; }
            $out[$host] = $h;
        }
        if (isset($out['']) && $out['']['pages'] === 0) { unset($out['']); }   // no search ran yet
        foreach ($out as &$h) {
            if ($h['state'] !== Cursor::BLOCKED) { $h['error'] = null; }
            $h['credits'] = round($h['credits'], 2);
        }
        unset($h);
        $out = array_values($out);
        usort($out, static fn(array $a, array $b): int => [$b['new'] + $b['merged'], $a['host']] <=> [$a['new'] + $a['merged'], $b['host']]);
        return $out;
    }

    /** @param callable(Cursor):bool $eligible */
    public function hasOpen(callable $eligible): bool
    {
        foreach ($this->cursors as $c) {
            if ($c->isOpen() && $eligible($c)) { return true; }
        }
        return false;
    }

    /** True while a query that may run has not been searched yet. @param callable(Cursor):bool $eligible */
    public function hasUnstartedQuery(callable $eligible): bool
    {
        foreach ($this->cursors as $c) {
            if ($c->isOpen() && $c->isQuery() && !$c->started() && $eligible($c)) { return true; }
        }
        return false;
    }

    /** True once every open cursor that may be read has been read at least once. @param callable(Cursor):bool $eligible */
    public function breadthDone(callable $eligible): bool
    {
        foreach ($this->cursors as $c) {
            if ($c->isOpen() && !$c->started() && $eligible($c)) { return false; }
        }
        return true;
    }
}
