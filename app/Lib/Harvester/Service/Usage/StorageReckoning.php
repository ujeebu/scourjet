<?php
namespace App\Lib\Harvester\Service\Usage;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Read\PageRetention;
use App\Lib\Harvester\Repository\RowStoreConversion;
use App\Lib\Harvester\Service\{AssistLog, PlanningLog, ScheduleEvaluator};
use App\Lib\Share\ShareStore;

/**
 * What one search holds on this server's disk, and when each part goes by itself, by the rules the code deletes by. Every
 * figure is the files' own size (bytes, as the file system reports them; a small file takes a whole disk block, so the disk
 * itself holds a little more), never an estimate:
 *
 * - Kept until the search is deleted or cleared: its record (datasets/<id>.json), rows (rows/<id>/), plans (plans/<id>/),
 *   refresh sessions (refresh/<id>/),
 *   frontier, steering profile, engine state (engine-v2/<id>.json), its runs (runs/<run>.json) with their logs
 *   (events/<run>.events.jsonl, and its planning and message logs), and its cost lines (cost/index/<sha256 of id>/ and the
 *   lines it lists; a deleted search's lines stay, with no content, for the month's usage and the bill).
 * - Saved pages (cache/<id>/*.json.gz): deleted by the daily retention sweep cache.delete_after_days after they were read
 *   (their file time; PageRetention: self-hosted, later when the search's own Limits reuse them longer), and sooner by
 *   their own search's sweep (PageCache::put): at the first page it saves once a page is past its reuse (ttl_days) and a
 *   day has gone since its last sweep (.swept), which only a scheduled run makes without the person (pageGoes). The
 *   cache's own notes (.hosts.json, .size, the page markers) are kept.
 * - AI recordings (llm-log/<id>/*.jsonl.gz): deleted llm.retention_days after their file time (the run's last write), by
 *   the daily sweep and when a run starts (LlmRecorder), so on that date (one already past it: now). Anything else in the
 *   folder is kept.
 * - Share links (shares/<token>.json with the frozen copy, views/<token>.json, by-dataset/<id>.json): each deleted when
 *   its link expires (its record's expires, share.days after it was made or last updated) by the daily sweep, and a
 *   revoked one at once (one already past it: now); the search's list with its last link. A record that cannot be read
 *   is kept.
 *
 * Not counted: what is the workspace's and no one search's (site knowledge, settings, notifications), the server's own
 * process logs, locks and markers, and the files a search's rows were kept in before they moved into its database
 * (rows/<id>/.files/: the same rows again, kept aside by the server, never read; they go with the search).
 */
final class StorageReckoning
{
    private const DAY = 86400;

    /** An id or a name that may be part of a path. */
    private const SAFE = '/^[A-Za-z0-9_-]{1,64}$/';

    /** @var callable(): int */
    private $clock;

    private readonly PageRetention $pages;

    /**
     * @param int $pageDays days a saved page is reused, for a search whose Limits set none (cache.ttl_days)
     * @param int $recordingDays days an AI recording is kept (llm.retention_days)
     * @param int $pageDeleteDays days after it was read that a saved page is deleted (cache.delete_after_days)
     * @param ?bool $hosted the edition (null: Edition::isHosted, when asked)
     */
    public function __construct(
        private readonly string $storageDir,
        int $pageDays = 7,
        private readonly int $recordingDays = 90,
        ?callable $clock = null,
        int $pageDeleteDays = 30,
        ?bool $hosted = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
        $this->pages = new PageRetention($pageDays, $pageDeleteDays, $hosted);
    }

    /** With harvester.yml's freshness and delete window of saved pages and retention of recordings. */
    public static function inStorage(string $storageDir, HarvesterConfig $cfg, ?callable $clock = null): self
    {
        return new self($storageDir, $cfg->cacheTtlDays(), $cfg->llmRecordRetentionDays(), $clock, $cfg->cacheDeleteAfterDays());
    }

    /**
     * The search's storage now: what is kept, what goes by itself grouped by the UTC day it goes, and when the first of it goes.
     *
     * @param list<string> $runIds the search's runs
     */
    public function search(Dataset $ds, array $runIds): SearchStorage
    {
        $now = ($this->clock)();
        $id = $ds->id;
        if (preg_match(self::SAFE, $id) !== 1) {
            return new SearchStorage($id, 0, [], null, [], $now);
        }
        $s = rtrim($this->storageDir, '/');
        $expiring = [];
        $next = null;
        $goes = static function (int $at, int $bytes) use (&$expiring, &$next): void {
            $day = gmdate('Y-m-d', $at);
            $expiring[$day] = ($expiring[$day] ?? 0) + $bytes;
            $next = $next === null ? $at : min($next, $at);
        };

        $data = self::size("$s/datasets/$id.json") + self::tree("$s/rows/$id", RowStoreConversion::ARCHIVE) + self::tree("$s/plans/$id") + self::tree("$s/refresh/$id")
            + self::size("$s/frontier/$id.json") + self::size("$s/steering/$id.steering.json") + self::size("$s/engine-v2/$id.json")
            + self::size("$s/events/" . PlanningLog::PREFIX . "$id.events.jsonl") + self::size("$s/events/" . AssistLog::PREFIX . "$id.events.jsonl")
            + $this->costLines($s, $id);
        foreach (array_unique($runIds) as $run) {
            if (preg_match(self::SAFE, (string) $run) === 1) {
                $data += self::size("$s/runs/$run.json") + self::size("$s/events/$run.events.jsonl");
            }
        }
        $shares = $this->shares($s, $id, $now, $goes);

        // Saved pages: each by its own read time, at the daily sweep's delete window, or sooner at its search's own sweep.
        $ttl = $this->pages->reuseDays($ds->budget);
        $window = $this->pages->deleteAfterDays($ds->budget);
        $swept = @filemtime("$s/cache/$id/.swept");
        $pages = 0;
        $pagesKept = 0;
        foreach (self::files("$s/cache/$id") as [$name, $bytes, $mtime]) {
            $pages += $bytes;
            if (!str_ends_with($name, '.json.gz')) { $pagesKept += $bytes; continue; }
            $own = $this->pageGoes($mtime + $ttl * self::DAY, $ds->schedule, $swept === false ? null : $swept, $now);
            $goes(min($own ?? PHP_INT_MAX, max($now, $mtime + $window * self::DAY)), $bytes);
        }

        // AI recordings: each by its run's last write.
        $recordings = 0;
        $recordingsKept = 0;
        foreach (self::files("$s/llm-log/$id") as [$name, $bytes, $mtime]) {
            $recordings += $bytes;
            // One already past its days goes at the next sweep or run start: from now on.
            if (str_ends_with($name, '.jsonl.gz')) { $goes(max($now, $mtime + $this->recordingDays * self::DAY), $bytes); } else { $recordingsKept += $bytes; }
        }

        ksort($expiring);
        return new SearchStorage($id, $data + $shares['kept'] + $pagesKept + $recordingsKept, $expiring, $next,
            ['data' => $data, 'pages' => $pages, 'recordings' => $recordings, 'shares' => $shares['bytes']], $now);
    }

    /**
     * When a saved page that is past its freshness at $due goes: at its search's first page save once it is past it and a
     * day after the last sweep, which only a scheduled run makes without the person: its first scheduled run then. Null
     * when the schedule is off (it stays until the search runs again, is cleared or deleted).
     *
     * @param array<string, mixed> $schedule the search's (Dataset::$schedule)
     */
    private function pageGoes(int $due, array $schedule, ?int $swept, int $now): ?int
    {
        if (empty($schedule['enabled'])) { return null; }
        $from = max($due, $now, $swept !== null ? $swept + self::DAY : 0);
        // nextRun answers the slot after its time: one second before $from, so a slot at $from is the one.
        $run = (new ScheduleEvaluator())->nextRun($schedule, new \DateTimeImmutable('@' . ($from - 1)));
        return $run?->getTimestamp();
    }

    /** The search's cost lines: its index folder and the lines it lists (each once). */
    private function costLines(string $s, string $id): int
    {
        $index = "$s/cost/index/" . hash('sha256', $id);
        $bytes = self::tree($index);
        $raw = @file_get_contents("$index/ids");
        foreach (array_unique(preg_split('/\R/', is_string($raw) ? $raw : '', -1, PREG_SPLIT_NO_EMPTY) ?: []) as $line) {
            $line = trim($line);
            if (preg_match(self::SAFE, $line) === 1) { $bytes += self::size("$s/cost/entries/$line.json"); }
        }
        return $bytes;
    }

    /**
     * The search's share links: their records with the frozen copy and their view counts, each going when its link expires
     * (a revoked or expired one: now), and the search's list of them, going with its last link. A record that cannot be
     * read is kept (the sweep leaves it).
     *
     * @param callable(int, int): void $goes
     * @return array{bytes: int, kept: int}
     */
    private function shares(string $s, string $id, int $now, callable $goes): array
    {
        $list = "$s/shares/by-dataset/$id.json";
        $listBytes = self::size($list);
        $d = $listBytes > 0 ? json_decode((string) @file_get_contents($list), true) : null;
        $bytes = $listBytes;
        $kept = 0;
        $last = null;   // when the last of its links goes; null while one is kept
        $any = false;
        foreach (array_unique((array) (is_array($d) ? ($d['tokens'] ?? []) : [])) as $token) {
            if (!ShareStore::validToken($token)) { continue; }
            $n = self::size("$s/shares/$token.json") + self::size("$s/shares/views/$token.json");
            if ($n === 0) { continue; }
            $bytes += $n;
            $rec = json_decode((string) @file_get_contents("$s/shares/$token.json"), true);
            $expires = is_array($rec) ? strtotime((string) ($rec['expires'] ?? ''), $now) : false;
            if (!is_array($rec) || ($expires === false && ($rec['revoked'] ?? null) === null)) { $kept += $n; $any = true; $last = PHP_INT_MAX; continue; }
            $at = ($rec['revoked'] ?? null) !== null || $expires === false ? $now : max($now, $expires);
            $goes($at, $n);
            $any = true;
            $last = max($last ?? 0, $at);
        }
        if ($listBytes > 0) {
            if (!$any) { $goes($now, $listBytes); }                               // a list with no link left: the sweep's now
            elseif ($last === PHP_INT_MAX) { $kept += $listBytes; }
            else { $goes($last, $listBytes); }
        }
        return ['bytes' => $bytes, 'kept' => $kept];
    }

    private static function size(string $file): int
    {
        $n = @filesize($file);
        return $n === false || !is_file($file) ? 0 : (int) $n;
    }

    /** Every file under $dir, its subfolders' too, but the subfolder $except of $dir itself. */
    private static function tree(string $dir, ?string $except = null): int
    {
        if (!is_dir($dir)) { return 0; }
        $bytes = 0;
        try {
            $all = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
            $kept = $except === null ? $all : new \RecursiveCallbackFilterIterator($all,
                static fn(\SplFileInfo $f): bool => !($f->getFilename() === $except && $f->getPath() === $dir));
            $it = new \RecursiveIteratorIterator($kept);
            foreach ($it as $f) {
                if ($f->isFile()) { $bytes += (int) $f->getSize(); }
            }
        } catch (\Throwable) {
            // a folder that went while it was read: what was read so far
        }
        return $bytes;
    }

    /** The files right in $dir (dotfiles too): [name, bytes, file time]. @return list<array{0: string, 1: int, 2: int}> */
    private static function files(string $dir): array
    {
        $names = is_dir($dir) ? @scandir($dir) : false;
        $out = [];
        foreach ($names ?: [] as $name) {
            $f = $dir . '/' . $name;
            if ($name === '.' || $name === '..' || !is_file($f)) { continue; }
            $out[] = [$name, (int) @filesize($f), (int) @filemtime($f)];
        }
        return $out;
    }
}
