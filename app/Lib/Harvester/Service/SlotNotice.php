<?php
namespace App\Lib\Harvester\Service;

/**
 * How many searches can run at once and how many more can start now, in plain words, where a
 * search is started (Home, the first-search step of onboarding, Find more in a search), from the
 * real limits (PassSlots: SCOURJET_MAX_PASSES_PER_ACCOUNT and _PER_SERVER, or harvester.yml).
 *
 * The account's limit is the one shown. Self-hosted, the server is the user's own, so its limit
 * counts as theirs when no account limit is set; hosted, the server's limit is only said when it is
 * full. No limit at all: nothing is said. A search started while the slots are full is not refused:
 * it waits (SearchLoop queues it) and starts when a slot is free, and the words say so, the same as
 * the waiting search's own line (SearchCopy::queued).
 */
final class SlotNotice
{
    /** Who waits, where a new search is started (Home, onboarding). */
    public const NEW_SEARCH = 'A new search waits';
    /** Who waits, beside Find more or Retry on a search. */
    public const THIS_SEARCH = 'If you start it now, it waits';

    /** Hosted, the server's slots full while the account has room. */
    public const SERVER_BUSY = "All of ScourJet's search slots are busy right now";

    /**
     * The line for a workspace now, or null when no limit applies (or the slots can't be read).
     *
     * @return ?array{text:string, busy:bool}
     */
    public static function now(RunService $svc, string $workspaceId, bool $ownServer, string $start = self::NEW_SEARCH): ?array
    {
        try {
            $slots = $svc->searchLoop()?->slots();
            return $slots === null ? null : self::line($slots->outlook($workspaceId), $ownServer, $start);
        } catch (\Throwable $e) {
            error_log('SJ slot notice skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @param array{perServer:int, perAccount:int, server:int, account:int, waiting:int, full:null|'server'|'account'} $o PassSlots::outlook()
     * @param string $start who waits when the slots are full: NEW_SEARCH or THIS_SEARCH
     * @return ?array{text:string, busy:bool}
     */
    public static function line(array $o, bool $ownServer, string $start = self::NEW_SEARCH): ?array
    {
        [$limit, $running] = self::limit($o, $ownServer);
        $full = $o['full'];
        if ($full === 'server' && ($limit === 0 || (int) $o['perAccount'] > 0)) {
            return ['text' => self::SERVER_BUSY . '. ' . $start . ' and starts when one is free.', 'busy' => true];
        }
        if ($limit === 0) {
            return null;
        }
        if ($full !== null) {
            $waiting = (int) $o['waiting'];
            return ['text' => self::busyHead($limit) . ($waiting > 0
                ? ' and ' . number_format($waiting) . ($waiting === 1 ? ' more search is waiting. ' : ' more searches are waiting. ') . $start . ' its turn and starts when a slot is free.'
                : '. ' . $start . ' and starts when ' . ($limit === 1 ? 'it' : 'one') . ' is free.'), 'busy' => true];
        }
        $can = $limit === 1 ? '1 search can run at a time.' : number_format($limit) . ' searches can run at once.';
        if ($running <= 0) {
            return ['text' => $can . ' None is running now.', 'busy' => false];
        }
        $free = max(0, $limit - $running);
        return ['text' => $can . ' ' . number_format($running) . ($running === 1 ? ' is' : ' are') . ' running now, so you can start ' . number_format($free) . ' more.', 'busy' => false];
    }

    /** "Both search slots are busy" (2), "Your search slot is busy" (1), "All 3 search slots are busy". */
    public static function busyHead(int $limit): string
    {
        return match (true) {
            $limit === 1 => 'Your search slot is busy',
            $limit === 2 => 'Both search slots are busy',
            default      => 'All ' . number_format($limit) . ' search slots are busy',
        };
    }

    /**
     * The limit that is the user's and the passes counted against it: the account's; self-hosted
     * with no account limit, the server's.
     *
     * @return array{0:int, 1:int}
     */
    public static function limit(array $o, bool $ownServer): array
    {
        if ((int) $o['perAccount'] > 0) {
            return [(int) $o['perAccount'], (int) $o['account']];
        }
        return $ownServer && (int) $o['perServer'] > 0 ? [(int) $o['perServer'], (int) $o['server']] : [0, 0];
    }
}
