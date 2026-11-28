<?php
namespace App\Lib\Notify;

/**
 * Notifications that ask for a decision, and how each one ends. A notification asks for one of
 * three decisions about one search (its dataset and its SearchState id):
 *   plan      "Your plan is ready": Proceed, or Cancel
 *   go_ahead  "Your search needs a decision" (the strip's "Waiting for your OK"): Go ahead, or Finish here
 *   top_up    "You're out of credits": top up, then Retry
 * It is resolved once that decision is made, by any path, on any page or device: the search no
 * longer waits on it (Proceed, Go ahead, Cancel, Stop, Finish here, Retry, Start over, delete) or,
 * for top_up, a paid top-up covers its next pass (or, self-hosted, the key has credits again). Resolved, it is read and shows how it ended (a quiet
 * pill, "Plan approved"), never "Needs you". A later decision of the same search is a new
 * notification: resolution is keyed on the search id and the decision, and only touches the ones
 * not resolved yet.
 *
 * Two ways in, one rule: DatasetRecords reports every change of a search's state (transition,
 * exact, at the moment it happens), and the bell's feed settles any still open whose search has
 * moved on since (settled: a safety net for records written before this existed, a deleted
 * dataset, a top-up made elsewhere).
 */
final class DecisionNotices
{
    public const PLAN     = 'plan';
    public const GO_AHEAD = 'go_ahead';
    public const TOP_UP   = 'top_up';

    /** The decision an event's notification asks for, or null for one that only informs. */
    public static function ofEvent(string $event, array $summary = []): ?string
    {
        return match ($event) {
            'plan_ready'     => self::PLAN,
            'needs_decision' => self::GO_AHEAD,
            'cap_halt'       => ($summary['stopReason'] ?? null) === 'out_of_credits' ? self::TOP_UP : null,
            default          => null,
        };
    }

    /** The decision a stored record asks for: its own, else (records from before) its event's. */
    public static function ofRecord(array $n): ?string
    {
        $d = (string) ($n['decision'] ?? '');
        if (in_array($d, [self::PLAN, self::GO_AHEAD, self::TOP_UP], true)) { return $d; }
        if (isset($n['kind']) && $n['kind'] !== 'decision') { return null; }
        return match ((string) ($n['event'] ?? '')) {
            'plan_ready'     => self::PLAN,
            'needs_decision' => self::GO_AHEAD,
            default          => null,
        };
    }

    /**
     * The decision a search waits on now, as [searchId, decision], or null when it waits on none.
     *
     * @param array<string,mixed> $search SearchState::toArray() ([] when the dataset has none)
     * @return array{0:string, 1:string}|null
     */
    public static function open(array $search): ?array
    {
        if (!isset($search['id'], $search['status'])) { return null; }
        $sid = (string) $search['id'];
        if ($search['status'] === 'waiting' && is_array($search['pending'] ?? null)) {
            return [$sid, !empty($search['pending']['review']) ? self::PLAN : self::GO_AHEAD];
        }
        if ($search['status'] === 'stopped' && ($search['stopReason'] ?? null) === 'out_of_credits') {
            return [$sid, self::TOP_UP];
        }
        return null;
    }

    /**
     * How a decision asked of search $sid ended, read from the state its search moved to just then
     * (DatasetRecords reports each change as it is written). Null while it still waits on it.
     *
     * @param array<string,mixed>|null $next the search's new state; null when the dataset was deleted
     */
    public static function transition(string $decision, string $sid, ?array $next): ?string
    {
        if (($moved = self::moved($decision, $sid, $next)) !== false) { return $moved; }
        $status = (string) $next['status'];
        $why = (string) ($next['stopReason'] ?? '');
        return match ($decision) {
            self::PLAN => match (true) {
                $status === 'running'                              => 'approved',
                $status === 'done' && $why === 'stopped_by_user'   => 'cancelled',
                $status === 'done' && $why === 'finished_by_user'  => 'finished',
                default                                            => 'handled',
            },
            self::GO_AHEAD => match (true) {
                $status === 'running'                              => 'approved',
                $status === 'done' && $why === 'stopped_by_user'   => 'stopped',
                $status === 'done'                                 => 'finished',   // Finish here (a declined fill keeps its reason)
                default                                            => 'handled',
            },
            default => match (true) {
                in_array($status, ['running', 'waiting'], true)    => 'retried',
                $status === 'done' && $why === 'stopped_by_user'   => 'stopped',
                default                                            => 'handled',
            },
        };
    }

    /**
     * How a decision asked of search $sid ended, read from where its search is now, maybe several
     * steps later: what that state proves, else plainly "handled". Null while it still waits on it.
     * $sid '' (a record from before search ids were kept) reads the search as it is now.
     *
     * @param array<string,mixed>|null $now the search now; null when the dataset was deleted
     */
    public static function settled(string $decision, string $sid, ?array $now): ?string
    {
        if ($sid === '' && $now !== null && isset($now['id'])) { $sid = (string) $now['id']; }
        if (($moved = self::moved($decision, $sid, $now)) !== false) { return $moved; }
        $status = (string) $now['status'];
        $why = (string) ($now['stopReason'] ?? '');
        $passes = (int) ($now['passes'] ?? 0);
        return match ($decision) {
            // Out of the plan card, the same search only goes on through Proceed, or ends by Cancel or Finish.
            self::PLAN, self::GO_AHEAD => match (true) {
                in_array($status, ['running', 'paused', 'stopped', 'waiting'], true) => 'approved',
                $status === 'done' && $why === 'stopped_by_user' && $passes === 0 && $decision === self::PLAN => 'cancelled',
                $status === 'done' && !in_array($why, ['stopped_by_user', 'finished_by_user'], true) && $decision === self::PLAN => 'approved',
                default => 'handled',
            },
            default => in_array($status, ['running', 'waiting', 'paused'], true) || ($status === 'stopped' && $why !== 'out_of_credits')
                ? 'retried' : 'handled',
        };
    }

    /**
     * What both readings share: the dataset is gone, its search was cleared (Start over) or replaced
     * by a new one, or it still waits on this decision (null). False: read the state.
     *
     * @return string|null|false
     */
    private static function moved(string $decision, string $sid, ?array $search): string|null|false
    {
        if ($search === null) { return 'deleted'; }
        if (!isset($search['id'], $search['status'])) { return 'started_over'; }
        if ((string) $search['id'] !== $sid) { return 'restarted'; }
        $open = self::open($search);
        return $open !== null && $open[1] === $decision ? null : false;
    }

    /**
     * Settle the workspace's open ones whose search has moved on since (settled), and, for top_up,
     * the ones whose search the account can pay for again: $covers(datasetId), asked only for an
     * open top_up whose search still waits on it; they end as $paidHow (topped_up after a paid
     * top-up, covered when the balance is only seen to cover it again). $searchOf reads a dataset's
     * search now ([] when it has none, null when the dataset is gone) and throws when it can't be
     * read: nothing is decided for that one.
     *
     * @param \Closure(string):?array        $searchOf
     * @param (\Closure(string):bool)|null   $covers
     * @return int how many it resolved
     */
    public static function reconcile(NotificationStore $store, string $wid, \Closure $searchOf, ?\Closure $covers = null, string $paidHow = 'covered'): int
    {
        $hows = [];
        foreach ($store->openDecisions($wid) as $n) {
            $decision = self::ofRecord($n);
            $ds = (string) ($n['datasetId'] ?? '');
            if ($decision === null || $ds === '' || (string) ($n['id'] ?? '') === '') { continue; }
            try { $now = $searchOf($ds); } catch (\Throwable) { continue; }
            $how = self::settled($decision, (string) ($n['searchId'] ?? ''), $now);
            if ($how === null && $decision === self::TOP_UP && $covers !== null) {
                try { $paid = (bool) $covers($ds); } catch (\Throwable) { $paid = false; }
                if ($paid) { $how = $paidHow; }
            }
            if ($how !== null) { $hows[(string) $n['id']] = $how; }
        }
        return $store->resolveIds($wid, $hows);
    }

    /**
     * The search's page is open and in view: the notifications asking for the decision it shows
     * now are read (NotificationStore::markOnScreen; not handled). Nothing when it waits on none.
     *
     * @param \Closure(string):?array $searchOf
     */
    public static function onScreen(NotificationStore $store, string $wid, string $datasetId, \Closure $searchOf): int
    {
        try { $now = $searchOf($datasetId); } catch (\Throwable) { return 0; }
        $open = $now !== null ? self::open($now) : null;
        return $open === null ? 0 : $store->markOnScreen($wid, $datasetId, $open[0], $open[1]);
    }

    /**
     * How the web layer reads a dataset's search for reconcile and onScreen: the dataset's record in
     * the storage ([] when it has no search, null when it is gone). A malformed id, or a dataset of
     * another workspace, throws: nothing is decided for it.
     *
     * @return \Closure(string):?array
     */
    public static function searchOf(string $wid, ?string $storageDir = null): \Closure
    {
        $base = $storageDir ?: (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet');
        return static function (string $datasetId) use ($wid, $base): ?array {
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $datasetId) !== 1) { throw new \InvalidArgumentException('Not a dataset id'); }
            $f = $base . '/datasets/' . $datasetId . '.json';
            if (!is_file($f)) { return null; }
            $d = \App\Lib\Harvester\Repository\File\AtomicFile::readJson($f);
            if ((string) ($d['workspaceId'] ?? '') !== $wid) { throw new \RuntimeException('Another workspace\'s dataset'); }
            return is_array($d['search'] ?? null) ? $d['search'] : [];
        };
    }

    /** The pill a resolved notification shows: how it ended, in a word or two. */
    public static function label(string $decision, string $how): string
    {
        return match ($how) {
            'approved'     => $decision === self::PLAN ? 'Plan approved' : 'Approved',
            'cancelled'    => 'Cancelled',
            'stopped'      => 'Stopped by you',
            'finished'     => 'Finished here',
            'retried'      => 'Retried',
            'topped_up'    => 'Topped up',
            'covered'      => 'Credits available',
            'started_over' => 'Started over',
            'restarted'    => 'Started again',
            'deleted'      => 'Deleted',
            default        => 'Handled',
        };
    }

    /** The line a resolved notification shows after the search's name, in place of its call to act. */
    public static function line(string $decision, string $how): string
    {
        return match ($how) {
            'approved'     => $decision === self::PLAN ? 'You approved the plan.' : 'You said go ahead.',
            'cancelled'    => 'You cancelled it.',
            'stopped'      => 'You stopped it.',
            'finished'     => 'You finished it here.',
            'retried'      => 'You retried it.',
            'topped_up'    => 'You topped up. Open it and Retry to carry on.',
            'covered'      => 'Your credits cover it again. Open it and Retry to carry on.',
            'started_over' => 'It was started over.',
            'restarted'    => 'It was started again.',
            'deleted'      => 'It was deleted.',
            default        => 'Nothing more is needed here.',
        };
    }
}
