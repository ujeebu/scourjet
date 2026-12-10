<?php
namespace App\Lib\Harvester\Service\Retention;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Llm\LlmRecorder;
use App\Lib\Harvester\Read\{PageCache, PageRetention};
use App\Lib\Share\ShareStore;

/**
 * The daily retention sweep: what the privacy notice ("How long we keep it") says goes by itself is deleted, in every
 * search, whether or not it runs again. Run by the scheduler's tick once a day (daily: its own stamp, the last attempt), or
 * by hand (bin/retention-sweep.php, --dry-run to only count):
 *
 * - Saved pages: each page read more than cache.delete_after_days ago (its file time; PageRetention: self-hosted, later
 *   when the search's Limits reuse pages longer), with its page marker (PageCache::deleteReadBefore).
 * - AI recordings: each one last written more than llm.retention_days ago (LlmRecorder::deleteExpired), as a run's start
 *   does too.
 * - Share links: each one revoked or expired (share.days from when it was made or last updated), and each one of a search
 *   that no longer exists, with its frozen copy and view count (ShareStore::sweep).
 * - What a search deleted before Delete removed everything (or a file a stopped worker wrote after it) left: every file of
 *   a search with no record, as Delete removes it (SearchPurge::orphans), once a day has gone by since the last write.
 * - Worker logs (hosted edition only): each run's worker output (<run>.run.log, <run>.pass-end.log, at the storage's root)
 *   last written more than LOG_DAYS ago, as the notice's "Application logs: 8 weeks" says; a search's Delete removes them
 *   sooner. A self-hosted install keeps them.
 * - Start over copies: each copy a Start over kept of what it deleted (<storage>/start-over/<search>/<time>/), made more
 *   than thresholds.json start_over.keep_days ago (StartOverCopies::sweep); a search's Delete removes them sooner.
 *
 * Every path is built from a checked search id or share token inside the storage; nothing outside it is looked at. What
 * each part removed is said in counts and bytes, never a name or content.
 */
final class RetentionSweep
{
    private const DAY = 86400;
    private const SAFE = '/^[A-Za-z0-9_-]{1,64}$/';
    private const STAMP = 'retention-last-attempt';

    /** Days a run's worker log is kept after its last write (the privacy notice: application logs, 8 weeks). */
    public const LOG_DAYS = 56;

    /** @var callable(): int */
    private $clock;

    /**
     * @param int $recordingDays days an AI recording is kept after its last write (llm.retention_days)
     */
    public function __construct(
        private readonly string $storageDir,
        private readonly PageRetention $pages,
        private readonly int $recordingDays = 90,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /** With harvester.yml's rules (cache.ttl_days, cache.delete_after_days, llm.retention_days). */
    public static function inStorage(string $storageDir, HarvesterConfig $cfg, ?callable $clock = null): self
    {
        return new self($storageDir, PageRetention::fromConfig($cfg), $cfg->llmRecordRetentionDays(), $clock);
    }

    /**
     * The scheduler's once a day (it runs every 15 minutes): the sweep when its last attempt (<storage>/retention-last-attempt,
     * written first, so a failing one waits for tomorrow) is 23 hours old or more. @return ?array<string, array<string, int>>
     * what it removed (run's), null when it was not due
     */
    public function daily(): ?array
    {
        $now = ($this->clock)();
        $stamp = rtrim($this->storageDir, '/') . '/' . self::STAMP;
        $last = @file_get_contents($stamp);
        if (is_string($last) && ctype_digit(trim($last)) && $now - (int) trim($last) < 23 * 3600) { return null; }
        if (!is_dir($this->storageDir)) { return null; }
        @file_put_contents($stamp, (string) $now);
        return $this->run();
    }

    /**
     * One sweep now. $dryRun: nothing is deleted; what would be is counted.
     *
     * @return array{pages: array{searches: int, files: int, bytes: int}, recordings: array{files: int, bytes: int},
     *               shares: array{links: int, files: int, bytes: int},
     *               deleted_searches: array{searches: int, files: int, bytes: int, marks: int, notifications: int},
     *               logs: array{files: int, bytes: int}, start_over: array{copies: int, files: int, bytes: int}}
     */
    public function run(bool $dryRun = false): array
    {
        $now = ($this->clock)();
        $s = rtrim($this->storageDir, '/');
        $out = [];
        // What deleted searches left first: their pages, recordings and links are then not counted twice.
        $purge = new SearchPurge($s);
        $orphans = ['searches' => 0, 'files' => 0, 'bytes' => 0, 'marks' => 0, 'notifications' => 0];
        $found = $purge->orphans($now - self::DAY);
        foreach ($found as $id => $runIds) {
            $gone = $purge->purge((string) $id, $dryRun, $runIds, null, false, false);
            if ($gone['files'] === 0) { continue; }
            $orphans['searches']++;
            $orphans['files'] += $gone['files'];
            $orphans['bytes'] += $gone['bytes'];
        }
        // The stop flags of runs gone a day or more.
        $flags = $purge->staleFlags($now - self::DAY, $dryRun);
        $orphans['files'] += $flags['files'];
        $orphans['bytes'] += $flags['bytes'];
        // Their marks and notifications, and those of every search with no record, in one pass over the files the workspaces share.
        $orphans = array_replace($orphans, $purge->forgetShared(array_values(array_unique([...array_map('strval', array_keys($found)), ...$purge->sharedOrphans()])), null, $dryRun));
        // A dry run deletes nothing: the orphans' pages, recordings and links, counted with them, are not counted again below.
        $orphaned = $dryRun ? $found : [];

        $pages = ['searches' => 0, 'files' => 0, 'bytes' => 0];
        foreach (glob($s . '/cache/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);
            if (preg_match(self::SAFE, $id) !== 1 || is_link($dir) || isset($orphaned[$id])) { continue; }
            $days = $this->pages->deleteAfterDays($this->budget($s, $id));
            $gone = PageCache::deleteReadBefore($dir, $now - $days * self::DAY, $dryRun);
            if ($gone['files'] === 0) { continue; }
            $pages['searches']++;
            $pages['files'] += $gone['files'];
            $pages['bytes'] += $gone['bytes'];
        }
        $out['pages'] = $pages;

        $recordings = ['files' => 0, 'bytes' => 0];
        if (is_dir($s . '/llm-log')) {
            $recordings = LlmRecorder::deleteExpired($s . '/llm-log', $this->recordingDays, $now, $dryRun, array_keys($orphaned));
        }
        $out['recordings'] = $recordings;

        $exists = static fn(string $id): bool => preg_match(self::SAFE, $id) === 1 && is_file($s . '/datasets/' . $id . '.json');
        $out['shares'] = is_dir($s . '/shares') ? ShareStore::in($s)->sweep($now, $exists, $dryRun, array_keys($orphaned)) : ['links' => 0, 'files' => 0, 'bytes' => 0];
        $out['deleted_searches'] = $orphans;
        // A dry run left the orphans' worker logs in place: they were counted with them, so not again here.
        $orphanRuns = [];
        foreach ($orphaned as $runIds) { foreach ((array) $runIds as $r) { $orphanRuns[(string) $r] = true; } }
        // Hosted edition only: its privacy notice states 8 weeks; a self-hosted install's logs are its operator's to keep.
        $out['logs'] = $this->pages->hosted() ? $this->workerLogs($s, $now - self::LOG_DAYS * self::DAY, $dryRun, $orphanRuns) : ['files' => 0, 'bytes' => 0];
        $out['start_over'] = (new StartOverCopies($s))->sweep($now - StartOverCopies::keepDays() * self::DAY, $dryRun, array_map('strval', array_keys($orphaned)), $now);
        return $out;
    }

    /**
     * The runs' worker logs at the storage's root last written before $before: deleted (or, in a dry run, counted). Only a
     * plain file whose run id is letters, digits, - and _ is looked at; the runs in $skip are passed over.
     * @param array<string, true> $skip @return array{files: int, bytes: int}
     */
    private function workerLogs(string $s, int $before, bool $dryRun, array $skip = []): array
    {
        $gone = ['files' => 0, 'bytes' => 0];
        foreach ([...(glob($s . '/*.run.log') ?: []), ...(glob($s . '/*.pass-end.log') ?: [])] as $f) {
            $id = preg_replace('/\.(run|pass-end)\.log$/', '', basename($f));
            if (!is_string($id) || preg_match(self::SAFE, $id) !== 1 || isset($skip[$id]) || is_link($f) || !is_file($f)) { continue; }
            $t = @filemtime($f);
            if ($t === false || $t >= $before) { continue; }
            $bytes = (int) @filesize($f);
            if (!$dryRun && !@unlink($f)) { continue; }
            $gone['files']++;
            $gone['bytes'] += $bytes;
        }
        return $gone;
    }

    /** What a sweep removed, said in counts and bytes (the scheduler's log line). @param array<string, array<string, int>> $r run()'s */
    public static function said(array $r, bool $dryRun = false): string
    {
        $mb = static fn(int $b): string => number_format($b / 1048576, 1) . ' MB';
        $p = $r['pages'];
        $rec = $r['recordings'];
        $sh = $r['shares'];
        $o = $r['deleted_searches'];
        $l = $r['logs'] ?? ['files' => 0, 'bytes' => 0];
        $so = $r['start_over'] ?? ['copies' => 0, 'files' => 0, 'bytes' => 0];
        return ($dryRun ? 'retention sweep (dry run, nothing deleted) would remove: ' : 'retention sweep removed: ')
            . "saved pages {$p['files']} file(s), {$mb($p['bytes'])}, in {$p['searches']} search(es); "
            . "AI recordings {$rec['files']} file(s), {$mb($rec['bytes'])}; "
            . "share links {$sh['links']} ({$sh['files']} file(s), {$mb($sh['bytes'])}); "
            . "deleted searches' files {$o['files']} file(s), {$mb($o['bytes'])}, of {$o['searches']} search(es), with {$o['marks']} mark(s) and {$o['notifications']} notification(s); "
            . "worker logs {$l['files']} file(s), {$mb($l['bytes'])}; "
            . "start over copies {$so['copies']} ({$so['files']} file(s), {$mb($so['bytes'])})";
    }

    /** The search's budget (its Limits), [] when its record cannot be read. @return array<string, mixed> */
    private function budget(string $s, string $id): array
    {
        $raw = @file_get_contents($s . '/datasets/' . $id . '.json');
        $a = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($a)) { return []; }
        try {
            return Dataset::fromArray($a)->budget;
        } catch (\Throwable) {
            return is_array($a['budget'] ?? null) ? $a['budget'] : [];
        }
    }
}
