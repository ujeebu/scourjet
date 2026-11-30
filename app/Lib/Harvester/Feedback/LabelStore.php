<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Clock;

/**
 * Every user mark, as a labelled example, per workspace: one append-only JSON-lines file per
 * workspace ({dir}/{workspace}.jsonl). A line is never changed: a new mark on the same row or
 * cell, or clearing it, appends another line, and current() keeps the latest of each. Each line
 * carries the format version `v` (VERSION). Labels never leave their workspace's file.
 *
 * Appends take the file's own lock, a leaf (nothing else is locked while it is held). A torn
 * last line (a writer killed mid-write) is skipped on reading. Without a directory the labels
 * are kept in memory (tests).
 */
final class LabelStore
{
    public const VERSION = 1;

    /** @var array<string, list<array<string,mixed>>> the in-memory store (no directory) */
    private array $memory = [];

    public function __construct(private readonly ?string $dir = null) {}

    /** The folder of its files (null: kept in memory). */
    public function dir(): ?string
    {
        return $this->dir;
    }

    /**
     * Append one label; `v`, `id` and `at` are set when missing. @param array<string,mixed> $label
     * @return array<string,mixed> the label as stored
     */
    public function append(string $workspace, array $label): array
    {
        $label = array_merge(['v' => self::VERSION, 'id' => bin2hex(random_bytes(8)), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())], $label);
        if ($this->dir === null) {
            $this->memory[self::safe($workspace)][] = $label;
            return $label;
        }
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0777, true);
        }
        $line = json_encode($label, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        $h = @fopen($this->file($workspace), 'ab');
        if ($h === false) {
            throw new \RuntimeException('Could not open the label store of workspace ' . $workspace);
        }
        try {
            if (!flock($h, LOCK_EX) || fwrite($h, $line) !== strlen($line)) {
                throw new \RuntimeException('Could not write the label store of workspace ' . $workspace);
            }
            fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return $label;
    }

    /** Every label of the workspace, oldest first. @return list<array<string,mixed>> */
    public function all(string $workspace): array
    {
        if ($this->dir === null) {
            return $this->memory[self::safe($workspace)] ?? [];
        }
        $file = $this->file($workspace);
        if (!is_file($file)) {
            return [];
        }
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $l = json_decode($line, true);
            if (is_array($l) && isset($l['dataset'], $l['row'], $l['mark'])) {
                $out[] = $l;
            }
        }
        return $out;
    }

    /**
     * The marks that stand: the latest label of each row and of each cell, without the cleared
     * ones, oldest first. @return list<array<string,mixed>>
     */
    public function current(string $workspace): array
    {
        $latest = [];
        foreach ($this->all($workspace) as $l) {
            $k = self::key($l);
            unset($latest[$k]);   // re-added last: the order is the latest label's
            $latest[$k] = $l;
        }
        return array_values(array_filter($latest, static fn(array $l): bool => $l['mark'] !== 'clear'));
    }

    /**
     * Clear every mark of one dataset that still stands (Start over): a `clear` label is appended
     * for each, so current() no longer returns them while all() keeps the history. Marks of other
     * datasets are untouched. @return int the marks cleared
     */
    public function clearDataset(string $workspace, string $datasetId, string $user = 'local'): int
    {
        $n = 0;
        foreach ($this->current($workspace) as $l) {
            if ((string) $l['dataset'] !== $datasetId) { continue; }
            $this->append($workspace, ['user' => $user, 'dataset' => $datasetId, 'search' => (string) ($l['search'] ?? ''),
                'row' => (string) $l['row'], 'column' => $l['column'] ?? null, 'mark' => 'clear', 'code' => 'start_over']);
            $n++;
        }
        return $n;
    }

    /**
     * Deleted searches' marks go with them, their history too (the one change that is not an append): every line of those
     * datasets is taken out of the workspace's file, or of every workspace's when $workspace is null (searches whose
     * workspace is no longer known), rewritten in place under the file's lock, so an append waiting on it lands after. What
     * the marks taught the host knowledge stays (workspace knowledge). $dryRun: only counted.
     *
     * @param list<string> $datasetIds
     * @return int the lines removed (or that would be)
     */
    public function forgetDatasets(?string $workspace, array $datasetIds, bool $dryRun = false): int
    {
        $ids = array_flip(array_filter(array_map('strval', $datasetIds), static fn(string $id): bool => $id !== ''));
        if ($ids === []) { return 0; }
        $gone = static function (string $line) use ($ids): bool {
            $l = json_decode($line, true);
            return is_array($l) && isset($ids[(string) ($l['dataset'] ?? '')]);
        };
        if ($this->dir === null) {
            $n = 0;
            foreach ($workspace !== null ? [self::safe($workspace)] : array_keys($this->memory) as $w) {
                $before = $this->memory[$w] ?? [];
                $kept = array_values(array_filter($before, static fn(array $l): bool => !isset($ids[(string) ($l['dataset'] ?? '')])));
                $n += count($before) - count($kept);
                if (!$dryRun && $before !== []) { $this->memory[$w] = $kept; }
            }
            return $n;
        }
        $files = $workspace !== null ? [$this->file($workspace)] : (glob($this->dir . '/*.jsonl') ?: []);
        $n = 0;
        foreach ($files as $file) {
            if (!is_file($file) || is_link($file)) { continue; }
            $h = @fopen($file, $dryRun ? 'rb' : 'r+b');
            if ($h === false) { continue; }
            try {
                if (!flock($h, $dryRun ? LOCK_SH : LOCK_EX)) { continue; }
                $lines = [];
                while (($line = fgets($h)) !== false) { $lines[] = $line; }
                $kept = array_values(array_filter($lines, static fn(string $line): bool => !$gone($line)));
                $removed = count($lines) - count($kept);
                $n += $removed;
                if ($dryRun || $removed === 0) { continue; }
                $data = implode('', $kept);
                if (!rewind($h) || !ftruncate($h, 0) || fwrite($h, $data) !== strlen($data)) {
                    throw new \RuntimeException('Could not rewrite the label store ' . basename($file));
                }
                fflush($h);
            } finally {
                flock($h, LOCK_UN);
                fclose($h);
            }
        }
        return $n;
    }

    /** What a label marks: a row, or one cell of it. */
    public static function key(array $label): string
    {
        return $label['dataset'] . '/' . $label['row'] . '/' . ($label['column'] ?? '');
    }

    private function file(string $workspace): string
    {
        return $this->dir . '/' . self::safe($workspace) . '.jsonl';
    }

    /** A workspace id as a file name: anything but letters, digits, `-` and `_` is dropped. */
    private static function safe(string $workspace): string
    {
        $s = (string) preg_replace('/[^A-Za-z0-9_-]+/', '', $workspace);
        return $s !== '' ? $s : 'default';
    }
}
