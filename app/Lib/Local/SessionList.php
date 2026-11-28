<?php
namespace App\Lib\Local;

/**
 * The signed-in admin sessions the server still honours, in <storage>/meta/sessions.json (mode 600), each kept as the
 * SHA-256 of its id (the file never holds a usable cookie) with its end. A valid signature is not enough: a session must
 * also be listed, so signing out ends that one session for good, and a password change or `scourjet logout-all` (clear)
 * ends every one, open live streams included at their next reconnect. Read without a lock on each request (the file is
 * replaced by rename); changed under the lock. At most MAX are kept, the newest.
 */
final class SessionList
{
    public const TTL = 14 * 86400;
    public const MAX = 50;

    public function __construct(private readonly string $metaDir) {}

    public static function app(): self
    {
        return new self(LocalConfig::metaDir());
    }

    private function file(): string
    {
        return $this->metaDir . '/sessions.json';
    }

    public function add(string $sid, int $expires, int $now): void
    {
        PrivateFile::update($this->file(), static function (array $d) use ($sid, $expires, $now): array {
            $s = array_filter((array) ($d['s'] ?? []), static fn($x): bool => is_array($x) && (int) ($x['x'] ?? 0) > $now);
            $s[hash('sha256', $sid)] = ['c' => $now, 'x' => $expires];
            uasort($s, static fn(array $a, array $b): int => $b['c'] <=> $a['c']);
            return ['v' => 1, 's' => array_slice($s, 0, self::MAX, true)];
        });
    }

    /** @throws \RuntimeException when the file is there but unreadable (the gate fails closed) */
    public function has(string $sid, int $now): bool
    {
        $e = PrivateFile::readJson($this->file())['s'][hash('sha256', $sid)] ?? null;
        return is_array($e) && (int) ($e['x'] ?? 0) > $now;
    }

    public function remove(string $sid): void
    {
        PrivateFile::update($this->file(), static function (array $d) use ($sid): array {
            $s = (array) ($d['s'] ?? []);
            unset($s[hash('sha256', $sid)]);
            return ['v' => 1, 's' => $s];
        });
    }

    /** Ends every session. @return int how many there were */
    public function clear(int $now): int
    {
        $n = 0;
        PrivateFile::update($this->file(), static function (array $d) use (&$n, $now): array {
            $n = count(array_filter((array) ($d['s'] ?? []), static fn($x): bool => is_array($x) && (int) ($x['x'] ?? 0) > $now));
            return ['v' => 1, 's' => []];
        });
        return $n;
    }

    public function count(int $now): int
    {
        return count(array_filter((array) (PrivateFile::readJson($this->file())['s'] ?? []), static fn($x): bool => is_array($x) && (int) ($x['x'] ?? 0) > $now));
    }
}
