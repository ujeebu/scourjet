<?php
namespace App\Lib\Local;

/**
 * Sign-in and setup-token tries, counted in a sliding window per key (a client address, or "all") in
 * <storage>/meta/tries/<keyed hash>.json (mode 600). blockedFor() says how many seconds remain before the key may try
 * again (0: allowed); hit() counts one try. The key never appears in a file name.
 */
final class Throttle
{
    public function __construct(private readonly string $dir, private readonly int $windowSeconds = 900) {}

    public static function app(): self
    {
        return new self(LocalConfig::metaDir() . '/tries');
    }

    public function blockedFor(string $key, int $max, int $now): int
    {
        try {
            $times = $this->recent((array) (PrivateFile::readJson($this->file($key))['t'] ?? []), $now);
        } catch (\RuntimeException) {
            return $this->windowSeconds;   // unreadable: refused until it can be read
        }
        if (count($times) < $max) { return 0; }
        return max(1, min($times) + $this->windowSeconds - $now);
    }

    public function hit(string $key, int $now): void
    {
        PrivateFile::update($this->file($key), fn(array $d): array => ['t' => [...$this->recent((array) ($d['t'] ?? []), $now), $now]]);
    }

    /** @param array<mixed> $t @return list<int> */
    private function recent(array $t, int $now): array
    {
        $from = $now - $this->windowSeconds;
        return array_values(array_filter(array_map('intval', $t), static fn(int $x): bool => $x > $from));
    }

    private function file(string $key): string
    {
        return $this->dir . '/' . \App\Lib\Production\Secrets::keyedHash('local-throttle|' . $key) . '.json';
    }
}
