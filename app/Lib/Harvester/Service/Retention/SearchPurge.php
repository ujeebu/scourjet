<?php
namespace App\Lib\Harvester\Service\Retention;

use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Harvester\Service\{AiActions, AssistLog, PlanningLog};
use App\Lib\Notify\NotificationStore;
use App\Lib\Share\ShareStore;

/**
 * Every file of one search on this server's storage, deleted when the search is (RunCoordinator::deleteDataset), and by the
 * daily retention sweep for a search whose record is gone but whose files are not (deleted before Delete removed them all,
 * or written after by a stopped worker): what the privacy notice says goes "until you delete the search".
 *
 * The search's own files and folders, all named by its id or one of its runs' ids:
 *
 *   datasets/<id>.json                    its record
 *   rows/<id>/  plans/<id>/               its rows (with their marks' state), its plans
 *   steering/<id>.steering.json           its steering profile and the notes written to it
 *   frontier/<id>.json(.lock)             where its searches stand
 *   engine-v2/<id>.json                   engine v2's state of it
 *   cache/<id>/                           its saved pages and their notes
 *   llm-log/<id>/                         its AI recordings
 *   refresh/<id>/                         its refresh sessions (the rows as each found them, what its passes read, its changes)
 *   events/planning-<id>.events.jsonl     its planning's steps in its Log
 *   events/assist-<id>.events.jsonl       the messages sent from its prompt
 *   <id>.plan.log                         its planning worker's output
 *   runs/<run>.json                       each of its runs (those whose datasetId is the search)
 *   events/<run>.events.jsonl             each run's activity log
 *   <run>.run.log  <run>.pass-end.log     each run's worker output
 *   cancel/<run>.cancel                   each run's stop flag
 *   ai-tally/<run>.usd                    each run's AI dollars so far
 *   crawl/jobs/<id>--<host>--<fp>.json    its crawl jobs (their addresses, patterns and words)
 *   start-over/<id>/                      the copies its Start overs kept (StartOverCopies)
 *   assist/limits/search_{h,d}-<sha256>.json  its message counts (the hash of its id)
 *   locks/{search,record,change}-<id>.lock, locks/ai-<kind>-<id>.lock  its locks, once let go
 *
 * And its lines in files it shares: its share links with their frozen copies (ShareStore::deleteForDataset), its marks in
 * its workspace's labels (LabelStore::forgetDatasets), its notifications (NotificationStore::forgetDatasets).
 *
 * Kept, as the notice says: the workspace knowledge it fed (knowledge/: site facts, the tools' rows, its subject words;
 * "deleting a search does not delete it"), the content-free planning log (planning-log/, 90 days), and what billing still
 * needs, numbers and ids only: its cost lines (cost/entries, cost/index: ids, provider, step, credits and time; the
 * month's usage needs them too: Usage\DeletedSearches) and its spend guards (guards/<id>/: a reaped pass on an API key's
 * budget is booked from them), with its charges in the hosted billing outbox, its name taken out of them.
 *
 * Every path is built from the search's id (and its runs' ids), each checked first to be letters, digits, - and _ only, so
 * none can name a folder above or beside its own; nothing is globbed by a pattern that could match another search's file,
 * and a symbolic link is removed as a link, never followed.
 */
final class SearchPurge
{
    private const SAFE = '/^[A-Za-z0-9_-]{1,64}$/';

    /** The per-search folders and files a search's id names, relative to the storage (%s: the id). */
    private const OWN = [
        'datasets/%s.json', 'datasets/%s.json.lock', 'rows/%s', 'plans/%s', 'steering/%s.steering.json', 'steering/%s.steering.json.lock',
        'frontier/%s.json', 'frontier/%s.json.lock', 'engine-v2/%s.json', 'engine-v2/%s.json.lock', 'cache/%s', 'llm-log/%s', 'refresh/%s',
        'events/' . PlanningLog::PREFIX . '%s.events.jsonl', 'events/' . AssistLog::PREFIX . '%s.events.jsonl', '%s.plan.log',
        StartOverCopies::DIR . '/%s',
    ];

    /** The files each of its runs' ids names (%s: the run's id). */
    private const RUN = [
        'runs/%s.json', 'runs/%s.json.lock', 'events/%s.events.jsonl', '%s.run.log', '%s.pass-end.log', 'cancel/%s.cancel',
        'ai-tally/%s.usd',
    ];

    /** Its message counts' files: AssistLimits names each by the hash of its kind and the search. */
    private const ASSIST_LIMITS = ['search_h', 'search_d'];

    /** Its lock files (%s: the id), deleted once let go. */
    private const LOCKS = ['locks/search-%s.lock', 'locks/record-%s.lock', 'locks/change-%s.lock'];

    /** The folders that hold one folder per search, named by its id: where a search with no record is found (orphans). */
    private const DIRS_BY_ID = ['rows', 'plans', 'cache', 'llm-log', 'refresh'];

    /** The folders that hold one file per search, named by its id and this ending. */
    private const FILES_BY_ID = ['frontier' => '.json', 'steering' => '.steering.json', 'engine-v2' => '.json'];

    private readonly string $root;

    public function __construct(string $storageDir)
    {
        $this->root = rtrim($storageDir, '/');
    }

    public static function safeId(string $id): bool
    {
        return preg_match(self::SAFE, $id) === 1 && $id !== '.' && $id !== '..';
    }

    /** The ids of the search's runs: the run records whose datasetId is it. @return list<string> */
    public function runIds(string $id): array
    {
        if (!self::safeId($id)) { return []; }
        $out = [];
        foreach (glob($this->root . '/runs/*.json') ?: [] as $f) {
            $run = basename($f, '.json');
            if (!self::safeId($run)) { continue; }
            $r = json_decode((string) @file_get_contents($f), true);
            if (is_array($r) && ($r['datasetId'] ?? null) === $id) { $out[] = $run; }
        }
        return $out;
    }

    /**
     * The search's own files and folders that are there now (its runs' too; $runIds: given, else read from the run records),
     * each an absolute path inside the storage. Its locks are apart (locks()). @param ?list<string> $runIds @return list<string>
     */
    public function paths(string $id, ?array $runIds = null): array
    {
        if (!self::safeId($id)) { return []; }
        $rel = array_map(static fn(string $p): string => sprintf($p, $id), self::OWN);
        foreach (self::ASSIST_LIMITS as $name) {
            $f = 'assist/limits/' . $name . '-' . hash('sha256', $name . '|search:' . $id) . '.json';
            array_push($rel, $f, $f . '.lock');
        }
        // Its crawl jobs: named by their owner (the search's id, lower case, at most 40 characters), "--", then the host. Only
        // for an id that names itself exactly so (lower case, no "--"), so no other search's job can match.
        if ($id === strtolower($id) && strlen($id) <= 40 && !str_contains($id, '--') && !str_ends_with($id, '-')) {
            foreach (@scandir($this->root . '/crawl/jobs') ?: [] as $name) {
                if (str_starts_with($name, $id . '--') && str_ends_with($name, '.json') && !str_starts_with(substr($name, strlen($id) + 2), '-')) {
                    $rel[] = 'crawl/jobs/' . $name;
                }
            }
        }
        foreach (array_unique($runIds ?? $this->runIds($id)) as $run) {
            if (!self::safeId((string) $run)) { continue; }
            foreach (self::RUN as $p) { $rel[] = sprintf($p, $run); }
        }
        return $this->existing($rel);
    }

    /** The search's lock files that are there now. @return list<string> */
    public function locks(string $id): array
    {
        if (!self::safeId($id)) { return []; }
        $rel = array_map(static fn(string $p): string => sprintf($p, $id), self::LOCKS);
        foreach (array_keys(AiActions::KINDS) as $kind) { $rel[] = 'locks/ai-' . $kind . '-' . $id . '.lock'; }
        return $this->existing($rel);
    }

    /** The search's lock files deleted, once it is gone and they are let go (RunCoordinator::deleteDataset). @return int the files */
    public function deleteLocks(string $id): int
    {
        $n = 0;
        foreach ($this->locks($id) as $path) { $n += $this->remove($path, false)[0]; }
        return $n;
    }

    /**
     * Every file of the search deleted (see the class): its own files and folders, its runs', its share links, its marks
     * and notifications, and (unless $keepLocks: it is still held) its locks. $dryRun: nothing is deleted, what would be is
     * counted. The workspace knowledge, the planning log and the cost lines are kept.
     *
     * @param ?list<string> $runIds its runs (null: read from the run records)
     * @param ?string $workspaceId its workspace, for its marks and notifications (null: every workspace's are looked at)
     * @param bool $shared its marks and notifications too (false: the caller takes them out of the shared files, for many
     *        searches at once: forgetShared)
     * @param list<string> $flagsKept the runs whose stop flag stays (a run stopped just now: its worker, should it outlive
     *        the stop, still sees it and writes nothing more; staleFlags deletes it a day later)
     * @return array{files: int, bytes: int, marks: int, notifications: int}
     */
    public function purge(string $id, bool $dryRun = false, ?array $runIds = null, ?string $workspaceId = null, bool $keepLocks = false,
        bool $shared = true, array $flagsKept = []): array
    {
        $out = ['files' => 0, 'bytes' => 0, 'marks' => 0, 'notifications' => 0];
        if (!self::safeId($id)) { return $out; }
        $kept = array_flip(array_map(fn($r): string => $this->root . '/cancel/' . $r . '.cancel', array_filter($flagsKept, static fn($r): bool => is_string($r) && self::safeId($r))));
        foreach ([...$this->paths($id, $runIds), ...($keepLocks ? [] : $this->locks($id))] as $path) {
            if (isset($kept[$path])) { continue; }
            [$files, $bytes] = $this->remove($path, $dryRun);
            $out['files'] += $files;
            $out['bytes'] += $bytes;
        }
        if (is_dir($this->root . '/shares')) {
            $shares = ShareStore::in($this->root)->deleteForDataset($id, $dryRun);
            $out['files'] += $shares['files'];
            $out['bytes'] += $shares['bytes'];
        }
        return $shared ? array_replace($out, $this->forgetShared([$id], $workspaceId, $dryRun)) : $out;
    }

    /**
     * The searches' marks (labels/<workspace>.jsonl) and notifications (notifications/<workspace>.json) taken out of the
     * files their workspaces share, in one pass over each file. $workspaceId null: every workspace's.
     * @param list<string> $ids @return array{marks: int, notifications: int}
     */
    public function forgetShared(array $ids, ?string $workspaceId = null, bool $dryRun = false): array
    {
        $ids = array_values(array_filter($ids, static fn($id): bool => is_string($id) && self::safeId($id)));
        $out = ['marks' => 0, 'notifications' => 0];
        if ($ids === []) { return $out; }
        if (is_dir($this->root . '/labels')) {
            $out['marks'] = (new LabelStore($this->root . '/labels'))->forgetDatasets($workspaceId, $ids, $dryRun);
        }
        if (is_dir($this->root . '/notifications')) {
            $out['notifications'] = (new NotificationStore($this->root))->forgetDatasets($workspaceId, $ids, $dryRun);
        }
        return $out;
    }

    /**
     * The searches with files here and no record (datasets/<id>.json), each with its runs: found by their names in the
     * folders named by search ids, their run records and their share lists, and last written before $quietSince (a unix
     * time: a search being made is never one). @return array<string, list<string>> search id => its run ids
     */
    public function orphans(int $quietSince): array
    {
        $ids = [];
        foreach (self::DIRS_BY_ID as $dir) {
            foreach (@scandir($this->root . '/' . $dir) ?: [] as $name) {
                if (self::safeId($name) && is_dir($this->root . '/' . $dir . '/' . $name)) { $ids[$name] = []; }   // not cache/credits-<ws>.json
            }
        }
        foreach (self::FILES_BY_ID as $dir => $ending) {
            foreach (@scandir($this->root . '/' . $dir) ?: [] as $name) {
                $id = str_ends_with($name, $ending) ? substr($name, 0, -strlen($ending)) : '';
                if (self::safeId($id)) { $ids[$id] = []; }
            }
        }
        // Every run, read once: whose it is.
        foreach (glob($this->root . '/runs/*.json') ?: [] as $f) {
            $run = basename($f, '.json');
            $r = json_decode((string) @file_get_contents($f), true);
            if (self::safeId($run) && is_array($r) && is_string($r['datasetId'] ?? null) && self::safeId($r['datasetId'])) {
                $ids[$r['datasetId']][] = $run;
            }
        }
        foreach (@scandir($this->root . '/shares/by-dataset') ?: [] as $name) {
            $id = substr($name, 0, -5);
            if (str_ends_with($name, '.json') && self::safeId($id)) { $ids[$id] ??= []; }
        }
        $out = [];
        foreach ($ids as $id => $runs) {
            $id = (string) $id;
            if (is_file($this->root . '/datasets/' . $id . '.json')) { continue; }
            if ($this->lastWrite($id, $runs) >= $quietSince) { continue; }
            $out[$id] = $runs;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * The stop flags (cancel/<run>.cancel) whose run is gone (deleted with its search, or before), set before $before (a
     * unix time), deleted (or, $dryRun, counted). @return array{files: int, bytes: int}
     */
    public function staleFlags(int $before, bool $dryRun = false): array
    {
        $out = ['files' => 0, 'bytes' => 0];
        foreach (@scandir($this->root . '/cancel') ?: [] as $name) {
            $run = substr($name, 0, -7);
            if (!str_ends_with($name, '.cancel') || !self::safeId($run) || is_file($this->root . '/runs/' . $run . '.json')) { continue; }
            $f = $this->root . '/cancel/' . $name;
            if (is_link($f) || !is_file($f) || (int) @filemtime($f) >= $before) { continue; }
            $bytes = (int) @filesize($f);
            if ($dryRun || @unlink($f)) { $out['files']++; $out['bytes'] += $bytes; }
        }
        return $out;
    }

    /**
     * The searches with no record that the files workspaces share still name: marks in labels/*.jsonl, notifications in
     * notifications/*.json (a search deleted before Delete took them out). @return list<string>
     */
    public function sharedOrphans(): array
    {
        $ids = [];
        foreach (glob($this->root . '/labels/*.jsonl') ?: [] as $f) {
            $h = is_link($f) ? false : @fopen($f, 'rb');
            if ($h === false) { continue; }
            while (($line = fgets($h)) !== false) {
                $l = json_decode($line, true);
                if (is_array($l) && is_string($l['dataset'] ?? null)) { $ids[$l['dataset']] = true; }
            }
            fclose($h);
        }
        foreach (glob($this->root . '/notifications/*.json') ?: [] as $f) {
            $d = is_link($f) ? null : json_decode((string) @file_get_contents($f), true);
            foreach (is_array($d) ? $d : [] as $n) {
                if (is_array($n) && is_string($n['datasetId'] ?? null)) { $ids[$n['datasetId']] = true; }
            }
        }
        $out = [];
        foreach (array_keys($ids) as $id) {
            $id = (string) $id;
            if ($id !== '' && self::safeId($id) && !is_file($this->root . '/datasets/' . $id . '.json')) { $out[] = $id; }
        }
        sort($out);
        return $out;
    }

    /**
     * The latest file time of the search's files and of the files its folders hold (0: none). A folder's own time is not
     * one: it moves when a file in it is deleted too. @param list<string> $runIds
     */
    private function lastWrite(string $id, array $runIds): int
    {
        $last = (int) @filemtime($this->root . '/shares/by-dataset/' . $id . '.json');
        foreach ($this->paths($id, $runIds) as $p) {
            if (!is_dir($p) || is_link($p)) { $last = max($last, (int) @filemtime($p)); continue; }
            foreach (@scandir($p) ?: [] as $name) {
                if ($name !== '.' && $name !== '..' && !is_dir($p . '/' . $name)) { $last = max($last, (int) @filemtime($p . '/' . $name)); }
            }
        }
        return $last;
    }

    /** @param list<string> $rel paths relative to the storage @return list<string> the absolute ones that are there */
    private function existing(array $rel): array
    {
        $out = [];
        foreach (array_unique($rel) as $r) {
            $p = $this->root . '/' . $r;
            if (file_exists($p) || is_link($p)) { $out[] = $p; }
        }
        return $out;
    }

    /**
     * A file, a link or a whole folder deleted (or, $dryRun, counted), never above the storage: a link is removed as a link,
     * a folder's links too, never followed. @return array{0: int, 1: int} files and bytes
     */
    public function remove(string $path, bool $dryRun): array
    {
        if (!str_starts_with($path, $this->root . '/') || str_contains(substr($path, strlen($this->root)), '/../')) { return [0, 0]; }
        if (is_link($path) || is_file($path)) {
            $bytes = is_link($path) ? 0 : (int) @filesize($path);
            return $dryRun || @unlink($path) ? [1, $bytes] : [0, 0];
        }
        if (!is_dir($path)) { return [0, 0]; }
        $files = 0;
        $bytes = 0;
        foreach (@scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') { continue; }
            [$f, $b] = $this->remove($path . '/' . $name, $dryRun);
            $files += $f;
            $bytes += $b;
        }
        if (!$dryRun) { @rmdir($path); }
        return [$files, $bytes];
    }
}
