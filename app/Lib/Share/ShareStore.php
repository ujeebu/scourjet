<?php

namespace App\Lib\Share;

use App\Lib\Account\JsonFile;

/**
 * The share links' files (design section 6), at the storage's root, not per workspace (tokens are global):
 *  - <root>/<token>.json: the link's record and its frozen copy {v, token, dataset, workspace, created, updated, expires,
 *    revoked, copy}, written only when the link is made, updated or revoked;
 *  - <root>/views/<token>.json: {count, last}, written on every view (apart, so a view never rewrites the copy); no address;
 *  - <root>/by-dataset/<dataset>.json: {tokens}, the search's links.
 * A token is 16 random bytes in base64url (22 characters) and is checked before any path is built from it; a dataset id
 * likewise. Every read for a visitor (live) checks revoked and expired. Updates and revocations name the workspace and the
 * search, and a link of another workspace or search is left as it is.
 *
 * A link and its copy are kept as the privacy notice says, no longer: revoked, they are deleted at once (revoke); expired
 * (share.days from when they were made or last updated), by the daily retention sweep (sweep); with their search, when it
 * is deleted (deleteForDataset). Each time, its record, its view count and its line in the search's list go together.
 */
final class ShareStore
{
    public const TOKEN = '/^[A-Za-z0-9_-]{22}$/';
    private const DATASET = '/^[A-Za-z0-9_-]{1,64}$/';

    public function __construct(private readonly string $root) {}

    /** Under the install's storage (SCOURJET_STORAGE, else storage/scourjet). */
    public static function installed(): self
    {
        return self::in((string) (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet'));
    }

    public static function in(string $storageDir): self
    {
        return new self(rtrim($storageDir, '/') . '/shares');
    }

    public function root(): string
    {
        return $this->root;
    }

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && preg_match(self::TOKEN, $token) === 1;
    }

    /** @param array<string, mixed> $copy FrozenCopy's @return array<string, mixed> the record */
    public function create(string $datasetId, string $workspaceId, array $copy, int $now, int $days): array
    {
        if (preg_match(self::DATASET, $datasetId) !== 1) { throw new \InvalidArgumentException('not a search id'); }
        do { $token = self::newToken(); } while (is_file($this->file($token)));
        $at = self::time($now);
        $rec = ['v' => 1, 'token' => $token, 'dataset' => $datasetId, 'workspace' => $workspaceId, 'created' => $at, 'updated' => $at,
            'expires' => self::time($now + $days * 86400), 'revoked' => null, 'copy' => $copy];
        (new JsonFile($this->file($token), true))->update(static fn(array $d): array => $rec);
        (new JsonFile($this->index($datasetId)))->update(static fn(array $d): array => ['tokens' => array_values(array_unique([...array_map('strval', (array) ($d['tokens'] ?? [])), $token]))]);
        return $rec;
    }

    /** The record as stored, whatever its state; null for a malformed or unknown token. @return ?array<string, mixed> */
    public function get(string $token): ?array
    {
        if (!self::validToken($token) || !is_file($this->file($token))) { return null; }
        $d = json_decode((string) @file_get_contents($this->file($token)), true);
        return is_array($d) && ($d['token'] ?? null) === $token ? $d : null;
    }

    /** The record a visitor may see: null when the token is malformed, unknown, revoked or expired. @return ?array<string, mixed> */
    public function live(string $token, int $now): ?array
    {
        $rec = $this->get($token);
        return $rec !== null && self::isLive($rec, $now) ? $rec : null;
    }

    /** @param array<string, mixed> $rec */
    public static function isLive(array $rec, int $now): bool
    {
        $expires = strtotime((string) ($rec['expires'] ?? ''), $now);
        return ($rec['revoked'] ?? null) === null && $expires !== false && $now < $expires;
    }

    /**
     * The search's links its workspace may see (revoked ones left out, expired ones kept: Update renews them), newest first,
     * each with its views. @return list<array<string, mixed>>
     */
    public function forDataset(string $datasetId, string $workspaceId, int $now): array
    {
        if (preg_match(self::DATASET, $datasetId) !== 1) { return []; }
        $out = [];
        foreach ((array) ((new JsonFile($this->index($datasetId)))->read()['tokens'] ?? []) as $token) {
            $rec = $this->get((string) $token);
            if ($rec === null || ($rec['dataset'] ?? '') !== $datasetId || ($rec['workspace'] ?? '') !== $workspaceId || ($rec['revoked'] ?? null) !== null) { continue; }
            unset($rec['copy']);
            $out[] = $rec + ['views' => $this->views((string) $token), 'live' => self::isLive($rec, $now)];
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) $b['created'], (string) $a['created']));
        return $out;
    }

    /**
     * Replaces the link's copy and renews its expiry, keeping the link; null when the token is not this workspace's link of
     * this search, or it was revoked. @param array<string, mixed> $copy @return ?array<string, mixed>
     */
    public function update(string $token, string $workspaceId, string $datasetId, array $copy, int $now, int $days): ?array
    {
        if (!$this->owned($token, $workspaceId, $datasetId)) { return null; }
        $done = null;
        (new JsonFile($this->file($token), true))->update(static function (array $d) use ($copy, $now, $days, &$done): array {
            if (($d['revoked'] ?? null) !== null) { return $d; }
            $done = array_replace($d, ['copy' => $copy, 'updated' => self::time($now), 'expires' => self::time($now + $days * 86400)]);
            return $done;
        });
        return $done;
    }

    /**
     * Revokes the link for good: it and its frozen copy are deleted at once (its record, its view count, its line in the
     * search's list), so the link answers as an unknown one. False when it is not this workspace's link of this search.
     */
    public function revoke(string $token, string $workspaceId, string $datasetId, int $now): bool
    {
        if (!$this->owned($token, $workspaceId, $datasetId)) { return false; }
        $this->remove($token, $datasetId);
        return true;
    }

    /**
     * Every link of a search deleted with it (RunCoordinator::deleteDataset): each record with its copy and view count, and
     * the search's list. Only the links its list names, each checked to be this search's. $dryRun: only counted.
     *
     * @return array{files: int, bytes: int} what was deleted (or would be)
     */
    public function deleteForDataset(string $datasetId, bool $dryRun = false): array
    {
        $out = ['files' => 0, 'bytes' => 0];
        if (preg_match(self::DATASET, $datasetId) !== 1) { return $out; }
        foreach ((array) ((new JsonFile($this->index($datasetId)))->read()['tokens'] ?? []) as $token) {
            $rec = self::validToken($token) ? $this->get((string) $token) : null;
            if ($rec !== null && ($rec['dataset'] ?? null) !== $datasetId) { continue; }   // another search's: never
            if (self::validToken($token)) { $out = self::sum($out, $this->remove((string) $token, null, $dryRun)); }
        }
        return self::sum($out, self::removeFile($this->index($datasetId), $dryRun));
    }

    /**
     * The daily retention sweep's part (Service\Retention\RetentionSweep): every link that no longer works, revoked or
     * expired (share.days after it was made or last updated, as its record says), and every link of a search that no
     * longer exists, deleted with its copy; then the view counts and the searches' lists left with no link. Only files
     * named as tokens and dataset ids are looked at. $dryRun: only counted.
     *
     * @param callable(string): bool $datasetExists whether a search of that id exists
     * @param list<string> $skip the searches whose links are not looked at
     * @return array{links: int, files: int, bytes: int} what was deleted (or would be)
     */
    public function sweep(int $now, callable $datasetExists, bool $dryRun = false, array $skip = []): array
    {
        $out = ['links' => 0, 'files' => 0, 'bytes' => 0];
        $gone = [];
        $skip = array_flip($skip);
        foreach (glob($this->root . '/*.json') ?: [] as $f) {
            $token = basename($f, '.json');
            if (!self::validToken($token)) { continue; }
            $rec = $this->get($token);
            if ($rec === null) { continue; }   // unreadable now: looked at again tomorrow
            $dataset = (string) ($rec['dataset'] ?? '');
            if (isset($skip[$dataset])) { continue; }
            if (self::isLive($rec, $now) && preg_match(self::DATASET, $dataset) === 1 && $datasetExists($dataset)) { continue; }
            $out['links']++;
            $out = self::sum($out, $this->remove($token, preg_match(self::DATASET, $dataset) === 1 ? $dataset : null, $dryRun));
            $gone[$token] = true;
        }
        // A view count whose link is gone.
        foreach (glob($this->root . '/views/*.json') ?: [] as $f) {
            $token = basename($f, '.json');
            if (self::validToken($token) && !isset($gone[$token]) && !is_file($this->root . '/' . $token . '.json')) {
                $out = self::sum($out, self::removeFile($f, $dryRun));
            }
        }
        // A search's list that names no link left.
        foreach (glob($this->root . '/by-dataset/*.json') ?: [] as $f) {
            $dataset = basename($f, '.json');
            if (preg_match(self::DATASET, $dataset) !== 1 || isset($skip[$dataset])) { continue; }
            $left = array_filter((array) ((new JsonFile($f))->read()['tokens'] ?? []),
                fn($t): bool => self::validToken($t) && !isset($gone[$t]) && is_file($this->root . '/' . $t . '.json'));
            if ($left === []) { $out = self::sum($out, self::removeFile($f, $dryRun)); }
        }
        return $out;
    }

    /**
     * One link deleted: its record and copy, its view count, and (given its search) its line in that search's list, which
     * goes once it names no other link. @return array{files: int, bytes: int}
     */
    private function remove(string $token, ?string $datasetId, bool $dryRun = false): array
    {
        $out = self::sum(self::removeFile($this->file($token), $dryRun), self::removeFile($this->root . '/views/' . $token . '.json', $dryRun));
        if ($datasetId === null || $dryRun || !is_file($this->index($datasetId))) { return $out; }
        $left = (new JsonFile($this->index($datasetId)))->update(static fn(array $d): array =>
            ['tokens' => array_values(array_filter(array_map('strval', (array) ($d['tokens'] ?? [])), static fn(string $t): bool => $t !== $token))]);
        if ($left['tokens'] === []) { $out = self::sum($out, self::removeFile($this->index($datasetId))); }
        return $out;
    }

    /** A file and its lock deleted (or, $dryRun, counted). @return array{files: int, bytes: int} */
    private static function removeFile(string $path, bool $dryRun = false): array
    {
        if (!is_file($path)) { return ['files' => 0, 'bytes' => 0]; }
        $bytes = (int) @filesize($path);
        if ($dryRun) { return ['files' => 1, 'bytes' => $bytes]; }
        if (!@unlink($path)) { return ['files' => 0, 'bytes' => 0]; }
        @unlink($path . '.lock');
        return ['files' => 1, 'bytes' => $bytes];
    }

    /** @param array<string, int> $a @param array{files: int, bytes: int} $b @return array<string, int> */
    private static function sum(array $a, array $b): array
    {
        $a['files'] += $b['files'];
        $a['bytes'] += $b['bytes'];
        return $a;
    }

    /** Counts one view of a link (its count and the time, nothing of the visitor). @return array{count: int, last: string} */
    public function view(string $token, int $now): array
    {
        if (!self::validToken($token)) { return ['count' => 0, 'last' => '']; }
        $d = (new JsonFile($this->root . '/views/' . $token . '.json'))->update(static fn(array $d): array => ['count' => (int) ($d['count'] ?? 0) + 1, 'last' => self::time($now)]);
        return ['count' => (int) $d['count'], 'last' => (string) $d['last']];
    }

    /** @return array{count: int, last: string} */
    public function views(string $token): array
    {
        if (!self::validToken($token)) { return ['count' => 0, 'last' => '']; }
        $d = (new JsonFile($this->root . '/views/' . $token . '.json'))->read();
        return ['count' => (int) ($d['count'] ?? 0), 'last' => (string) ($d['last'] ?? '')];
    }

    private function owned(string $token, string $workspaceId, string $datasetId): bool
    {
        $rec = $this->get($token);
        return $rec !== null && $workspaceId !== '' && ($rec['workspace'] ?? null) === $workspaceId && ($rec['dataset'] ?? null) === $datasetId;
    }

    private function file(string $token): string
    {
        if (!self::validToken($token)) { throw new \InvalidArgumentException('not a share token'); }
        return $this->root . '/' . $token . '.json';
    }

    private function index(string $datasetId): string
    {
        return $this->root . '/by-dataset/' . $datasetId . '.json';
    }

    private static function time(int $t): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $t);
    }
}
