<?php
namespace App\Lib\Harvester\Domain;

use App\Lib\Clock;

final class SearchState
{
    public const STATUSES = ['planning', 'running', 'paused', 'waiting', 'done', 'stopped'];

    /**
     * The most passes a search runs: a guardrail against a loop that never ends (passes that keep finding a row for no credit
     * and no time), never a limit the person sets. Their limits are rows, credits and time.
     */
    public const MAX_PASSES = 1000;

    /**
     * The version of the limits a search keeps. Limits kept before (no limits_v) carry a count of passes that was a limit of its
     * own (10 by default, or Setup's "Max runs"): read again, it is the guardrail's (MAX_PASSES), so a search saved then, or
     * started again from one, no longer ends after its tenth pass.
     */
    public const LIMITS_V = 2;

    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly ?string $stopReason,
        public readonly string $startedAt,
        public readonly int $activeSeconds,
        public readonly int $passes,
        public readonly float $credits,
        public readonly int $rows,
        public readonly array $limits,
        public readonly ?array $pending,
        public readonly ?string $error,
        /**
         * @var array<string, array{rows:int, credits:float, seconds:int, pages?:int, merged?:int, filled?:int, ai_unavailable?:true}>
         * runId => what that pass added, in pass order (pages: pages it fetched; merged: listings
         * merged into stored rows; filled: empty fields it filled; ai_unavailable: the AI provider
         * could not serve it, so it never counts as a pass without progress)
         */
        public readonly array $passLog = [],
        /**
         * While `planning`: who is planning it. ['token' => ?string (null = dispatched, not yet
         * claimed by a worker), 'pid' => ?int, 'at' => int (unix time of dispatch/claim),
         * 'stage' => reading_request|choosing_sources|drafting_plan|starting (absent until claimed),
         * 'stage_at' => int]. Null otherwise.
         */
        public readonly ?array $planner = null,
        /**
         * The search exists to find changes (Find more, a scheduled repeat): it reads no page
         * saved before it started (PageCache notBefore); the pages it reads are saved fresh.
         */
        public readonly bool $freshReads = false,
        /**
         * Set when the search is done: what it found and what would come next (SearchLoop).
         * {entities, fields: {name: {filled, total}}, sources: [{host, state, pages, new, merged,
         * credits}], open_sources, next: [plain sentences]}. Null before.
         */
        public readonly ?array $summary = null,
        /** What the error is about, when it names something: the host a worker ran out of memory reading. Cleared with the error. */
        public readonly ?string $errorDetail = null,
        /**
         * The confirmed rows the search keeps (Service\KeptRows): not cut, no requested range or item
         * left unconfirmed. The row limit, its stop and the next pass's row target count these; `rows`
         * counts every row the passes added. Null until a pass is folded.
         */
        public readonly ?int $kept = null,
        /**
         * While `running` with no pass started: the pass is waiting for a slot (Service\PassSlots).
         * ['by' => 'server'|'account', 'since' => unix time, 'fill' => ?list<string> (a fill-only
         * pass's fields)]. Null otherwise.
         */
        public readonly ?array $queued = null,
        /**
         * Columns added while a pass ran, to fill for the rows found so far (Setup's "Also fill it
         * for the rows found so far"): the next pass's gap fill does it; when the pass that ran
         * ends the search instead, a fill-only pass does (SearchLoop::afterPass). Null otherwise.
         *
         * @var list<string>|null
         */
        public readonly ?array $fillAfter = null,
        /**
         * A refresh session (the parked refresh_core: Refresh\RefreshSessions): Find more or a scheduled repeat that reads
         * the dataset's proven sources again and tells what changed since it began. ['by' => find_more|schedule, 'at' =>
         * unix time, 'occurrence' => the Go scheduler's occurrence id, when it started it]. Null for every other search.
         */
        public readonly ?array $refresh = null,
        /**
         * The search's first look (Service\FirstLook): its first pass taken with tight limits before the plan card waits for
         * Proceed, when the request's reading is not sure. ['state' => running|shown|skipped|none, ...] (FirstLook says each).
         * Null for a search that takes none.
         */
        public readonly ?array $sample = null,
    ) {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown search status: {$status}");
        }
    }

    /**
     * The limits every search has. A search made over the API carries more, each absent otherwise (and then
     * nothing changes): hold_first_pass (bool: it always waits before its first pass, SearchLoop::begin),
     * allowance_credits (int: what its last approval granted, from there; its passes run under its spend
     * guard), ceiling_credits (int: the public limits.max_credits, a ceiling over page and AI credits
     * together, never the page-only max_credits), no_approvals (bool: a paid run that never waits; it ends
     * allowance_spent), planning_budget ({hard, soft}: its planning's guard) and guard_id (the search session
     * its spend guard is kept under: its planning's, kept through begin).
     */
    /**
     * Limits the person lifted (Simo, 2026-12-10: "unlimited credits (limited by plan limits), or unlimited rows. The only
     * thing the user would always have to constrain would be time."): Setup's No limit, the home form's emptied field, a
     * decision's New limit. A search with no row limit never ends on rows; one with no credit limit never asks about credits and
     * never ends on them (hosted, the account's balance and plan still stop it; self-hosted, the Ujeebu key's balance). Its time
     * limit is never lifted. The figure stays saved beside the flag, so setting the limit again offers the last one.
     */
    public const NO_ROW_LIMIT = 'no_row_limit';
    public const NO_CREDIT_LIMIT = 'no_credit_limit';

    /** The row limit in $limits, null when the person lifted it. */
    public static function rowLimit(array $limits): ?int
    {
        return !empty($limits[self::NO_ROW_LIMIT]) ? null : max(0, (int) ($limits['max_rows'] ?? 0));
    }

    /** Whether $limits hold a credit limit (none when the person lifted it). */
    public static function creditsLimited(array $limits): bool
    {
        return empty($limits[self::NO_CREDIT_LIMIT]);
    }

    /**
     * A search's row limit from its dataset's search record and saved budget: the session's when it has begun, else the
     * budget's; null when lifted or none is set (0).
     * @param array<string, mixed> $search @param array<string, mixed> $budget
     */
    public static function rowLimitOf(array $search, array $budget): ?int
    {
        $l = is_array($search['limits'] ?? null) ? $search['limits'] : [];
        $n = isset($l['max_rows']) ? self::rowLimit($l) : (!empty($budget[self::NO_ROW_LIMIT]) ? null : (int) ($budget['max_rows'] ?? 0));
        return $n !== null && $n > 0 ? $n : null;
    }

    public static function defaultLimits(): array
    {
        return ['max_rows' => 500, 'max_credits' => 3000, 'max_passes' => self::MAX_PASSES,
            // max_seconds: the run's time limit (TimeLimit: 20 minutes unless the search sets another, at most 24 hours).
            // Approval is about spend: Ujeebu credits and AI cost (in US dollars); time asks only past an hour, as a backstop.
            // The AI limit is $3.50 since AI costs are the API's own count (2026-11-17): the $2.00 it was, at that count,
            // asked about 1.75 times sooner than before, so it was raised by the under-count to ask as it did.
            'max_seconds' => TimeLimit::DEFAULT_SECONDS, 'ask_credits' => 1000, 'ask_ai_usd' => 3.5, 'ask_seconds' => 3600,
            'limits_v' => self::LIMITS_V];
    }

    public static function fresh(array $limits): self
    {
        return new self(bin2hex(random_bytes(8)), 'planning', null, gmdate('c', Clock::now()), 0, 0, 0.0, 0,
            array_replace(self::defaultLimits(), $limits), null, null);
    }

    /** The AI cost the passes spent, in US dollars. */
    public function aiUsd(): float
    {
        return (float) array_sum(array_map(static fn(array $p): float => (float) ($p['llm_usd'] ?? 0.0), $this->passLog));
    }

    /** Kept limits as read now (LIMITS_V): the defaults under them, an old count of passes the guardrail's. */
    private static function limitsRead(array $kept): array
    {
        if ($kept !== [] && (int) ($kept['limits_v'] ?? 1) < self::LIMITS_V) {
            $kept['max_passes'] = self::MAX_PASSES;
            $kept['limits_v'] = self::LIMITS_V;
        }
        return array_replace(self::defaultLimits(), $kept);
    }

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'], (string) $a['status'], isset($a['stopReason']) ? (string) $a['stopReason'] : null,
            (string) ($a['startedAt'] ?? ''), (int) ($a['activeSeconds'] ?? 0), (int) ($a['passes'] ?? 0),
            (float) ($a['credits'] ?? 0), (int) ($a['rows'] ?? 0),
            self::limitsRead((array) ($a['limits'] ?? [])),
            isset($a['pending']) ? (array) $a['pending'] : null,
            isset($a['error']) ? (string) $a['error'] : null,
            array_map(static fn($p) => [
                'rows' => (int) ($p['rows'] ?? 0), 'credits' => (float) ($p['credits'] ?? 0), 'seconds' => (int) ($p['seconds'] ?? 0),
            ] + array_map('intval', array_intersect_key((array) $p, ['pages' => 0, 'merged' => 0, 'filled' => 0]))
              + (isset($p['llm_usd']) ? ['llm_usd' => (float) $p['llm_usd']] : [])
              // A pass the AI provider could not serve (SearchLoop::fold): never a pass without progress.
              + (!empty($p['ai_unavailable']) ? ['ai_unavailable' => true] : []), (array) ($a['passLog'] ?? [])),
            isset($a['planner']) ? (array) $a['planner'] : null,
            !empty($a['freshReads']),
            isset($a['summary']) && is_array($a['summary']) ? self::summaryFrom($a['summary']) : null,
            isset($a['error'], $a['errorDetail']) ? (string) $a['errorDetail'] : null,
            isset($a['kept']) ? (int) $a['kept'] : null,
            isset($a['queued']) && is_array($a['queued']) ? $a['queued'] : null,
            isset($a['fillAfter']) && is_array($a['fillAfter']) && $a['fillAfter'] !== [] ? array_values(array_map('strval', $a['fillAfter'])) : null,
            isset($a['refresh']) && is_array($a['refresh']) ? $a['refresh'] : null,
            isset($a['sample']) && is_array($a['sample']) ? $a['sample'] : null,
        );
    }

    /** A stored summary as it was saved (JSON storage drops the zero fraction of the credits). */
    private static function summaryFrom(array $s): array
    {
        foreach ((array) ($s['sources'] ?? []) as $i => $src) {
            if (is_array($src) && isset($src['credits'])) { $s['sources'][$i]['credits'] = (float) $src['credits']; }
        }
        return $s;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'status' => $this->status, 'stopReason' => $this->stopReason,
            'startedAt' => $this->startedAt, 'activeSeconds' => $this->activeSeconds, 'passes' => $this->passes,
            'credits' => $this->credits, 'rows' => $this->rows, 'limits' => $this->limits,
            'pending' => $this->pending, 'error' => $this->error, 'passLog' => $this->passLog,
            'planner' => $this->planner,
        ] + ($this->freshReads ? ['freshReads' => true] : []) + ($this->summary !== null ? ['summary' => $this->summary] : [])
            + ($this->errorDetail !== null ? ['errorDetail' => $this->errorDetail] : [])
            + ($this->kept !== null ? ['kept' => $this->kept] : [])
            + ($this->queued !== null ? ['queued' => $this->queued] : [])
            + ($this->fillAfter !== null ? ['fillAfter' => $this->fillAfter] : [])
            + ($this->refresh !== null ? ['refresh' => $this->refresh] : [])
            + ($this->sample !== null ? ['sample' => $this->sample] : []);
    }

    public function with(array $patch): self
    {
        $g = fn(string $k, $d) => array_key_exists($k, $patch) ? $patch[$k] : $d;
        return new self(
            $this->id, $g('status', $this->status), $g('stopReason', $this->stopReason), $this->startedAt,
            $g('activeSeconds', $this->activeSeconds), $g('passes', $this->passes), $g('credits', $this->credits),
            $g('rows', $this->rows), $g('limits', $this->limits), $g('pending', $this->pending), $g('error', $this->error),
            $g('passLog', $this->passLog), $g('planner', $this->planner), (bool) $g('freshReads', $this->freshReads),
            $g('summary', $this->summary),
            // A new error (or none) drops the old one's detail unless it brings its own.
            array_key_exists('errorDetail', $patch) ? $patch['errorDetail'] : (array_key_exists('error', $patch) ? null : $this->errorDetail),
            $g('kept', $this->kept),
            $g('queued', $this->queued),
            $g('fillAfter', $this->fillAfter),
            $g('refresh', $this->refresh),
            $g('sample', $this->sample),
        );
    }

    public function isActive(): bool
    {
        return $this->status === 'planning' || $this->status === 'running';
    }
}
