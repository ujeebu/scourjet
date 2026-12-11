<?php
namespace App\Lib\Harvester\Service\Pass;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Run;

/**
 * Who ends a pass, on its run's summary: between a pass's run leaving "running" and its fold into its search (afterPass),
 * its process still works on it (its pass end: the cuts, the row-kind net's AI, the self-check), and only that process folds
 * it. The worker marks its run when it starts it; failRun and the reaper take it over when they end it; each marks it done
 * just before its own afterPass. Any other process (a read's orphan fold, a Resume, the key ledger's sweep) folds or settles
 * a pass only once it is foldable: its process is gone and it ended longer ago than the idle limit (a process that cannot be
 * seen counts as gone), or it ended longer ago than LIMIT whatever its process (one stuck, or a pid reused); or done, and
 * the process that marked it done is gone, or is this one, or marked it longer ago than the idle limit. A process that marked
 * its pass end done is folding it (the duplicate check, the decision: seconds on a large search), so until then its pass is
 * no orphan (prod 2026-12-10: every page that opened meanwhile folded it too).
 * A run with no mark (a pass ended before this mark existed, or before it started) is foldable as before.
 */
final class PassEnd
{
    public const KEY = 'pass_end';
    /** A pass end longer than this is never waited on (its AI calls are bounded; an hour is far past any). */
    public const LIMIT = 3600;

    /** $summary with this process marked as the one that ends the pass, from now. @param array<string,mixed> $summary @return array<string,mixed> */
    public static function begin(array $summary, ?int $now = null): array
    {
        $summary[self::KEY] = ['pid' => function_exists('getmypid') ? (int) getmypid() : 0, 'at' => $now ?? Clock::now()];
        return $summary;
    }

    /**
     * $summary with its pass end marked done, from now: its process folds it next, and its fold may come from anyone once that
     * process is gone (foldable). @param array<string,mixed> $summary @return array<string,mixed>
     */
    public static function done(array $summary, ?int $now = null): array
    {
        if (is_array($summary[self::KEY] ?? null)) { $summary[self::KEY]['done'] = true; $summary[self::KEY]['done_at'] = $now ?? Clock::now(); }
        return $summary;
    }

    /**
     * Whether a process other than the pass's own may fold it (or settle what it spent) now. $alive tells whether a
     * process exists; $staleAfter is the idle limit (RunCoordinator::STALE_SECONDS).
     * @param \Closure(int): bool $alive
     */
    public static function foldable(Run $run, \Closure $alive, int $staleAfter, ?int $now = null): bool
    {
        $mark = $run->summary[self::KEY] ?? null;
        if (!is_array($mark)) { return true; }
        $now ??= Clock::now();
        if (!empty($mark['done'])) {
            // Done: its process folds it now, unless it is gone (or is the one asking), or it was marked long ago.
            $pid = (int) ($mark['pid'] ?? 0);
            $me = function_exists('getmypid') ? (int) getmypid() : 0;
            return !isset($mark['done_at']) || $pid <= 0 || $pid === $me || !$alive($pid) || $now - (int) $mark['done_at'] > $staleAfter;
        }
        $ended = $run->finishedAt !== null ? strtotime($run->finishedAt, Clock::now()) : false;
        $since = max((int) ($mark['at'] ?? 0), $ended === false ? 0 : $ended);
        if ($now - $since > self::LIMIT) { return true; }
        $pid = (int) ($mark['pid'] ?? 0);
        return !($pid > 0 && $alive($pid)) && $now - $since > $staleAfter;
    }
}
