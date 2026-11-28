<?php
namespace App\Lib\Harvester\Training;

use App\Lib\Clock;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Reveal\RevealResult;

/**
 * The page-control training log (harvester.yml training.*): every control a page reveal
 * considered, one JSON line each (ControlRecords), appended to one file per UTC day,
 * <dir>/YYYY-MM-DD.jsonl (default storage/scourjet/training/controls, never committed: storage/
 * is git-ignored). A day's file stops growing at its size cap (whole reveals that would pass it
 * are dropped); files older than the retention are deleted when a day's file is started.
 *
 * Written only while a pass reveals pages (reveal.enabled) and training.log_controls is on, or
 * by the offline replay (bin/control-log-replay.php). Writing never fails a pass: an error is
 * kept as lastError() and the reveal goes on.
 */
final class ControlLog
{
    public const DEFAULT_RETENTION_DAYS = 180;
    public const DEFAULT_MAX_MB_PER_DAY = 50;

    /** @var callable(): int */
    private $clock;
    private ?string $lastError = null;

    /** @param ?callable(): int $clock */
    public function __construct(
        private readonly string $dir,
        private readonly int $retentionDays = self::DEFAULT_RETENTION_DAYS,
        private readonly int $maxBytesPerDay = self::DEFAULT_MAX_MB_PER_DAY * 1048576,
        private readonly ControlRecords $records = new ControlRecords([]),
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
    }

    /**
     * The log the config asks for, or null when training.log_controls is off. With a workspace,
     * that workspace's own subdirectory (<dir>/<workspace>/YYYY-MM-DD.jsonl): one workspace's
     * page controls never share a file with another's.
     */
    public static function fromConfig(HarvesterConfig $global, ?string $workspaceId = null): ?self
    {
        if (!$global->trainingLogControls()) {
            return null;
        }
        $dir = $global->trainingControlsDir();
        if ($workspaceId !== null) {
            $safe = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $workspaceId);
            $dir .= '/' . ($safe !== '' ? $safe : 'default');
        }
        return new self($dir, $global->trainingRetentionDays(), $global->trainingMaxMbPerDay() * 1048576, ControlRecords::installed());
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** The day's file. */
    public function path(?int $at = null): string
    {
        return $this->dir . '/' . gmdate('Y-m-d', $at ?? ($this->clock)()) . '.jsonl';
    }

    /**
     * Logs the controls one reveal considered (ControlRecords::build).
     *
     * @param list<string> $kinds
     * @param ?array{fields?: list<string>, final?: array<string,string>, read?: bool} $page null: a replay
     * @return int records written
     */
    public function reveal(RevealResult $r, string $url, string $source, array $kinds, ?array $page): int
    {
        try {
            return $this->append($this->records->build($r, $url, $source, $kinds, $page, ($this->clock)()));
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            return 0;
        }
    }

    /**
     * Appends records to the day's file, all or none (none when they would pass the day's cap).
     *
     * @param list<array<string,mixed>> $records
     * @return int records written
     */
    public function append(array $records): int
    {
        if ($records === []) {
            return 0;
        }
        $lines = '';
        foreach ($records as $rec) {
            $lines .= json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            $this->lastError = 'cannot create ' . $this->dir;
            return 0;
        }
        $path = $this->path();
        clearstatcache(true, $path);
        $size = is_file($path) ? (int) filesize($path) : -1;
        if ($size < 0) {
            $this->prune();
        }
        if (max(0, $size) + strlen($lines) > $this->maxBytesPerDay) {
            return 0;
        }
        if (@file_put_contents($path, $lines, FILE_APPEND | LOCK_EX) === false) {
            $this->lastError = 'cannot write ' . $path;
            return 0;
        }
        return count($records);
    }

    /** Deletes the day files older than the retention. @return int files deleted */
    public function prune(): int
    {
        $cut = gmdate('Y-m-d', ($this->clock)() - $this->retentionDays * 86400);
        $n = 0;
        foreach (glob($this->dir . '/*.jsonl') ?: [] as $f) {
            $day = basename($f, '.jsonl');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 && $day < $cut && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }
}
