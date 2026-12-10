<?php
namespace App\Lib\Harvester\Service\Retention;

use App\Lib\Clock;
use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Production\SearchFiles;

/**
 * What a Start over deletes, kept first, so a wrong click can be put back: an operator restores a copy by hand (there is no
 * screen for it). Start over deletes a search's rows, runs and their events, its marks, its notes and the messages sent from
 * its prompt with no way back, so RunCoordinator::startOver keeps this copy before it deletes anything, and deletes nothing
 * when the copy cannot be made.
 *
 * Each copy is <storage>/start-over/<search>/<UTC time, YYYYmmddTHHMMSSZ>/ and holds the search's files as SearchFiles copies
 * them, laid out as in the storage (datasets/, plans/, rows/, steering/ with the notes, frontier/, runs/, events/), but not
 * its cost lines, which Start over keeps. Beside them, labels/<workspace>.jsonl: the search's lines of its workspace's marks,
 * the part of the shared file that Start over clears (LabelStore::clearDataset), and README.txt, how to put it back by hand.
 * Approve and run with "clear data" keeps the same copy before it clears the rows.
 *
 * A copy is written under a dot name (.<time>-<hex>.part) and renamed to its time only once complete, so a folder named by
 * its time is always a whole copy. A dot folder left by a copy that died midway is removed by the sweep a day later.
 *
 * The daily retention sweep deletes a copy keep_days after it was made (thresholds.json start_over.keep_days), and Delete
 * takes a search's copies with it (SearchPurge).
 */
final class StartOverCopies
{
    public const DIR = 'start-over';

    /** A copy's folder name: the UTC time it was made, then -2, -3... for another made in the same second. */
    private const STAMP = '/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z(-\d{1,3})?$/';

    /** A copy on its way (keep() renames it to its time once complete): the time it was begun, then a random part. */
    private const PART = '/^\.(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z-[0-9a-f]{8}\.part$/';

    /** A copy on its way is removed this long after it was begun: no copy takes a day, so it was left by one that died. */
    private const PART_SECONDS = 86400;

    private readonly string $root;

    public function __construct(string $storageDir)
    {
        $this->root = rtrim($storageDir, '/');
    }

    /** Days a copy is kept (thresholds.json start_over.keep_days). */
    public static function keepDays(): int
    {
        return (int) \App\Lib\Engine\Thresholds::get('start_over.keep_days');
    }

    /**
     * A copy of the search $id (of workspace $workspaceId) made now, before $by (the action that deletes, named in its README)
     * runs. @return string its folder
     * @throws \RuntimeException when it could not be made in full (what was made of it is removed)
     */
    public function keep(string $id, string $workspaceId, string $by = 'Start over'): string
    {
        if (!SearchPurge::safeId($id)) { throw new \RuntimeException('Not a search id.'); }
        $base = $this->root . '/' . self::DIR . '/' . $id;
        $now = Clock::now();
        $stamp = gmdate('Ymd\THis\Z', $now);
        $part = $base . '/.' . $stamp . '-' . bin2hex(random_bytes(4)) . '.part';
        if (!@mkdir($part, 0777, true) && !is_dir($part)) {
            throw new \RuntimeException('Could not make the folder of a start over copy.');
        }
        try {
            (new SearchFiles($this->root))->copyTo($part, $id, false);
            $marks = array_values(array_filter((new LabelStore($this->root . '/labels'))->all($workspaceId),
                static fn(array $l): bool => (string) ($l['dataset'] ?? '') === $id));
            $copied = new LabelStore($part . '/labels');
            foreach ($marks as $l) { $copied->append($workspaceId, $l); }
            $readme = self::readme($id, $workspaceId, $by, gmdate('Y-m-d H:i:s', $now));
            if (@file_put_contents($part . '/README.txt', $readme) !== strlen($readme)) { throw new \RuntimeException('Could not write README.txt'); }
            // Renamed to its time only now, complete; -2, -3... for another made in the same second.
            $dir = $base . '/' . $stamp;
            for ($n = 2; file_exists($dir) || is_link($dir); $n++) { $dir = $base . '/' . $stamp . '-' . $n; }
            if (!@rename($part, $dir)) { throw new \RuntimeException('Could not name the copy.'); }
        } catch (\Throwable $e) {
            (new SearchPurge($this->root))->remove($part, false);
            throw new \RuntimeException('Could not copy the search before ' . $by . ': ' . $e->getMessage(), 0, $e);
        }
        error_log('SJ ' . $by . ' of ' . $id . ': a copy of what it deletes is kept in ' . $dir);
        return $dir;
    }

    /** How to put a copy back by hand (there is no screen for it), kept in the copy as README.txt. */
    private static function readme(string $id, string $workspaceId, string $by, string $when): string
    {
        $days = self::keepDays();
        return <<<TXT
            Search {$id} as it was just before {$by} deleted what it found, on {$when} UTC.
            This copy is removed {$days} days after it was made.

            To put it back by hand, with no run going on the search:

            1. Copy rows/, runs/, events/, plans/, steering/ and frontier/ back to the same paths in the storage, over what is there.
               But never copy rows/{$id}/rows.db (the search's rows kept in its database) over the live rows.db: remove
               rows.db-wal and rows.db-shm beside the live file first, copy rows.db in as rows.db.restoring, then mv it to
               rows.db. Where the copy holds row files (*.json) and no rows.db, move a live rows.db (with its -wal and -shm)
               out of the folder first: the search reads its database whenever there is one.
            2. Add the lines of labels/{$workspaceId}.jsonl to the end of the live labels/{$workspaceId}.jsonl. Never replace the
               live file: it holds the marks of every search of the workspace.
            3. Copy datasets/{$id}.json back only if the change saved with {$by} should be undone too. Without it the search
               keeps that change.

            TXT;
    }

    /**
     * The copies made before $before (a unix time) deleted, or, $dryRun, counted; the searches in $skip are passed over (a dry
     * run counted theirs with the deleted searches' files). Only a folder named as keep() names one is looked at, and a link
     * is removed as a link, never followed. A copy on its way (a .part folder) is left alone unless it was begun more than a
     * day before $now: then it was left by a copy that died, and it goes too (its files counted, not as a copy).
     *
     * @param list<string> $skip @return array{copies: int, files: int, bytes: int}
     */
    public function sweep(int $before, bool $dryRun = false, array $skip = [], ?int $now = null): array
    {
        $partBefore = ($now ?? Clock::now()) - self::PART_SECONDS;
        $out = ['copies' => 0, 'files' => 0, 'bytes' => 0];
        $top = $this->root . '/' . self::DIR;
        if (!is_dir($top) || is_link($top)) { return $out; }
        $purge = new SearchPurge($this->root);
        $skip = array_flip(array_map('strval', $skip));
        foreach (@scandir($top) ?: [] as $id) {
            $base = $top . '/' . $id;
            if (!SearchPurge::safeId($id) || isset($skip[$id]) || is_link($base) || !is_dir($base)) { continue; }
            foreach (@scandir($base) ?: [] as $name) {
                $copy = preg_match(self::STAMP, $name, $m) === 1;
                if (!$copy && preg_match(self::PART, $name, $m) !== 1) { continue; }
                if (gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]) >= ($copy ? $before : $partBefore)) { continue; }
                [$files, $bytes] = $purge->remove($base . '/' . $name, $dryRun);
                $out['copies'] += $copy ? 1 : 0;
                $out['files'] += $files;
                $out['bytes'] += $bytes;
            }
            if (!$dryRun) { @rmdir($base); }   // only when no copy is left in it
        }
        return $out;
    }
}
