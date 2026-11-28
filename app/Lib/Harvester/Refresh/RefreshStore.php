<?php
namespace App\Lib\Harvester\Refresh;

/**
 * Where refresh sessions keep their records (the parked refresh_core), one folder per dataset under the storage's
 * `refresh/`:
 *
 * - `before-<search>.json`: the rows as the refresh session found them (Snapshot), the version its changes are told against;
 * - `tape-<search>.jsonl`: what the session's passes read and saw (RefreshTape), appended as they go, so a worker that dies
 *   leaves what it did;
 * - `changes/<search>.json`: the session's change set (ChangeSetBuilder), written once and never changed: the manifest the
 *   delivery (Go step 6) will send;
 * - `history.jsonl`: every version of every value a refresh changed or a person restored (ValueHistory), appended;
 * - `occurrences.json`: the schedule occurrences the Go scheduler started here, by id, with what each became (one
 *   occurrence is one refresh, however often Go asks).
 *
 * Writes are atomic (a temporary file renamed) or appends under a lock; reads never lock.
 */
final class RefreshStore
{
    /** Occurrences kept per dataset (the newest). */
    private const OCCURRENCES_KEPT = 60;

    public function __construct(private readonly string $dir) {}

    public function dir(): string
    {
        return $this->dir;
    }

    /** The dataset's folder. Ids are the app's (hex and dashes): anything else is refused, never a path. */
    private function dsDir(string $datasetId): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $datasetId) !== 1) { throw new \InvalidArgumentException('not a dataset id'); }
        return rtrim($this->dir, '/') . '/' . $datasetId;
    }

    private static function safeId(string $id): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1) { throw new \InvalidArgumentException('not an id'); }
        return $id;
    }

    // ── The rows before ──

    /** @param array<string, mixed> $snapshot */
    public function writeSnapshot(string $datasetId, string $searchId, array $snapshot): void
    {
        $this->writeJson($this->dsDir($datasetId) . '/before-' . self::safeId($searchId) . '.json', $snapshot);
    }

    /** @return ?array<string, mixed> */
    public function snapshot(string $datasetId, string $searchId): ?array
    {
        return $this->readJson($this->dsDir($datasetId) . '/before-' . self::safeId($searchId) . '.json');
    }

    // ── The tape ──

    /** @param array<string, mixed> $entry */
    public function appendTape(string $datasetId, string $searchId, array $entry): void
    {
        $this->append($this->dsDir($datasetId) . '/tape-' . self::safeId($searchId) . '.jsonl', [$entry]);
    }

    /** @return list<array<string, mixed>> */
    public function tape(string $datasetId, string $searchId): array
    {
        return $this->readLines($this->dsDir($datasetId) . '/tape-' . self::safeId($searchId) . '.jsonl');
    }

    // ── Change sets ──

    /**
     * Keep a session's change set, once: a set already written stays as it is (false), so a finish that runs twice (the
     * pass's end and a Stop racing it) never changes what was announced.
     *
     * @param array<string, mixed> $set
     */
    public function writeChangeSet(string $datasetId, string $searchId, array $set): bool
    {
        $path = $this->dsDir($datasetId) . '/changes/' . self::safeId($searchId) . '.json';
        if (is_file($path)) { return false; }
        $this->writeJson($path, $set);
        return true;
    }

    /** @return ?array<string, mixed> */
    public function changeSet(string $datasetId, string $searchId): ?array
    {
        return $this->readJson($this->dsDir($datasetId) . '/changes/' . self::safeId($searchId) . '.json');
    }

    /**
     * The dataset's change sets, newest first, each as written.
     *
     * @return list<array<string, mixed>>
     */
    public function changeSets(string $datasetId): array
    {
        $out = [];
        foreach (glob($this->dsDir($datasetId) . '/changes/*.json') ?: [] as $f) {
            $set = $this->readJson($f);
            if (is_array($set)) { $out[] = $set; }
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
        return $out;
    }

    /** @return ?array<string, mixed> the newest change set, null when no refresh ended yet */
    public function latestChangeSet(string $datasetId): ?array
    {
        return $this->changeSets($datasetId)[0] ?? null;
    }

    // ── Value history ──

    /** @param list<array<string, mixed>> $versions */
    public function appendVersions(string $datasetId, array $versions): void
    {
        if ($versions !== []) { $this->append($this->dsDir($datasetId) . '/history.jsonl', $versions); }
    }

    /**
     * The versions kept, oldest first; of one row (and one of its fields) when named.
     *
     * @return list<array<string, mixed>>
     */
    public function versions(string $datasetId, ?string $rowId = null, ?string $field = null): array
    {
        $all = $this->readLines($this->dsDir($datasetId) . '/history.jsonl');
        if ($rowId === null) { return $all; }
        return array_values(array_filter($all, static fn(array $v): bool => (string) ($v['row'] ?? '') === $rowId
            && ($field === null || (string) ($v['field'] ?? '') === $field)));
    }

    /** @return array<string, int> row id => how many versions its values have (rows with none left out) */
    public function versionCounts(string $datasetId): array
    {
        $out = [];
        foreach ($this->versions($datasetId) as $v) {
            $id = (string) ($v['row'] ?? '');
            if ($id !== '') { $out[$id] = ($out[$id] ?? 0) + 1; }
        }
        return $out;
    }

    // ── Schedule occurrences (the Go scheduler's) ──

    /** @return ?array<string, mixed> what occurrence $occurrence became here, null when it never reached this dataset */
    public function occurrence(string $datasetId, string $occurrence): ?array
    {
        $all = $this->readJson($this->dsDir($datasetId) . '/occurrences.json') ?? [];
        return is_array($all[$occurrence] ?? null) ? $all[$occurrence] : null;
    }

    /**
     * Remember what an occurrence became, under the folder's lock; an occurrence already remembered keeps its first answer
     * (returned), so the same occurrence asked twice is one refresh.
     *
     * @param \Closure(): array<string, mixed> $start runs only when the occurrence is new, under the lock
     * @return array<string, mixed>
     */
    public function onceForOccurrence(string $datasetId, string $occurrence, \Closure $start): array
    {
        $dir = $this->dsDir($datasetId);
        @mkdir($dir, 0775, true);
        $lock = fopen($dir . '/occurrences.lock', 'c');
        if ($lock === false) { throw new \RuntimeException('the occurrence lock cannot be opened'); }
        try {
            flock($lock, LOCK_EX);
            $all = $this->readJson($dir . '/occurrences.json') ?? [];
            if (is_array($all[$occurrence] ?? null)) { return ['already' => true] + $all[$occurrence]; }
            $answer = $start();
            $all[$occurrence] = $answer;
            if (count($all) > self::OCCURRENCES_KEPT) {
                uasort($all, static fn($a, $b): int => strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? '')));
                $all = array_slice($all, -self::OCCURRENCES_KEPT, null, true);
            }
            $this->writeJson($dir . '/occurrences.json', $all);
            return $answer;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ── Locks and removal ──

    /**
     * Run $fn under the dataset's refresh lock (a finish, a restore): two finishes of one session never write at once.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    public function locked(string $datasetId, \Closure $fn): mixed
    {
        $dir = $this->dsDir($datasetId);
        @mkdir($dir, 0775, true);
        $lock = fopen($dir . '/refresh.lock', 'c');
        if ($lock === false) { throw new \RuntimeException('the refresh lock cannot be opened'); }
        try {
            flock($lock, LOCK_EX);
            return $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Everything the dataset's refreshes kept (the dataset was deleted). */
    public function deleteDataset(string $datasetId): void
    {
        $dir = $this->dsDir($datasetId);
        if (!is_dir($dir)) { return; }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($dir);
    }

    // ── Files ──

    /** @param array<mixed> $data */
    private function writeJson(string $path, array $data): void
    {
        @mkdir(dirname($path), 0775, true);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || file_put_contents($tmp, $json) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('a refresh record could not be written');
        }
    }

    /** @return ?array<mixed> */
    private function readJson(string $path): ?array
    {
        if (!is_file($path)) { return null; }
        $d = json_decode((string) file_get_contents($path), true);
        return is_array($d) ? $d : null;
    }

    /** @param list<array<string, mixed>> $lines */
    private function append(string $path, array $lines): void
    {
        @mkdir(dirname($path), 0775, true);
        $text = '';
        foreach ($lines as $l) {
            $json = json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json !== false) { $text .= $json . "\n"; }
        }
        if ($text !== '' && file_put_contents($path, $text, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('a refresh record could not be appended');
        }
    }

    /** @return list<array<string, mixed>> */
    private function readLines(string $path): array
    {
        if (!is_file($path)) { return []; }
        $out = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $d = json_decode($line, true);
            if (is_array($d)) { $out[] = $d; }
        }
        return $out;
    }
}
