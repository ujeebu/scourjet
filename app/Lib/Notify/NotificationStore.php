<?php
namespace App\Lib\Notify;

use App\Lib\Clock;

/**
 * In-app notification feed, per workspace (in the hosted edition, one workspace per account).
 * File-backed so the detached run worker can append events that the web layer (nav bell) then
 * reads. Best-effort and capped — a dropped record or a missed flag under concurrent write is
 * acceptable here.
 *
 * Record: {id, ts, seen, read, event, kind, title, body, datasetId}, and for one that asks for a
 * decision (DecisionNotices) also {name, searchId, decision}, then {resolved: {how, at}} once that
 * decision is made: it is read from then on and shows how it ended. The web layer polls feed()
 * (GET /notifications) for the bell's count and the page toasts.
 *
 * Two states, as Ujeebu's own dashboard has them:
 *   seen  the bell's panel was opened while the notification was in it (markSeen). The badge
 *         counts the ones not seen yet, so opening the panel clears it.
 *   read  the person opened the notification (or its action), or pressed Mark all as read
 *         (markRead, markAllRead). Until then it keeps its unread look, seen or not.
 * Read is always seen too. A decision that resolves itself (resolve), and the decision a search's
 * page shows while it is open (markOnScreen), make it read. Records written before `seen` existed
 * had one flag, `read`, set when the panel had shown them: they count as seen when read and as
 * neither when not (normalize), and are written back with both at the next change.
 *
 * Every change is a read, a change and a write under the workspace's lock file, so a worker adding
 * one while the web layer resolves or reads another loses neither.
 */
final class NotificationStore
{
    private string $dir;

    public function __construct(?string $storageDir = null)
    {
        $base = $storageDir
            ?: (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet');
        $this->dir = $base . '/notifications';
    }

    private function file(string $wid): string
    {
        if (!is_dir($this->dir)) { @mkdir($this->dir, 0777, true); }
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $wid) ?: 'default';
        return $this->dir . '/' . $safe . '.json';
    }

    /**
     * Read the list, let $change edit it, write it back if $change says so (returns true), all
     * under the workspace's lock (a leaf lock: nothing else is taken inside it). Without the lock
     * file (an unwritable directory) it goes ahead unlocked, as before: best effort.
     *
     * @param callable(list<array<string,mixed>>&):bool $change
     */
    private function edit(string $wid, callable $change): void
    {
        $file = $this->file($wid);
        $h = @fopen(substr($file, 0, -5) . '.lock', 'ce');
        if ($h !== false && !flock($h, LOCK_EX)) { fclose($h); $h = false; }
        try {
            $list = $this->all($wid);
            if ($change($list)) { self::write($file, $list); }
        } finally {
            if ($h !== false) { flock($h, LOCK_UN); fclose($h); }
        }
    }

    /** @return list<array<string,mixed>> newest-first, each with both states (normalize) */
    public function all(string $wid): array
    {
        $f = $this->file($wid);
        if (!is_file($f)) { return []; }
        $d = json_decode((string) file_get_contents($f), true);
        return is_array($d) ? array_values(array_map([self::class, 'normalize'], array_filter($d, 'is_array'))) : [];
    }

    /**
     * A record with both states: `read` as stored, `seen` as stored or, for a record from before
     * `seen` existed, its `read` (the panel had shown it). A read one is always seen.
     *
     * @param array<string,mixed> $n
     * @return array<string,mixed>
     */
    public static function normalize(array $n): array
    {
        $n['read'] = !empty($n['read']);
        $n['seen'] = $n['read'] || !empty($n['seen']);
        return $n;
    }

    /** Prepend a notification (newest-first), stamping id/ts and both states (neither yet); keeps the latest 50. */
    public function add(string $wid, array $record): void
    {
        $record['id']   = $record['id']   ?? bin2hex(random_bytes(6));
        $record['ts']   = $record['ts']   ?? gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $record['seen'] = false;
        $record['read'] = false;
        $this->edit($wid, static function (array &$list) use ($record): bool {
            array_unshift($list, $record);
            $list = array_slice($list, 0, 50);
            return true;
        });
    }

    /** @return list<array<string,mixed>> */
    public function recent(string $wid, int $limit = 20): array
    {
        return array_slice($this->all($wid), 0, max(0, $limit));
    }

    /** How many are not read yet (Mark all as read is offered while any is). */
    public function unreadCount(string $wid): int
    {
        return count(array_filter($this->all($wid), static fn($n) => empty($n['read'])));
    }

    /** How many are not seen yet: the bell's badge. */
    public function unseenCount(string $wid): int
    {
        return count(array_filter($this->all($wid), static fn($n) => empty($n['seen'])));
    }

    /** The pill per kind (sj.css --st-* palette; a decision keeps its orange). */
    private const KINDS = [
        'finished' => ['Done', 'done'],
        'decision' => ['Needs you', 'need'],
        'stopped'  => ['Stopped', 'stopped'],
        'failed'   => ['Error', 'err'],
        'notice'   => ['Note', 'paused'],   // something the person should know about a search, asking nothing (NotificationService::notice)
    ];

    /**
     * One record as the bell and the toasts show it. Records written before `kind` existed get
     * theirs from the event. A decision that was made shows how it ended (a quiet pill, "Plan
     * approved"), and the search's name with what happened, in place of the call to act.
     *
     * @return array{id:string, ts:string, seen:bool, read:bool, title:string, body:string, url:string, kind:string, pill:string, pillClass:string, resolved:bool}
     */
    public static function present(array $n): array
    {
        $n = self::normalize($n);
        $resolved = is_array($n['resolved'] ?? null) ? $n['resolved'] : null;
        $decision = $resolved !== null ? DecisionNotices::ofRecord($n) : null;
        $kind = (string) ($n['kind'] ?? match ((string) ($n['event'] ?? '')) {
            'needs_decision' => 'decision',
            'cap_halt'       => 'stopped',
            'run_failed'     => 'failed',
            default          => 'finished',
        });
        $kind = isset(self::KINDS[$kind]) ? $kind : 'finished';
        $ds = (string) ($n['datasetId'] ?? '');
        $body = (string) ($n['body'] ?? '');
        if ($resolved !== null && $decision !== null) {
            $how = (string) ($resolved['how'] ?? '');
            // The name as the record keeps it; records from before keep it in front of ": " in the body.
            $name = (string) ($n['name'] ?? (str_contains($body, ': ') ? substr($body, 0, (int) strpos($body, ': ')) : ''));
            $line = DecisionNotices::line($decision, $how);
            $body = $name !== '' ? $name . ': ' . lcfirst($line) : $line;
        }
        return [
            'id'        => (string) ($n['id'] ?? ''),
            'ts'        => (string) ($n['ts'] ?? ''),
            'seen'      => $n['seen'] || $resolved !== null,
            'read'      => $n['read'] || $resolved !== null,
            'title'     => (string) ($n['title'] ?? 'Update'),
            'body'      => $body,
            'url'       => $ds !== '' && ($resolved['how'] ?? '') !== 'deleted' ? '/datasets/' . rawurlencode($ds) : '',
            'kind'      => $kind,
            'pill'      => $resolved !== null && $decision !== null ? DecisionNotices::label($decision, (string) ($resolved['how'] ?? '')) : self::KINDS[$kind][0],
            'pillClass' => $resolved !== null && $decision !== null ? 'handled' : self::KINDS[$kind][1],
            'resolved'  => $resolved !== null && $decision !== null,
        ];
    }

    /**
     * The bell's feed: how many are not seen (the badge) and not read (Mark all as read), and the
     * latest records, presented.
     *
     * @return array{unseen:int, unread:int, items:list<array<string,mixed>>}
     */
    public function feed(string $wid, int $limit = 12): array
    {
        $all = $this->all($wid);
        return [
            'unseen' => count(array_filter($all, static fn($n) => !$n['seen'])),
            'unread' => count(array_filter($all, static fn($n) => !$n['read'])),
            'items'  => array_map([self::class, 'present'], array_slice($all, 0, max(0, $limit))),
        ];
    }

    /**
     * The bell's panel was opened showing $newestId at its top: that one and every older one are
     * seen (the panel had them, or holds no room for them), read or not. One that came in after
     * the panel was drawn stays not seen. An unknown id marks nothing.
     *
     * @return int how many it marked
     */
    public function markSeen(string $wid, string $newestId): int
    {
        if ($newestId === '') { return 0; }
        $done = 0;
        $this->edit($wid, static function (array &$list) use ($newestId, &$done): bool {
            $from = null;
            foreach ($list as $i => $n) { if ((string) ($n['id'] ?? '') === $newestId) { $from = $i; break; } }
            if ($from === null) { return false; }
            foreach ($list as $i => &$n) {
                if ($i >= $from && empty($n['seen'])) { $n['seen'] = true; $done++; }
            }
            unset($n);
            return $done > 0;
        });
        return $done;
    }

    /**
     * Mark these notifications read (the one the person opened, or whose action they took), and so
     * seen. The others stay as they are. Unknown ids are ignored.
     *
     * @param list<string> $ids
     * @return int how many it marked
     */
    public function markRead(string $wid, array $ids): int
    {
        $ids = array_flip(array_map('strval', $ids));
        if ($ids === []) { return 0; }
        $done = 0;
        $this->edit($wid, static function (array &$list) use ($ids, &$done): bool {
            foreach ($list as &$n) {
                if (isset($ids[(string) ($n['id'] ?? '')]) && empty($n['read'])) { $n['read'] = $n['seen'] = true; $done++; }
            }
            unset($n);
            return $done > 0;
        });
        return $done;
    }

    /** Mark all as read: every notification read, and so seen. @return int how many it marked */
    public function markAllRead(string $wid): int
    {
        $done = 0;
        $this->edit($wid, static function (array &$list) use (&$done): bool {
            foreach ($list as &$n) {
                if (empty($n['read'])) { $n['read'] = $n['seen'] = true; $done++; }
            }
            unset($n);
            return $done > 0;
        });
        return $done;
    }

    /**
     * The notifications that ask for this decision of this search and are not resolved yet: the
     * search's own (its id), and records from before ids were kept (no searchId) of the dataset.
     */
    private static function asks(array $n, string $datasetId, string $searchId, string $decision): bool
    {
        return empty($n['resolved']) && (string) ($n['datasetId'] ?? '') === $datasetId
            && DecisionNotices::ofRecord($n) === $decision
            && in_array((string) ($n['searchId'] ?? ''), ['', $searchId], true);
    }

    /**
     * The decision was made (DecisionNotices, how: approved, cancelled, stopped, ...): the
     * notifications that asked for it are read and resolved. A later decision of the same search
     * is a new notification; one already resolved keeps how it ended.
     *
     * @return int how many it resolved
     */
    public function resolve(string $wid, string $datasetId, string $searchId, string $decision, string $how): int
    {
        $done = 0;
        $this->edit($wid, static function (array &$list) use ($datasetId, $searchId, $decision, $how, &$done): bool {
            foreach ($list as &$n) {
                if (self::asks($n, $datasetId, $searchId, $decision)) {
                    $n['read'] = $n['seen'] = true;
                    $n['resolved'] = ['how' => $how, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
                    $done++;
                }
            }
            unset($n);
            return $done > 0;
        });
        return $done;
    }

    /**
     * Resolve these notifications (id => how), each only if it is not resolved yet.
     *
     * @param array<string,string> $hows
     */
    public function resolveIds(string $wid, array $hows): int
    {
        if ($hows === []) { return 0; }
        $done = 0;
        $this->edit($wid, static function (array &$list) use ($hows, &$done): bool {
            foreach ($list as &$n) {
                $how = $hows[(string) ($n['id'] ?? '')] ?? null;
                if ($how !== null && empty($n['resolved']) && DecisionNotices::ofRecord($n) !== null) {
                    $n['read'] = $n['seen'] = true;
                    $n['resolved'] = ['how' => $how, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
                    $done++;
                }
            }
            unset($n);
            return $done > 0;
        });
        return $done;
    }

    /**
     * The person has this decision on screen (the search's page, open and visible), which is where
     * the notification's action leads: the notifications asking for it are read. Not handled: they
     * still say it needs them.
     *
     * @return int how many it marked
     */
    public function markOnScreen(string $wid, string $datasetId, string $searchId, string $decision): int
    {
        $done = 0;
        $this->edit($wid, static function (array &$list) use ($datasetId, $searchId, $decision, &$done): bool {
            foreach ($list as &$n) {
                if (empty($n['read']) && self::asks($n, $datasetId, $searchId, $decision)) { $n['read'] = $n['seen'] = true; $done++; }
            }
            unset($n);
            return $done > 0;
        });
        return $done;
    }

    /**
     * The notifications still asking for a decision (not resolved), with the decision each asks.
     *
     * @return list<array<string,mixed>>
     */
    public function openDecisions(string $wid): array
    {
        return array_values(array_filter($this->all($wid),
            static fn(array $n): bool => empty($n['resolved']) && DecisionNotices::ofRecord($n) !== null));
    }

    /**
     * Deleted searches' notifications go with them (they carry a search's name and what it found): every record of those
     * datasets, in the workspace's list, or in every workspace's when $wid is null (searches whose workspace is no longer
     * known). $dryRun: only counted. @param list<string> $datasetIds @return int the notifications removed (or that would be)
     */
    public function forgetDatasets(?string $wid, array $datasetIds, bool $dryRun = false): int
    {
        $ids = array_flip(array_filter(array_map('strval', $datasetIds), static fn(string $id): bool => $id !== ''));
        if ($ids === []) { return 0; }
        $wids = $wid !== null ? [$wid] : array_map(static fn(string $f): string => basename($f, '.json'), glob($this->dir . '/*.json') ?: []);
        $n = 0;
        foreach ($wids as $w) {
            if ($wid === null && !is_file($this->file($w))) { continue; }
            if ($dryRun) {   // only read: no lock file is made
                $n += count(array_filter($this->all($w), static fn(array $r): bool => isset($ids[(string) ($r['datasetId'] ?? '')])));
                continue;
            }
            $this->edit($w, static function (array &$list) use ($ids, $dryRun, &$n): bool {
                $kept = array_values(array_filter($list, static fn(array $r): bool => !isset($ids[(string) ($r['datasetId'] ?? '')])));
                $gone = count($list) - count($kept);
                $n += $gone;
                if ($dryRun || $gone === 0) { return false; }
                $list = $kept;
                return true;
            });
        }
        return $n;
    }

    /** The list, written whole or not at all (temp file, then rename); a failed write is dropped, as before. */
    private static function write(string $file, array $list): void
    {
        try {
            \App\Lib\Harvester\Repository\File\AtomicFile::write($file, (string) json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (\RuntimeException) {
        }
    }
}
