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

    /** Revokes the link for good; false when it is not this workspace's link of this search. */
    public function revoke(string $token, string $workspaceId, string $datasetId, int $now): bool
    {
        if (!$this->owned($token, $workspaceId, $datasetId)) { return false; }
        (new JsonFile($this->file($token), true))->update(static fn(array $d): array => ($d['revoked'] ?? null) === null ? array_replace($d, ['revoked' => self::time($now)]) : $d);
        return true;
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
